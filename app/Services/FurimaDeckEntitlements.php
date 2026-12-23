<?php

namespace App\Services;

use App\Models\User;
use RuntimeException;

class FurimaDeckEntitlements
{
    public function canCreateProduct(User $user, int $currentProductCount): bool
    {
        $limit = $this->productLimit($user);

        return $limit === null || $currentProductCount < $limit;
    }

    /**
     * Serialize beta product creation with the same owner lock as the product form.
     * Call inside the transaction that performs the writes.
     */
    public function ensureBetaProductCapacity(User $user, int $additional = 1): void
    {
        if (! config('furimadeck_beta.free_beta_enabled', false)) {
            return;
        }

        $owner = $user->newQuery()->lockForUpdate()->findOrFail($user->id);
        if ($additional === 0) {
            return;
        }

        // A locking read sees the latest committed rows under MySQL repeatable read.
        $count = $owner->products()->select('products.id')->lockForUpdate()->get()->count();
        $limit = $this->productLimit($owner);
        if ($limit !== null && $count + $additional > $limit) {
            throw new RuntimeException('無料βの商品登録上限を超えています。取り込む商品数を確認してください。');
        }
    }

    /** @return array{limit: ?int, count: int, remaining: ?int, exceeded: bool} */
    public function productCapacity(User $user, int $additional = 0): array
    {
        $limit = $this->productLimit($user);
        $count = $user->products()->count();

        return [
            'limit' => $limit,
            'count' => $count,
            'remaining' => $limit === null ? null : max(0, $limit - $count),
            'exceeded' => $additional > 0 && $limit !== null && $count + $additional > $limit,
        ];
    }

    public function productLimit(User $user): ?int
    {
        if (config('furimadeck_beta.free_beta_enabled')) {
            return (int) config('furimadeck_beta.product_limit');
        }

        if ($user->hasActiveSubscription()) {
            return null;
        }

        return (int) config('furimadeck.plans.free.product_limit');
    }
}
