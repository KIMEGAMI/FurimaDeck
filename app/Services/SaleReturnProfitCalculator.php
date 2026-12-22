<?php

namespace App\Services;

use App\Models\Sale;
use App\Models\SaleReturnAdjustment;
use InvalidArgumentException;

class SaleReturnProfitCalculator
{
    public function calculate(Sale $sale, SaleReturnAdjustment $adjustment): int
    {
        foreach ([
            'actual_return_shipping_fee',
            'sales_fee_refund_amount',
            'shipping_fee_refund_amount',
            'other_expense_refund_amount',
        ] as $field) {
            if ($adjustment->getAttribute($field) === null) {
                throw new InvalidArgumentException('返品損益を確定するには費用と返還額の確認が必要です。');
            }
        }

        if (! in_array($adjustment->item_disposition, SaleReturnAdjustment::CONFIRMED_DISPOSITIONS, true)) {
            throw new InvalidArgumentException('返品商品の状態が確定していません。');
        }

        $salesFeeRefund = (int) $adjustment->sales_fee_refund_amount;
        $shippingFeeRefund = (int) $adjustment->shipping_fee_refund_amount;
        $otherExpensesRefund = (int) $adjustment->other_expense_refund_amount;
        $otherExpenses = array_sum([
            (int) $sale->purchase_shipping_cost,
            (int) $sale->packing_cost,
            (int) $sale->repair_cost,
            (int) $sale->cleaning_cost,
            (int) $sale->other_expense,
        ]);

        if ($salesFeeRefund > (int) $sale->sales_fee
            || $shippingFeeRefund > (int) $sale->shipping_fee
            || $otherExpensesRefund > $otherExpenses) {
            throw new InvalidArgumentException('費用の返還額が元の費用を超えています。');
        }

        $unrecoverableCost = in_array($adjustment->item_disposition, [
            SaleReturnAdjustment::DISPOSITION_UNRECOVERABLE,
            SaleReturnAdjustment::DISPOSITION_BUYER_KEPT,
        ], true) ? (int) $sale->cost_basis : 0;

        $profit = (int) $sale->sold_price
            - (int) $sale->refund_amount
            - ((int) $sale->sales_fee - $salesFeeRefund)
            - ((int) $sale->shipping_fee - $shippingFeeRefund)
            - (int) $adjustment->actual_return_shipping_fee
            - ($otherExpenses - $otherExpensesRefund)
            - $unrecoverableCost;

        if ($profit < Sale::MIN_DATABASE_SIGNED_INTEGER || $profit > Sale::MAX_DATABASE_SIGNED_INTEGER) {
            throw new SaleProfitOutOfRangeException('返品後の実利益が保存可能な範囲を超えています。');
        }

        return $profit;
    }
}
