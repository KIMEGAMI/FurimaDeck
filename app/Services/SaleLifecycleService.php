<?php

namespace App\Services;

use App\Models\Listing;
use App\Models\Product;
use App\Models\ProductInventoryEvent;
use App\Models\Sale;
use App\Models\SaleReturnAdjustment;
use App\Models\User;
use Illuminate\Support\Facades\DB;
use InvalidArgumentException;
use RuntimeException;

class SaleLifecycleService
{
    public function __construct(private readonly SaleProfitCalculator $profitCalculator) {}

    /** @param array<string, int|string|null> $values */
    public function record(User $user, array $values): Sale
    {
        if (config('furimadeck_beta.free_beta_enabled', false) && DB::getDefaultConnection() !== 'furimadeck') {
            throw new RuntimeException('無料βの在庫接続設定を確認してください。');
        }

        return DB::transaction(function () use ($user, $values): Sale {
            $product = Product::query()->whereKey($values['product_id'])->where('user_id', $user->id)->lockForUpdate()->firstOrFail();
            if (config('furimadeck_beta.free_beta_enabled', false) && ! $product->purchase_info_confirmed) {
                throw new RuntimeException('仕入原価が未確認です。商品管理で仕入情報を確認してから販売を記録してください。');
            }
            $quantity = (int) $values['quantity'];
            if (config('furimadeck_beta.free_beta_enabled', false)
                && ($quantity !== Product::UNITS_PER_PRODUCT_ID
                    || (int) $product->purchase_quantity !== Product::UNITS_PER_PRODUCT_ID
                    || ! in_array((int) $product->quantity_available, [0, Product::UNITS_PER_PRODUCT_ID], true))) {
                throw new RuntimeException('商品IDごとに現物1点で管理してください。数量を確認してください。');
            }

            if ($quantity > $product->quantity_available) {
                throw new RuntimeException('販売数が利用可能な在庫数を超えています。');
            }

            $listing = $this->lockedListing($user, $product, $values['listing_id'] ?? null);
            $marketplaceId = $listing?->marketplace_id ?? (int) $values['marketplace_id'];
            $profitValues = collect($values)->only([
                'sold_price', 'cost_basis', 'sales_fee', 'shipping_fee', 'purchase_shipping_cost',
                'packing_cost', 'repair_cost', 'cleaning_cost', 'other_expense',
            ])->map(fn ($value) => (int) ($value ?? 0))->all();

            if (config('furimadeck_beta.free_beta_enabled', false)) {
                $profitValues['cost_basis'] = (int) $product->purchase_unit_cost;
            }

            $sale = $user->sales()->create($profitValues + [
                'product_id' => $product->id,
                'listing_id' => $listing?->id,
                'marketplace_id' => $marketplaceId,
                'internal_sku_snapshot' => $product->internal_sku,
                'product_name_snapshot' => $product->product_name,
                'quantity' => $quantity,
                'sold_at' => $values['sold_at'],
                'status' => Sale::STATUSES[1],
                'net_profit' => $this->profitCalculator->calculate($profitValues),
            ]);

            if (config('furimadeck_beta.free_beta_enabled', false)) {
                app(ProductInventoryEventService::class)->applyDelta(
                    $product, -$quantity, ProductInventoryEvent::TYPE_SALE, 'sale',
                    (int) $sale->id, $user, $sale->sold_at, '販売記録に基づく在庫払出',
                );
            } else {
                $product->decrement('quantity_available', $quantity);
                $product->refresh();
                $product->syncInventoryStatus();
                $product->save();
            }

            if ($listing !== null) {
                $listing->update(['status' => 'sold', 'ended_at' => now()]);
            }

            return $sale;
        });
    }

