<?php

namespace App\Http\Controllers;

use App\Models\CategoryAttribute;
use App\Models\Listing;
use App\Models\Marketplace;
use App\Models\Product;
use App\Models\ProductCategory;
use App\Models\ProductImage;
use App\Models\ProductInventoryEvent;
use App\Models\Sale;
use App\Services\AuditLogger;
use App\Services\FurimaDeckEntitlements;
use App\Services\MarketplaceFeeService;
use App\Services\ProductImageDeletionOutbox;
use App\Services\ProductImageDeletionRecoveryManifest;
use App\Services\ProductImageProcessor;
use App\Services\ProductImageStorageException;
use App\Services\ProductInventoryEventService;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Facades\Storage;
use Illuminate\Validation\Rule;
use Illuminate\Validation\ValidationException;
use Illuminate\View\View;
use Symfony\Component\HttpFoundation\File\UploadedFile;
use Symfony\Component\HttpFoundation\StreamedResponse;
use Throwable;

class ProductController extends Controller
{
    private const PRODUCT_DELETE_BLOCKED_MESSAGE = '出品、販売、会計または補填配賦の履歴がある商品は削除できません。履歴を保護するため、在庫状態を変更してください。';

    public function index(Request $request): View
    {
        $filters = $request->validate([
            'keyword' => ['nullable', 'string', 'max:255'],
            'inventory_status' => ['nullable', Rule::in(Product::INVENTORY_STATUSES)],
            'category_id' => ['nullable', 'integer'],
            'supplier_id' => ['nullable', 'integer'],
            'stale_days' => ['nullable', 'integer', 'min:1', 'max:'.(int) config('furimadeck.inventory.max_filter_days')],
        ]);

        $products = $request->user()
            ->products()
            ->with(['category', 'supplier', 'images', 'listings.marketplace', 'validSales.marketplace'])
            ->withValidSaleFlag()
            ->when($filters['keyword'] ?? null, function ($query, string $keyword): void {
                $query->where(function ($nestedQuery) use ($keyword): void {
                    $nestedQuery
                        ->where('internal_sku', 'like', '%'.$keyword.'%')
                        ->orWhere('product_name', 'like', '%'.$keyword.'%')
                        ->orWhere('manufacturer_model_number', 'like', '%'.$keyword.'%');
                });
            })
            ->when($filters['inventory_status'] ?? null, fn ($query, string $status) => $query->where('inventory_status', $status))
            ->when($filters['category_id'] ?? null, fn ($query, int $categoryId) => $query->whereIn('category_id', $this->categoryIdsForFilter($categoryId)))
            ->when($filters['supplier_id'] ?? null, fn ($query, int $supplierId) => $query->where('supplier_id', $supplierId))
            ->when($filters['stale_days'] ?? null, function ($query, int $days): void {
                $threshold = now()->subDays($days)->toDateString();
                $query
                    ->where('quantity_available', '>', 0)
                    ->whereDoesntHave('sales', fn ($sales): object => $sales->whereIn('status', Sale::VALID_SOLD_STATUSES))
                    ->whereHas('listings', fn ($listing): object => $listing
                        ->whereIn('status', Listing::STALE_INVENTORY_STATUSES)
                        ->whereNotNull('listed_at')
                        ->whereDate('listed_at', '<=', $threshold));
            })
            ->latest()
            ->paginate((int) config('furimadeck.inventory.product_list_per_page'))
            ->withQueryString();

        return view('products.index-furupro-style', [
            'products' => $products,
            'filters' => $filters,
            'categories' => $this->activeCategories(),
            'suppliers' => $request->user()->suppliers()->orderBy('name')->get(),
            'marketplaces' => Marketplace::query()->where('is_active', true)->orderBy('name')->get(),
            'marketplaceFeeRates' => app(MarketplaceFeeService::class)->rates(Marketplace::query()->where('is_active', true)->orderBy('name')->get()),
            'longTermInventoryDays' => (int) config('furimadeck.inventory.long_term_days'),
        ]);
    }

    public function create(Request $request): View
    {
        return view('products.create', $this->formData($request));
    }

