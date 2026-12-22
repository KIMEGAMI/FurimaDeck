<?php

namespace App\Services;

use App\Models\Sale;
use App\Models\User;
use Carbon\CarbonImmutable;
use Illuminate\Support\Collection;

class SaleReturnProfitReportService
{
    /** @return Collection<int, Sale> */
    public function allReturns(User $user): Collection
    {
        return $user->sales()->where('status', 'returned')->with('returnAdjustment')->get();
    }

    public function originalProfitForSoldPeriod(User $user, CarbonImmutable $from, CarbonImmutable $toExclusive): int
    {
        return (int) $user->sales()->where('status', 'returned')
            ->where('sold_at', '>=', $from)
            ->where('sold_at', '<', $toExclusive)
            ->sum('net_profit');
    }

    /** @return array<string, int> */
    public function originalProfitBySoldPeriod(User $user, CarbonImmutable $from, CarbonImmutable $toExclusive, string $format): array
    {
        return $user->sales()->where('status', 'returned')
            ->where('sold_at', '>=', $from)
            ->where('sold_at', '<', $toExclusive)
            ->get(['sold_at', 'net_profit'])
            ->groupBy(fn (Sale $sale): string => $sale->sold_at->format($format))
            ->map(fn (Collection $sales): int => (int) $sales->sum('net_profit'))
            ->all();
    }

    /** @return array<string, int> */
    public function returnedCountBySoldPeriod(User $user, CarbonImmutable $from, CarbonImmutable $toExclusive, string $format): array
    {
        return $user->sales()->where('status', 'returned')
            ->where('sold_at', '>=', $from)
            ->where('sold_at', '<', $toExclusive)
            ->get(['sold_at'])
            ->groupBy(fn (Sale $sale): string => $sale->sold_at->format($format))
            ->map(fn (Collection $sales): int => $sales->count())
            ->all();
    }

    /** @return Collection<int, Sale> */
    public function salesForPeriod(User $user, CarbonImmutable $from, CarbonImmutable $toExclusive): Collection
    {
        return $user->sales()
            ->where('status', 'returned')
            ->where('returned_at', '>=', $from)
            ->where('returned_at', '<', $toExclusive)
            ->with(['returnAdjustment', 'product.category.parent.parent', 'marketplace'])
            ->orderBy('returned_at')
            ->orderBy('id')
            ->get();
    }

    /** @return Collection<int, Sale> */
    public function confirmedReturnsForPeriod(User $user, CarbonImmutable $from, CarbonImmutable $toExclusive): Collection
    {
        return $user->sales()
            ->where('status', 'returned')
            ->whereHas('returnAdjustment', fn ($query) => $query
                ->where('confirmed_at', '>=', $from)
                ->where('confirmed_at', '<', $toExclusive)
                ->whereNotNull('profit_amount'))
            ->with(['returnAdjustment', 'product.category.parent.parent', 'marketplace'])
            ->orderBy('returned_at')
            ->orderBy('id')
            ->get();
    }

    /** @param Collection<int, Sale> $sales
     * @return array{return_count:int, confirmed_count:int, pending_count:int, profit_total:int, by_product:array<int, array<string, int|string>>}
     */
    public function summary(Collection $sales): array
    {
        $confirmed = $sales->filter(fn (Sale $sale): bool => $sale->returnAdjustment?->isConfirmed() ?? false);
        $byProduct = $sales->groupBy(fn (Sale $sale): string => json_encode(
            [(string) $sale->product_name_snapshot, (string) $sale->internal_sku_snapshot],
            JSON_UNESCAPED_UNICODE | JSON_THROW_ON_ERROR,
        ))
            ->map(function (Collection $items): array {
                $confirmedItems = $items->filter(fn (Sale $sale): bool => $sale->returnAdjustment?->isConfirmed() ?? false);

                return [
                    'product_name' => (string) $items->first()->product_name_snapshot,
                    'management_id' => (string) $items->first()->internal_sku_snapshot,
                    'return_count' => $items->count(),
                    'confirmed_count' => $confirmedItems->count(),
                    'pending_count' => $items->count() - $confirmedItems->count(),
                    'original_profit_total' => (int) $items->sum('net_profit'),
                    'profit_total' => (int) $confirmedItems->sum(fn (Sale $sale): int => (int) $sale->returnAdjustment?->profit_amount - (int) $sale->net_profit),
                    'final_profit_total' => (int) $confirmedItems->sum(fn (Sale $sale): int => (int) $sale->returnAdjustment?->profit_amount),
                ];
            })->values()->all();

        return [
            'return_count' => $sales->count(),
            'confirmed_count' => $confirmed->count(),
            'pending_count' => $sales->count() - $confirmed->count(),
            'original_profit_total' => (int) $sales->sum('net_profit'),
            'profit_total' => (int) $confirmed->sum(fn (Sale $sale): int => (int) $sale->returnAdjustment?->profit_amount - (int) $sale->net_profit),
            'final_profit_total' => (int) $confirmed->sum(fn (Sale $sale): int => (int) $sale->returnAdjustment?->profit_amount),
            'by_product' => $byProduct,
        ];
    }

    public function confirmedProfitForPeriod(User $user, CarbonImmutable $from, CarbonImmutable $toExclusive): int
    {
        return (int) $this->confirmedReturnsForPeriod($user, $from, $toExclusive)
            ->sum(fn (Sale $sale): int => (int) $sale->returnAdjustment?->profit_amount - (int) $sale->net_profit);
    }

    /** @return array<string, int> */
    public function confirmedProfitByPeriod(User $user, CarbonImmutable $from, CarbonImmutable $toExclusive, string $format): array
    {
        return $this->confirmedReturnsForPeriod($user, $from, $toExclusive)
            ->groupBy(fn (Sale $sale): string => $sale->returnAdjustment->confirmed_at->format($format))
            ->map(fn (Collection $sales): int => (int) $sales->sum(
                fn (Sale $sale): int => (int) $sale->returnAdjustment?->profit_amount - (int) $sale->net_profit,
            ))
            ->all();
    }
}