    public function cancel(User $user, Sale $sale, string $reason): Sale
    {
        if (config('furimadeck_beta.free_beta_enabled', false) && DB::getDefaultConnection() !== 'furimadeck') {
            throw new RuntimeException('無料βの在庫接続設定を確認してください。');
        }

        return DB::transaction(function () use ($user, $sale, $reason): Sale {
            $lockedSale = Sale::query()->whereKey($sale->id)->where('user_id', $user->id)->lockForUpdate()->firstOrFail();
            if (in_array($lockedSale->status, ['cancelled', 'returned'], true)) {
                throw new RuntimeException('この取引はすでに取り消し済みです。');
            }
            $product = Product::query()->whereKey($lockedSale->product_id)->lockForUpdate()->firstOrFail();
            if (config('furimadeck_beta.free_beta_enabled', false)
                && (int) $product->quantity_available + (int) $lockedSale->quantity > Product::UNITS_PER_PRODUCT_ID) {
                throw new RuntimeException('在庫数が商品IDごとの上限を超えるため、在庫状態を確認してください。');
            }
            if (config('furimadeck_beta.free_beta_enabled', false)) {
                app(ProductInventoryEventService::class)->applyDelta(
                    $product, (int) $lockedSale->quantity, ProductInventoryEvent::TYPE_SALE_CANCELLED,
                    'sale', (int) $lockedSale->id, $user, now(), $reason,
                );
            } else {
                $product->increment('quantity_available', $lockedSale->quantity);
                $product->syncInventoryStatus();
                $product->save();
            }
            $changes = ['status' => 'cancelled', 'cancelled_at' => now(), 'cancellation_reason' => $reason];
            if (config('furimadeck_beta.free_beta_enabled', false)) {
                $changes['cancelled_from_pending'] = $lockedSale->status === 'pending';
            }
            $lockedSale->update($changes);

            return $lockedSale;
        });
    }

    private function returnSaleForFreeBeta(User $user, Sale $sale, string $reason, int $refundAmount, ?int $returnShippingFee, array $returnDetails = []): Sale
    {
        $returnDetails = $this->validatedReturnDetails($returnDetails);
        if ($returnShippingFee !== null && ($returnShippingFee < 0 || $returnShippingFee > Sale::MAX_DATABASE_UNSIGNED_INTEGER)) {
            throw new InvalidArgumentException('返品送料は保存可能な0以上の金額で入力してください。');
        }

        return DB::transaction(function () use ($user, $sale, $reason, $refundAmount, $returnShippingFee, $returnDetails): Sale {
            $lockedSale = Sale::query()->whereKey($sale->id)->where('user_id', $user->id)->lockForUpdate()->firstOrFail();
            if (in_array($lockedSale->status, ['cancelled', 'returned'], true)) {
                throw new RuntimeException('この取引は返品処理できません。');
            }
            if ($refundAmount < 0 || $refundAmount > (int) $lockedSale->sold_price) {
                throw new RuntimeException('返金額は販売金額の範囲内で入力してください。');
            }
            $itemDisposition = (string) ($returnDetails['item_disposition'] ?? SaleReturnAdjustment::DISPOSITION_PENDING);
            if (! in_array($itemDisposition, [...SaleReturnAdjustment::CONFIRMED_DISPOSITIONS, SaleReturnAdjustment::DISPOSITION_PENDING], true)) {
                throw new RuntimeException('返品商品の状態を確認してください。');
            }
            $restock = $itemDisposition === SaleReturnAdjustment::DISPOSITION_RESALEABLE;
            $restockedQuantity = $restock ? $lockedSale->quantity : 0;
            $product = Product::query()->whereKey($lockedSale->product_id)->where('user_id', $user->id)->lockForUpdate()->firstOrFail();
            if ((int) $product->quantity_available + $restockedQuantity > Product::UNITS_PER_PRODUCT_ID) {
                throw new RuntimeException('在庫数が商品IDごとの上限を超えるため、返品在庫を追加できません。');
            }
            app(ProductInventoryEventService::class)->applyDelta(
                $product,
                $restockedQuantity,
                ProductInventoryEvent::TYPE_RETURN,
                'sale',
                (int) $lockedSale->id,
                $user,
                now(),
                $reason,
            );
            $lockedSale->update([
                'status' => 'returned',
                'returned_at' => now(),
                'return_reason' => $reason,
                'refund_amount' => $refundAmount,
                'return_shipping_fee' => $returnShippingFee ?? 0,
                'restocked_quantity' => $restockedQuantity,
            ]);

            $actualReturnShippingFee = $returnDetails['actual_return_shipping_fee'] ?? null;
            $adjustment = $lockedSale->returnAdjustment()->create([
                'actual_return_shipping_fee' => $actualReturnShippingFee,
                'sales_fee_refund_amount' => $returnDetails['sales_fee_refund_amount'] ?? null,
                'shipping_fee_refund_amount' => $returnDetails['shipping_fee_refund_amount'] ?? null,
                'other_expense_refund_amount' => $returnDetails['other_expense_refund_amount'] ?? null,
                'item_disposition' => $itemDisposition,
            ]);
            $this->confirmReturnAdjustmentIfComplete($lockedSale, $adjustment);
            $adjustment->save();

            return $lockedSale;
        });
    }