    public function categoryAttributes(Request $request): JsonResponse
    {
        $validated = $request->validate([
            'category_id' => ['required', Rule::exists('product_categories', 'id')->where('is_active', true)],
        ]);

        return response()->json([
            'attributes' => CategoryAttribute::query()
                ->where('category_id', $validated['category_id'])
                ->where('is_active', true)
                ->orderBy('sort_order')
                ->get(['id', 'key', 'label', 'input_type', 'is_required', 'options_json']),
        ]);
    }

    public function showImage(Request $request, Product $product, ProductImage $image, string $variant): StreamedResponse
    {
        $this->ensureOwner($request, $product);
        abort_unless($image->product_id === $product->id, 404);

        if (config('furimadeck_beta.free_beta_enabled', false)) {
            abort_unless($image->hasOwnedPrivateImagePaths((int) $product->user_id), 404);
        }

        $path = $variant === 'thumbnail' && $image->derived_path !== null
            ? $image->derived_path
            : $image->original_path;
        abort_unless($this->isProductImagePath($path, (int) $product->user_id), 404);

        $disk = $image->storageDisk();
        abort_unless(Storage::disk($disk)->exists($path), 404);

        $response = Storage::disk($disk)->response($path, basename($path), [
            'Content-Type' => $image->mime_type,
            'X-Content-Type-Options' => 'nosniff',
        ]);
        $response->setPrivate();
        $response->headers->addCacheControlDirective('no-store', true);

        return $response;
    }

    public function reorderImages(Request $request, Product $product): JsonResponse
    {
        $this->ensureOwner($request, $product);
        $validated = $request->validate(['image_ids' => ['required', 'array'], 'image_ids.*' => ['integer']]);
        $imageIds = array_map('intval', $validated['image_ids']);
        $ownedIds = $product->images()->pluck('id')->map(fn ($id) => (int) $id)->all();
        abort_unless(count($imageIds) === count($ownedIds) && array_diff($imageIds, $ownedIds) === [] && count(array_unique($imageIds)) === count($imageIds), 422);
        foreach ($imageIds as $position => $imageId) {
            ProductImage::query()->whereKey($imageId)->update(['position' => $position]);
        }

        return response()->json(['ok' => true]);
    }

    public function destroyImage(Request $request, Product $product, ProductImage $image, ProductImageDeletionOutbox $deletions): RedirectResponse
    {
        $this->ensureOwner($request, $product);
        abort_unless($image->product_id === $product->id, 404);
        $outboxIds = DB::transaction(function () use ($product, $image, $deletions): array {
            $lockedImage = ProductImage::query()
                ->whereKey($image->id)
                ->where('product_id', $product->id)
                ->lockForUpdate()
                ->firstOrFail();
            if (config('furimadeck_beta.free_beta_enabled', false)) {
                abort_unless($lockedImage->hasOwnedPrivateImagePaths((int) $product->user_id), 409);
            }
            $ids = $deletions->enqueueImages([$lockedImage], (int) $product->user_id);
            $lockedImage->delete();

            return $ids;
        });
        $cleanup = $deletions->processAndQueueRetries($outboxIds);
        if ($cleanup['pending'] > 0) {
            return back()->with('warning', '画像の削除要求を保存しました。残りの画像削除はバックグラウンドで処理します。');
        }

        return back()->with('success', '商品画像を削除しました。');
    }

