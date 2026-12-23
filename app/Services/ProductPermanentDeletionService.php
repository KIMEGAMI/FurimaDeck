<?php

namespace App\Services;

use App\Models\AccountingEntry;
use App\Models\Product;
use App\Models\ProductImage;
use App\Models\ProductInventoryEvent;
use App\Models\Sale;
use App\Models\User;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;
use InvalidArgumentException;

class ProductPermanentDeletionService
{
    private const SALE_EVENT_SOURCES = ['sale', 'sale_cancellation', 'sale_return', 'product_csv_sale', 'external_sales_import', 'restore_csv_sale'];

    public function __construct(private readonly ProductImageDeletionOutbox $deletions) {}

    public function protectionReason(Product $product): ?string
    {
        $saleIds = $product->sales()->pluck('id');
        // Accounting entries have a cascading FK to sales. Preserve the original entries.
        if (AccountingEntry::query()->whereIn('sale_id', $saleIds)->exists()) {
            return '会計原本に関連する販売があるため、商品を完全削除できません。';
        }
        $schema = DB::connection()->getSchemaBuilder();
        if ($schema->hasTable('marketplace_balance_adjustment_allocations')
            && DB::table('marketplace_balance_adjustment_allocations')->where('product_id', $product->id)->exists()) {
            return '補填配賦記録があるため、商品を完全削除できません。';
        }

        return null;
    }

    /** @return array<int, int> */
    public function delete(User $user, Product $product, bool $confirmSales): array
    {
        return DB::transaction(function () use ($user, $product, $confirmSales): array {
            $locked = Product::query()->whereKey($product->id)->where('user_id', $user->id)->lockForUpdate()->firstOrFail();
            $sales = $locked->sales()->lockForUpdate()->get(['id', 'user_id', 'listing_id']);
            $listings = $locked->listings()->lockForUpdate()->get(['id', 'user_id']);
            $events = ProductInventoryEvent::query()->where('product_id', $locked->id)->lockForUpdate()->get(['id', 'user_id', 'source_type', 'source_id']);
            $saleIds = $sales->pluck('id');
            $listingIds = $listings->pluck('id');
            if ($sales->contains(fn (Sale $sale) => (int) $sale->user_id !== (int) $user->id
                || ($sale->listing_id !== null && ! $listingIds->contains($sale->listing_id)))
                || $listings->contains(fn ($listing) => (int) $listing->user_id !== (int) $user->id)
                || $events->contains(fn ($event) => (int) $event->user_id !== (int) $user->id
                    || (in_array($event->source_type, self::SALE_EVENT_SOURCES, true) && ! $saleIds->contains($event->source_id)))
                || Sale::query()->whereIn('listing_id', $listingIds)->where('product_id', '!=', $locked->id)->exists()
                || ProductInventoryEvent::query()->whereIn('source_type', self::SALE_EVENT_SOURCES)->whereIn('source_id', $saleIds)
                    ->where(fn ($query) => $query->whereNull('product_id')->orWhere('product_id', '!=', $locked->id))->exists()) {
                $this->reject('関連記録の所有者または商品が一致しません。管理者に確認してください。');
            }
            if (($reason = $this->protectionReason($locked)) !== null) {
                $this->reject($reason);
            }
            if ($sales->isNotEmpty() && ! $confirmSales) {
                $this->reject('販売履歴の完全削除を確認してください。');
            }
            $images = $locked->images()->lockForUpdate()->get();
            $paths = $images->flatMap(fn ($image) => [$image->original_path, $image->derived_path])->filter()->unique()->values();
            if (ProductImage::query()->where('product_id', '!=', $locked->id)
                ->where(fn ($query) => $query->whereIn('original_path', $paths)->orWhereIn('derived_path', $paths))->exists()) {
                $this->reject('別商品の画像と保存先が重複しています。削除を保留しました。');
            }
            try {
                $ids = $this->deletions->enqueueImages($images, (int) $user->id);
            } catch (InvalidArgumentException) {
                $this->reject('画像の保存先または所有者を確認できないため、削除を保留しました。');
            }
            ProductInventoryEvent::query()->where('product_id', $locked->id)->where('user_id', $user->id)->delete();
            $locked->sales()->where('user_id', $user->id)->delete();
            $locked->listings()->where('user_id', $user->id)->delete();
            $locked->delete();

            return $ids;
        });
    }

    private function reject(string $message): never
    {
        throw ValidationException::withMessages(['confirm_deletion' => $message]);
    }
}