    /** @param array<string, int|string|null> $returnDetails */
    public function confirmReturnProfit(User $user, Sale $sale, array $returnDetails): SaleReturnAdjustment
    {
        if (! config('furimadeck_beta.free_beta_enabled', false) || DB::getDefaultConnection() !== 'furimadeck') {
            throw new RuntimeException('無料βの返品接続設定を確認してください。');
        }
        $returnDetails = $this->validatedReturnDetails($returnDetails);

        return DB::transaction(function () use ($user, $sale, $returnDetails): SaleReturnAdjustment {
            $lockedSale = Sale::query()->whereKey($sale->id)->where('user_id', $user->id)->lockForUpdate()->firstOrFail();
            if ($lockedSale->status !== 'returned') {
                throw new RuntimeException('返品済みの販売記録だけ損益を確定できます。');
            }

            $adjustment = SaleReturnAdjustment::query()->where('sale_id', $lockedSale->id)->lockForUpdate()->first();
            if ($adjustment === null) {
                $adjustment = SaleReturnAdjustment::query()->create([
                    'sale_id' => $lockedSale->id,
                    'item_disposition' => SaleReturnAdjustment::DISPOSITION_PENDING,
                ]);
            }
            if ($adjustment->isConfirmed()) {
                throw new RuntimeException('返品損益はすでに確定しています。');
            }

            $itemDisposition = (string) ($returnDetails['item_disposition'] ?? $adjustment->item_disposition ?? SaleReturnAdjustment::DISPOSITION_PENDING);
            if (! in_array($itemDisposition, [...SaleReturnAdjustment::CONFIRMED_DISPOSITIONS, SaleReturnAdjustment::DISPOSITION_PENDING], true)) {
                throw new RuntimeException('返品商品の状態を確認してください。');
            }

            if ($adjustment->item_disposition !== null
                && $adjustment->item_disposition !== SaleReturnAdjustment::DISPOSITION_PENDING
                && $adjustment->item_disposition !== $itemDisposition) {
                throw new RuntimeException('返品登録時に確定した商品の状態は変更できません。');
            }

            if ($itemDisposition === SaleReturnAdjustment::DISPOSITION_RESALEABLE && (int) $lockedSale->restocked_quantity === 0) {
                $product = Product::query()->whereKey($lockedSale->product_id)->where('user_id', $user->id)->lockForUpdate()->firstOrFail();
                $laterSaleExists = $user->sales()->where('product_id', $product->id)->where('id', '>', $lockedSale->id)
                    ->whereIn('status', Sale::VALID_SALES_STATUSES)->exists();
                if ($laterSaleExists || (int) $product->quantity_available !== 0) {
                    throw new RuntimeException('後続の販売または在庫変更があるため、返品商品の再入庫を安全に確定できません。商品在庫を確認してください。');
                }

                app(ProductInventoryEventService::class)->applyDelta(
                    $product,
                    Product::UNITS_PER_PRODUCT_ID,
                    ProductInventoryEvent::TYPE_RETURN_ADJUSTMENT,
                    'sale_return_adjustment',
                    (int) $adjustment->id,
                    $user,
                    now(),
                    '返品商品の状態確認後に再入庫',
                );
                $lockedSale->update(['restocked_quantity' => Product::UNITS_PER_PRODUCT_ID]);
            }

            $adjustment->fill([
                'actual_return_shipping_fee' => $returnDetails['actual_return_shipping_fee'] ?? $adjustment->actual_return_shipping_fee,
                'sales_fee_refund_amount' => $returnDetails['sales_fee_refund_amount'] ?? $adjustment->sales_fee_refund_amount,
                'shipping_fee_refund_amount' => $returnDetails['shipping_fee_refund_amount'] ?? $adjustment->shipping_fee_refund_amount,
                'other_expense_refund_amount' => $returnDetails['other_expense_refund_amount'] ?? $adjustment->other_expense_refund_amount,
                'item_disposition' => $itemDisposition,
            ]);
            $this->confirmReturnAdjustmentIfComplete($lockedSale, $adjustment);
            $adjustment->save();

            return $adjustment;
        });
    }

    private function confirmReturnAdjustmentIfComplete(Sale $sale, SaleReturnAdjustment $adjustment): void
    {
        if ($adjustment->actual_return_shipping_fee === null
            || $adjustment->sales_fee_refund_amount === null
            || $adjustment->shipping_fee_refund_amount === null
            || $adjustment->other_expense_refund_amount === null
            || ! in_array($adjustment->item_disposition, SaleReturnAdjustment::CONFIRMED_DISPOSITIONS, true)) {
            $adjustment->profit_amount = null;
            $adjustment->confirmed_at = null;

            return;
        }

        $adjustment->profit_amount = app(SaleReturnProfitCalculator::class)->calculate($sale, $adjustment);
        $adjustment->confirmed_at = now();
    }