    public function store(Request $request, AuditLogger $auditLogger, ProductImageProcessor $imageProcessor, FurimaDeckEntitlements $entitlements, ProductImageDeletionOutbox $deletions, ProductImageDeletionRecoveryManifest $recoveryManifest): RedirectResponse
    {
        $validated = $this->validatedProduct($request);

        $freeBetaEnabled = (bool) config('furimadeck_beta.free_beta_enabled', false);
        if ($freeBetaEnabled && DB::getDefaultConnection() !== 'furimadeck') {
            throw new \RuntimeException('無料βの在庫接続設定を確認してください。');
        }

        $uploadedPathsByDisk = [];
        try {
            $product = DB::transaction(function () use ($request, $validated, $imageProcessor, &$uploadedPathsByDisk, $entitlements, $freeBetaEnabled): Product {
                $user = $request->user()->newQuery()->lockForUpdate()->findOrFail($request->user()->id);
                if (! $entitlements->canCreateProduct($user, $user->products()->count())) {
                    throw ValidationException::withMessages([
                        'product_limit' => config('furimadeck_beta.free_beta_enabled', false)
                            ? '無料βの商品登録上限に達しています。'
                            : 'Freeプランの商品登録上限に達しています。Premiumにすると登録数の制限がなくなります。',
                    ]);
                }
                $product = $request->user()->products()->create($this->productValues($validated));
                $this->storeAttributeValues($product, $validated['attributes'] ?? []);
                $this->storeImages($product, $request, $imageProcessor, $uploadedPathsByDisk);
                if ($freeBetaEnabled) {
                    app(ProductInventoryEventService::class)->recordOpening(
                        $product, $request->user(), 'product', (int) $product->id, now(), '商品登録による初期在庫登録',
                    );
                }

                return $product;
            });
        } catch (Throwable $exception) {
            $this->queueUploadedImageCleanup($uploadedPathsByDisk, (int) $request->user()->id, $deletions, $recoveryManifest);

            throw $exception;
        }
        $auditLogger->log($request->user(), Product::class, $product->id, 'product.created', null, $product->getAttributes(), $request->ip());

        return redirect()->route('products.index')->with('success', '商品を登録しました。');
    }

    public function show(Request $request, Product $product): View
    {
        $this->ensureOwner($request, $product);

        return view('products.show', ['product' => $product->load(['supplier', 'category'])]);
    }

    public function edit(Request $request, Product $product): View
    {
        $this->ensureOwner($request, $product);

        return view('products.edit', array_merge($this->formData($request, $product), [
            'product' => $product->load(['images', 'attributeValues.categoryAttribute', 'validSales.marketplace']),
        ]));
    }

    public function update(Request $request, Product $product, AuditLogger $auditLogger, ProductImageProcessor $imageProcessor, ProductImageDeletionOutbox $deletions, ProductImageDeletionRecoveryManifest $recoveryManifest): RedirectResponse
    {
        $this->ensureOwner($request, $product);
        $validated = $this->validatedProduct($request, $product);

        $freeBetaEnabled = (bool) config('furimadeck_beta.free_beta_enabled', false);
        if ($freeBetaEnabled && DB::getDefaultConnection() !== 'furimadeck') {
            throw new \RuntimeException('無料βの在庫接続設定を確認してください。');
        }
        if ($freeBetaEnabled && filled($validated['sale']['sold_price'] ?? null)) {
            throw ValidationException::withMessages(['sale' => '売却は販売記録画面から登録してください。']);
        }

        $before = $product->getAttributes();
        $uploadedPathsByDisk = [];
        try {
            DB::transaction(function () use ($request, $product, $validated, $imageProcessor, &$uploadedPathsByDisk, $freeBetaEnabled): void {
                $target = $freeBetaEnabled
                    ? Product::query()->where('user_id', $request->user()->id)->lockForUpdate()->findOrFail($product->id)
                    : $product;
                $events = $freeBetaEnabled ? app(ProductInventoryEventService::class) : null;
                $purchaseBefore = $events?->purchaseInfoSnapshot($target);
                if ($freeBetaEnabled && count($request->file('images', [])) > 0 && $target->images()->count() + count($request->file('images', [])) > min(
                    (int) config('furimadeck.product_images.max_count'),
                    (int) config('furimadeck_beta.product_image_max_count'),
                )) {
                    throw ValidationException::withMessages(['images' => '商品画像は既存分を含めて上限までしか登録できません。']);
                }
                $target->update($this->productValues($validated));
                if ($events !== null && $purchaseBefore !== $events->purchaseInfoSnapshot($target)) {
                    if ($target->validSales()->exists()) {
                        throw ValidationException::withMessages(['purchase_unit_cost' => '販売履歴がある商品の仕入情報は変更できません。']);
                    }
                    $events->recordPurchaseInfoChange($target, $request->user(), $purchaseBefore, '商品管理画面で仕入情報を更新');
                }
                if (! $freeBetaEnabled) {
                    $this->syncSaleFromProduct($target, $validated['sale'] ?? []);
                }
                $this->storeAttributeValues($target, $validated['attributes'] ?? []);
                $this->storeImages($target, $request, $imageProcessor, $uploadedPathsByDisk);
            });
        } catch (Throwable $exception) {
            $this->queueUploadedImageCleanup($uploadedPathsByDisk, (int) $request->user()->id, $deletions, $recoveryManifest);

            throw $exception;
        }
        $auditLogger->log($request->user(), Product::class, $product->id, 'product.updated', $before, $product->fresh()->getAttributes(), $request->ip());

        return redirect()->route('products.index')->with('success', '商品を更新しました。');
    }

