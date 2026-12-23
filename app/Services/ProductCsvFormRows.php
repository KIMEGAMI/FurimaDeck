<?php

namespace App\Services;

use App\Models\Marketplace;
use App\Models\Product;
use App\Models\ProductCategory;
use App\Models\Sale;
use App\Models\Supplier;
use App\Models\User;
use Illuminate\Support\Facades\Validator;
use Illuminate\Validation\Rule;
use InvalidArgumentException;

final class ProductCsvFormRows
{
    /** @param array<string,string> $values @return array{array<string,string>, array<int,string>} */
    public function prepare(array $values, User $user): array
    {
        $state = strtolower($values['sale_state'] ?? '') ?: 'stock';
        $values['sale_state'] = $state;
        $values['condition'] = ($values['condition'] ?? '') ?: 'used';
        $amount = ['nullable', 'integer', 'min:0', 'max:'.Sale::MAX_DATABASE_UNSIGNED_INTEGER];
        $validator = Validator::make($values, [
            'internal_sku' => ['required', 'string', 'max:80'],
            'product_name' => ['required', 'string', 'max:255'],
            'condition' => ['required', Rule::in(Product::CONDITIONS)],
            'category_path' => ['nullable', 'string', 'max:'.config('furimadeck.csv_import.max_cell_characters')],
            'description_base' => ['nullable', 'string', 'max:10000'],
            'purchase_date' => ['nullable', 'date_format:Y-m-d'],
            'purchase_unit_cost' => $state === 'sold' ? ['required', 'integer', 'min:0', 'max:'.Sale::MAX_DATABASE_UNSIGNED_INTEGER] : $amount,
            'purchase_shipping_cost' => $amount,
            'supplier_id' => ['nullable', 'integer', 'min:1'],
            'marketplace_code' => ['nullable', 'string', 'max:80'],
            'listed_at' => ['nullable', 'date_format:Y-m-d'],
            'listing_price' => $amount,
            'sale_state' => ['required', Rule::in(['stock', 'sold'])],
            'sold_price' => $state === 'sold' ? ['required', 'integer', 'min:0', 'max:'.Sale::MAX_DATABASE_UNSIGNED_INTEGER] : ['prohibited'],
            'sold_at' => $state === 'sold' ? ['required', 'date_format:Y-m-d'] : ['prohibited'],
            'shipping_fee' => $state === 'sold' ? $amount : ['prohibited'],
        ]);
        $errors = $validator->errors()->all();
        $categoryId = null;
        if (($values['category_path'] ?? '') !== '') {
            try {
                $categoryId = $this->resolveCategory($values['category_path']);
            } catch (InvalidArgumentException $exception) {
                $errors[] = $exception->getMessage();
            }
        }
        if (($values['supplier_id'] ?? '') !== '' && ! Supplier::query()->where('user_id', $user->id)->whereKey($values['supplier_id'])->exists()) {
            $errors[] = '仕入先IDが見つからないか、ご本人の仕入先ではありません。';
        }
        $market = $values['marketplace_code'] ?? '';
        if (($market !== '' && ! Marketplace::query()->where('code', $market)->where('is_active', true)->exists())
            || ($state === 'sold' && $market === '')) {
            $errors[] = '有効な販売先コードを指定してください。売却済みの場合は必須です。';
        }
        $hasPrice = ($values['listing_price'] ?? '') !== '';
        $listedAt = $values['listed_at'] ?? '';
        if (($hasPrice && $market === '') || ($listedAt !== '' && (! $hasPrice || $market === ''))
            || ($state === 'stock' && $market !== '' && ! $hasPrice)) {
            $errors[] = '出品を登録する場合は販売先と出品価格を指定してください。';
        }
        $purchaseDate = $values['purchase_date'] ?? '';
        $soldAt = $values['sold_at'] ?? '';
        if (($purchaseDate !== '' && $listedAt !== '' && $purchaseDate > $listedAt)
            || ($listedAt !== '' && $soldAt !== '' && $listedAt > $soldAt)
            || ($purchaseDate !== '' && $soldAt !== '' && $purchaseDate > $soldAt)) {
            $errors[] = '仕入日・出品日・売却日の順序を確認してください。';
        }
        $values['__form_csv'] = '1';
        $values['__purchase_unit_cost_supplied'] = ($values['purchase_unit_cost'] ?? '') !== '' ? '1' : '0';
        $values['category_id'] = $categoryId === null ? '' : (string) $categoryId;
        $values['purchase_unit_cost'] = ($values['purchase_unit_cost'] ?? '') !== '' ? $values['purchase_unit_cost'] : '0';
        $values['purchase_quantity'] = (string) Product::UNITS_PER_PRODUCT_ID;
        $values['sale_quantity'] = $state === 'sold' ? (string) Product::UNITS_PER_PRODUCT_ID : '';
        $values['quantity_available'] = $state === 'sold' ? '0' : (string) Product::UNITS_PER_PRODUCT_ID;
        $values['inventory_status'] = Product::inventoryStatusForQuantity((int) $values['quantity_available']);

        return [$values, $errors];
    }

    public function resolveCategory(string $path): int
    {
        $parentId = null;
        foreach (explode('>', $path) as $segment) {
            $name = trim($segment);
            if ($name === '') {
                throw new InvalidArgumentException('カテゴリ階層に空欄があります。');
            }
            $matches = ProductCategory::query()->where('is_active', true)->where('parent_id', $parentId)->where('name', $name)->limit(2)->pluck('id');
            if ($matches->count() !== 1) {
                throw new InvalidArgumentException('カテゴリ階層が見つからないか、同名で特定できません。');
            }
            $parentId = (int) $matches->first();
        }

        return $parentId;
    }
}
