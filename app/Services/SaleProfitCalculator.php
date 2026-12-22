<?php

namespace App\Services;

use App\Models\Sale;
use InvalidArgumentException;

class SaleProfitCalculator
{
    /**
     * @param  array<string, int>  $amounts
     */
    public function calculate(array $amounts): int
    {
        if (config('furimadeck_beta.free_beta_enabled', false)) {
            foreach (['sold_price', 'cost_basis', 'sales_fee', 'shipping_fee'] as $key) {
                if (! array_key_exists($key, $amounts) || $this->amount($amounts, $key) > Sale::MAX_DATABASE_UNSIGNED_INTEGER) {
                    throw new SaleProfitOutOfRangeException('販売金額または費用が保存可能範囲を超えています。');
                }
            }

            $profit = $amounts['sold_price'] - $amounts['cost_basis'] - $amounts['sales_fee'] - $amounts['shipping_fee'];
            if ($profit < Sale::MIN_DATABASE_SIGNED_INTEGER || $profit > Sale::MAX_DATABASE_SIGNED_INTEGER) {
                throw new SaleProfitOutOfRangeException('利益計算結果が保存可能範囲を超えています。');
            }

            return $profit;
        }

        $soldPrice = $this->amount($amounts, 'sold_price');

        return $soldPrice - array_sum([
            $this->amount($amounts, 'cost_basis'),
            $this->amount($amounts, 'sales_fee'),
            $this->amount($amounts, 'shipping_fee'),
            $this->amount($amounts, 'purchase_shipping_cost'),
            $this->amount($amounts, 'packing_cost'),
            $this->amount($amounts, 'repair_cost'),
            $this->amount($amounts, 'cleaning_cost'),
            $this->amount($amounts, 'other_expense'),
        ]);
    }

    /**
     * @param  array<string, int>  $amounts
     */
    private function amount(array $amounts, string $key): int
    {
        $value = $amounts[$key] ?? 0;

        if (! is_int($value) || $value < 0) {
            throw new InvalidArgumentException($key.' must be a non-negative integer.');
        }

        return $value;
    }
}