    /** @param array<string, int|string|null> $returnDetails
     * @return array<string, int|string|null>
     */
    private function validatedReturnDetails(array $returnDetails): array
    {
        foreach ([
            'actual_return_shipping_fee',
            'sales_fee_refund_amount',
            'shipping_fee_refund_amount',
            'other_expense_refund_amount',
        ] as $field) {
            if (! array_key_exists($field, $returnDetails) || $returnDetails[$field] === null) {
                continue;
            }

            $value = $returnDetails[$field];
            if (is_string($value) && preg_match('/\\A[0-9]+\\z/', $value) === 1) {
                $value = (int) $value;
            }

            if (! is_int($value) || $value < 0 || $value > Sale::MAX_DATABASE_UNSIGNED_INTEGER) {
                throw new InvalidArgumentException('返品に関する金額は保存可能な0以上の整数で入力してください。');
            }

            $returnDetails[$field] = $value;
        }

        return $returnDetails;
    }

    public function returnSale(User $user, Sale $sale, string $reason, int $refundAmount, int $returnShippingFee, bool $restock): Sale
    {
        if (config('furimadeck_beta.free_beta_enabled', false)) {
            if (DB::getDefaultConnection() !== 'furimadeck') {
                throw new RuntimeException('無料βの在庫接続設定を確認してください。');
            }

            return $this->returnSaleForFreeBeta($user, $sale, $reason, $refundAmount, $returnShippingFee, [
                'item_disposition' => $restock ? SaleReturnAdjustment::DISPOSITION_RESALEABLE : SaleReturnAdjustment::DISPOSITION_PENDING,
            ]);
        }

        return DB::transaction(function () use ($user, $sale, $reason, $refundAmount, $returnShippingFee, $restock): Sale {
            $lockedSale = Sale::query()->whereKey($sale->id)->where('user_id', $user->id)->lockForUpdate()->firstOrFail();
            if (in_array($lockedSale->status, ['cancelled', 'returned'], true)) {
                throw new RuntimeException('この取引は返品処理できません。');
            }
            if (config('furimadeck_beta.free_beta_enabled', false) && $refundAmount > (int) $lockedSale->sold_price) {
                throw new RuntimeException('返金額は販売金額の範囲内で入力してください。');
            }
            $restockedQuantity = $restock ? $lockedSale->quantity : 0;
            if (config('furimadeck_beta.free_beta_enabled', false)) {
                $product = Product::query()->whereKey($lockedSale->product_id)->where('user_id', $user->id)->lockForUpdate()->firstOrFail();
                app(ProductInventoryEventService::class)->applyDelta(
                    $product, (int) $restockedQuantity, ProductInventoryEvent::TYPE_RETURN,
                    'sale', (int) $lockedSale->id, $user, now(), $reason,
                );
            } elseif ($restock) {
                $product = Product::query()->whereKey($lockedSale->product_id)->lockForUpdate()->firstOrFail();
                $product->increment('quantity_available', $restockedQuantity);
                $product->syncInventoryStatus();
                $product->save();
            }
            $lockedSale->update(['status' => 'returned', 'returned_at' => now(), 'return_reason' => $reason, 'refund_amount' => $refundAmount, 'return_shipping_fee' => $returnShippingFee, 'restocked_quantity' => $restockedQuantity]);

            return $lockedSale;
        });
    }

    public function advanceStatus(User $user, Sale $sale, string $status): Sale
    {
        return DB::transaction(function () use ($user, $sale, $status): Sale {
            $lockedSale = Sale::query()->whereKey($sale->id)->where('user_id', $user->id)->lockForUpdate()->firstOrFail();
            $allowedTransitions = [
                'awaiting_shipment' => 'shipped',
                'shipped' => 'completed',
            ];
            if (($allowedTransitions[$lockedSale->status] ?? null) !== $status) {
                throw new RuntimeException('この取引状態では選択した処理を実行できません。');
            }

            $timestamps = $status === 'shipped'
                ? ['shipped_at' => now()]
                : ['completed_at' => now()];
            $lockedSale->update(['status' => $status, ...$timestamps]);

            return $lockedSale;
        });
    }

    private function lockedListing(User $user, Product $product, int|string|null $listingId): ?Listing
    {
        if ($listingId === null || $listingId === '') {
            return null;
        }

        $listing = Listing::query()->whereKey($listingId)->where('user_id', $user->id)->lockForUpdate()->firstOrFail();

        if ($listing->product_id !== $product->id || ! in_array($listing->status, ['ready', 'active'], true)) {
            throw new RuntimeException('選択した出品準備データは販売確定に使用できません。');
        }

        return $listing;
    }
}