    public function adjustInventory(Request $request, Product $product, ProductInventoryEventService $inventoryEvents, AuditLogger $auditLogger): RedirectResponse
    {
        $this->ensureOwner($request, $product);
        $validated = $request->validate([
            'target_quantity' => ['required', 'integer', Rule::in([0, Product::UNITS_PER_PRODUCT_ID])],
            'reason' => ['required', 'string', 'min:3', 'max:500'],
            'adjustment_token' => ['required', 'uuid'],
        ]);

        $event = DB::connection('furimadeck')->transaction(function () use ($request, $product, $validated, $inventoryEvents) {
            $lockedProduct = Product::query()
                ->whereKey($product->id)
                ->where('user_id', $request->user()->id)
                ->lockForUpdate()
                ->firstOrFail();
            if ($lockedProduct->sales()->exists()) {
                throw ValidationException::withMessages([
                    'target_quantity' => '販売履歴がある商品の在庫は直接調整できません。販売取消または返品の操作を使用してください。',
                ]);
            }

            return $inventoryEvents->adjustToQuantity(
                $lockedProduct,
                (int) $validated['target_quantity'],
                (string) $validated['adjustment_token'],
                $request->user(),
                now(),
                trim($validated['reason']),
            );
        });

        if ($event === null) {
            return back()->with('success', '在庫状態に変更はありません。');
        }

        if ($event->wasRecentlyCreated) {
            $auditLogger->log(
                $request->user(),
                Product::class,
                $product->id,
                'product.inventory_adjusted',
                $event->before_state,
                $event->after_state,
                $request->ip(),
            );
        }

        return back()->with('success', '在庫状態を更新し、入出庫履歴に記録しました。');
    }

    public function destroy(Request $request, Product $product, AuditLogger $auditLogger, ProductImageDeletionOutbox $deletions): RedirectResponse
    {
        $this->ensureOwner($request, $product);
        $request->validate(['confirm_deletion' => ['accepted']]);
        if ($this->hasProtectedProductHistory($product)) {
            return back()->with('error', self::PRODUCT_DELETE_BLOCKED_MESSAGE);
        }

        $before = $product->getAttributes();
        $outboxIds = DB::transaction(function () use ($request, $product, $deletions): array {
            $lockedProduct = Product::query()
                ->whereKey($product->id)
                ->where('user_id', $request->user()->id)
                ->lockForUpdate()
                ->firstOrFail();
            if ($this->hasProtectedProductHistory($lockedProduct)) {
                throw ValidationException::withMessages([
                    'confirm_deletion' => self::PRODUCT_DELETE_BLOCKED_MESSAGE,
                ]);
            }
            $images = $lockedProduct->images()->get();
            $ids = $deletions->enqueueImages($images, (int) $lockedProduct->user_id);
            $lockedProduct->delete();

            return $ids;
        });
        $cleanup = $deletions->processAndQueueRetries($outboxIds);
        $auditLogger->log($request->user(), Product::class, $product->id, 'product.deleted', $before, null, $request->ip());

        return redirect()->route('products.index')->with(
            $cleanup['pending'] > 0 ? 'warning' : 'success',
            $cleanup['pending'] > 0
                ? '商品を削除しました。残りの画像削除はバックグラウンドで処理します。'
                : '商品を削除しました。',
        );
    }

