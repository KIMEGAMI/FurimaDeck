<?php

namespace App\Services;

use App\Models\User;

class FurimaDeckEntitlements
{
    public function canCreateProduct(User $user, int $currentProductCount): bool
    {
        $limit = $this->productLimit($user);

        return $limit === null || $currentProductCount < $limit;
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