    /** @return array<string, mixed> */
    private function formData(Request $request, ?Product $product = null): array
    {
        $categoryId = old('category_id', $product?->category_id);

        return [
            'categories' => $this->activeCategories(),
            'suppliers' => $request->user()->suppliers()->orderBy('name')->get(),
            'marketplaces' => Marketplace::query()->where('is_active', true)->orderBy('name')->get(),
            'marketplaceFeeRates' => app(MarketplaceFeeService::class)->rates(Marketplace::query()->where('is_active', true)->orderBy('name')->get()),
            'conditions' => Product::CONDITIONS,
            'inventoryStatuses' => Product::INVENTORY_STATUSES,
            'categoryAttributes' => $categoryId === null
                ? collect()
                : CategoryAttribute::query()
                    ->where('category_id', $categoryId)
                    ->where('is_active', true)
                    ->orderBy('sort_order')
                    ->get(),
        ];
    }

    /** @return array<string, mixed> */
    private function validatedProduct(Request $request, ?Product $product = null): array
    {
        $freeBetaEnabled = (bool) config('furimadeck_beta.free_beta_enabled', false);
        $configuredMaxImages = (int) config('furimadeck.product_images.max_count');
        $maxImages = $freeBetaEnabled
            ? min($configuredMaxImages, (int) config('furimadeck_beta.product_image_max_count'))
            : $configuredMaxImages;
        $configuredMaxImageBytes = (int) config('furimadeck.product_images.max_size_kilobytes') * 1024;
        $maxImageBytes = $freeBetaEnabled
            ? min($configuredMaxImageBytes, (int) config('furimadeck_beta.product_image_max_size_bytes'))
            : $configuredMaxImageBytes;
        $maxImageSize = (int) ceil($maxImageBytes / 1024);
        $remainingImageSlots = max(0, $maxImages - ($product?->images()->count() ?? 0));

        $validated = $request->validate([
            'internal_sku' => [
                'required', 'string', 'max:80',
                Rule::unique(Product::class, 'internal_sku')->where('user_id', $request->user()->id)->ignore($product),
            ],
            'product_name' => ['required', 'string', 'max:255'],
            'category_id' => ['nullable', Rule::exists('product_categories', 'id')->where('is_active', true)],
            'condition' => ['required', Rule::in(Product::CONDITIONS)],
            'description_base' => ['nullable', 'string', 'max:10000'],
            'purchase_date' => ['nullable', 'date'],
            'purchase_unit_cost' => ['required', 'integer', 'min:0'],
            ...($freeBetaEnabled ? ['purchase_info_confirmed' => ['sometimes', 'boolean']] : []),
            'purchase_shipping_cost' => ['nullable', 'integer', 'min:0'],
            'other_purchase_expense' => ['nullable', 'integer', 'min:0'],
            'supplier_id' => [
                'nullable',
                Rule::exists('suppliers', 'id')->where('user_id', $request->user()->id),
            ],
            'jan_ean' => ['nullable', 'string', 'max:64'],
            'isbn' => ['nullable', 'string', 'max:64'],
            'manufacturer_model_number' => ['nullable', 'string', 'max:255'],
            'serial_number' => ['nullable', 'string', 'max:255'],
            'storage_location' => ['nullable', 'string', 'max:255'],
            'memo' => ['nullable', 'string', 'max:10000'],
            'sale' => ['nullable', 'array'],
            'sale.sold_price' => ['nullable', 'integer', 'min:0'],
            'sale.marketplace_id' => ['nullable', 'integer', Rule::exists('marketplaces', 'id')->where('is_active', true), 'required_with:sale.sold_price'],
            'sale.sales_fee_rate' => ['nullable', 'numeric', 'min:0', 'max:100', 'required_with:sale.sold_price'],
            'sale.shipping_fee' => ['nullable', 'integer', 'min:0'],
            'attributes' => ['nullable', 'array'],
            'attributes.*.id' => ['required_with:attributes', 'integer'],
            'attributes.*.value_text' => ['nullable', 'string', 'max:1000'],
            'images' => ['nullable', 'array', 'max:'.$remainingImageSlots],
            'images.*' => [
                'required', 'image', 'mimes:jpg,jpeg,png,webp', 'max:'.$maxImageSize,
                function ($attribute, $value, $fail) use ($freeBetaEnabled, $maxImageBytes): void {
                    if ($freeBetaEnabled
                        && $value instanceof UploadedFile
                        && $value->getSize() > $maxImageBytes) {
                        $fail('画像1枚の容量は上限を超えています。');
                    }
                },
            ],
        ]);

        $this->validateAttributeOwnership($validated);

        $validated['purchase_quantity'] = $product?->purchase_quantity ?? 1;
        $validated['quantity_available'] = $product?->quantity_available ?? 1;

        return $validated;
    }

    /** @param array<string, mixed> $validated */
    private function validateAttributeOwnership(array $validated): void
    {
        $attributes = $validated['attributes'] ?? [];

        if ($attributes === []) {
            return;
        }

        $attributeIds = collect($attributes)->pluck('id')->map(fn ($id) => (int) $id)->unique();
        $matchingAttributes = CategoryAttribute::query()
            ->where('category_id', $validated['category_id'] ?? null)
            ->where('is_active', true)
            ->whereIn('id', $attributeIds)
            ->count();

        abort_unless($matchingAttributes === $attributeIds->count(), 422, '選択したカテゴリに属さない属性が含まれています。');
    }

    /** @param array<string, mixed> $validated */
    private function productValues(array $validated): array
    {
        return collect($validated)
            ->except(['attributes', 'images', 'inventory_status', 'sale'])
            ->map(fn (mixed $value, string $key): mixed => in_array($key, ['purchase_shipping_cost', 'other_purchase_expense'], true) && $value === null ? 0 : $value)
            ->put('inventory_status', Product::inventoryStatusForQuantity((int) $validated['quantity_available']))
            ->all();
    }

    /** @param array<string, mixed> $values */
    private function syncSaleFromProduct(Product $product, array $values): void
    {
        if (! array_key_exists('sold_price', $values) || $values['sold_price'] === null || $values['sold_price'] === '') {
            return;
        }

        $marketplace = Marketplace::query()->whereKey($values['marketplace_id'])->where('is_active', true)->firstOrFail();

        $soldPrice = (int) $values['sold_price'];
        $feeRate = (float) $values['sales_fee_rate'];
        $shippingFee = (int) ($values['shipping_fee'] ?? 0);
        $salesFee = (int) floor($soldPrice * $feeRate / 100);
        $costBasis = (int) $product->purchase_unit_cost;
        $profit = $soldPrice - $costBasis - $salesFee - $shippingFee;
        $saleValues = [
            'marketplace_id' => $marketplace->id,
            'internal_sku_snapshot' => $product->internal_sku,
            'product_name_snapshot' => $product->product_name,
            'quantity' => 1,
            'sold_price' => $soldPrice,
            'sold_at' => now(),
            'status' => Sale::STATUSES[3],
            'cost_basis' => $costBasis,
            'sales_fee' => $salesFee,
            'sales_fee_rate' => $feeRate,
            'shipping_fee' => $shippingFee,
            'net_profit' => $profit,
        ];
        $sale = $product->validSales()->first();
        if ($sale === null) {
            $product->sales()->create(['user_id' => $product->user_id, ...$saleValues]);
        } else {
            $sale->update($saleValues);
        }

        $product->update(['quantity_available' => 0]);
        $product->listings()->whereIn('status', ['ready', 'active'])->update(['status' => 'sold', 'ended_at' => now()]);
    }

    /** @param array<int, array{id: int, value_text?: string|null}> $attributes */
    private function storeAttributeValues(Product $product, array $attributes): void
    {
        foreach ($attributes as $attribute) {
            $product->attributeValues()->updateOrCreate(
                ['category_attribute_id' => $attribute['id']],
                ['value_text' => $attribute['value_text'] ?? null],
            );
        }
    }

    private function hasProtectedProductHistory(Product $product): bool
    {
        if (config('furimadeck_beta.free_beta_enabled', false)
            && ProductInventoryEvent::query()->where('product_id', $product->id)->where('user_id', $product->user_id)->exists()) {
            return true;
        }

        if ($product->listings()->exists() || $product->sales()->exists()) {
            return true;
        }

        $connection = DB::connection();

        if ($connection->getSchemaBuilder()->hasTable('accounting_entries')
            && $connection->table('accounting_entries')->where('product_id', $product->id)->exists()) {
            return true;
        }

        return $connection->getSchemaBuilder()->hasTable('marketplace_balance_adjustment_allocations')
            && $connection->table('marketplace_balance_adjustment_allocations')
                ->where('product_id', $product->id)
                ->exists();
    }

    private function queueUploadedImageCleanup(array $pathsByDisk, int $userId, ProductImageDeletionOutbox $deletions, ProductImageDeletionRecoveryManifest $recoveryManifest): void
    {
        if ($pathsByDisk === []) {
            return;
        }

        try {
            $ids = DB::transaction(
                fn (): array => $deletions->enqueuePathsByDisk($pathsByDisk, $userId),
            );
            $deletions->processAndQueueRetries($ids);
        } catch (Throwable $exception) {
            Log::warning('Product image deletion outbox was unavailable; attempting immediate cleanup.', [
                'disk_count' => count($pathsByDisk),
                'object_count' => array_sum(array_map('count', $pathsByDisk)),
                'error_class' => $exception::class,
            ]);
            $failedPaths = $deletions->deletePathsBestEffort($pathsByDisk, $userId);
            if ($failedPaths !== []) {
                try {
                    $retainedCount = $recoveryManifest->retainFailedPaths($failedPaths, $userId);
                    Log::warning('Product image recovery manifest retained pending object deletions.', [
                        'object_count' => $retainedCount,
                    ]);
                } catch (Throwable $manifestException) {
                    Log::error('Product image recovery manifest could not retain pending object deletions.', [
                        'object_count' => array_sum(array_map('count', $failedPaths)),
                        'error_class' => $manifestException::class,
                    ]);
                }
            }
        }
    }

    private function storeImages(Product $product, Request $request, ProductImageProcessor $imageProcessor, array &$uploadedPathsByDisk): void
    {
        $files = $request->file('images', []);
        if ($files === []) {
            return;
        }

        $position = (int) $product->images()->max('position') + 1;
        $disk = ProductImage::privateStorageDisk();

        try {
            foreach ($files as $file) {
                $image = $imageProcessor->process($file, (int) $product->user_id);
                $uploadedPathsByDisk[$disk][] = $image['original_path'];
                $uploadedPathsByDisk[$disk][] = $image['derived_path'];

                $product->images()->create([
                    ...$image,
                    'storage_disk' => $disk,
                    'position' => $position++,
                ]);
            }
        } catch (Throwable $exception) {
            if ($exception instanceof ProductImageStorageException) {
                $uploadedPathsByDisk[$exception->disk] = array_merge(
                    $uploadedPathsByDisk[$exception->disk] ?? [],
                    $exception->objectKeys,
                );
            }

            throw $exception;
        }
    }

    private function isProductImagePath(string $path, int $userId): bool
    {
        return str_starts_with($path, 'products/'.$userId.'/') && ! str_contains($path, '..');
    }

    private function ensureOwner(Request $request, Product $product): void
    {
        abort_unless($product->user_id === $request->user()->id, 404);
    }

    private function activeCategories()
    {
        return ProductCategory::query()
            ->where('is_active', true)
            ->orderBy('sort_order')
            ->orderBy('name')
            ->get();
    }

    /** @return array<int, int> */
    private function categoryIdsForFilter(int $categoryId): array
    {
        ProductCategory::query()->findOrFail($categoryId);

        $categoryIds = [(int) $categoryId];
        $parentIds = $categoryIds;

        while ($parentIds !== []) {
            $childIds = ProductCategory::query()
                ->where('is_active', true)
                ->whereIn('parent_id', $parentIds)
                ->pluck('id')
                ->map(fn ($id) => (int) $id)
                ->all();
            $childIds = array_values(array_diff($childIds, $categoryIds));

            if ($childIds === []) {
                break;
            }

            $categoryIds = [...$categoryIds, ...$childIds];
            $parentIds = $childIds;
        }

        return $categoryIds;
    }
}
