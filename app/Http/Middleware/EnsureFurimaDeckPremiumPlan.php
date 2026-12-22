<?php

namespace App\Http\Middleware;

use Closure;
use Illuminate\Http\Request;
use Symfony\Component\HttpFoundation\Response;

class EnsureFurimaDeckPremiumPlan
{
    public function handle(Request $request, Closure $next): Response
    {
        if ((bool) config('furimadeck_beta.free_beta_enabled', false)
            && in_array($request->route()?->getName(), [
                'furimadeck-sales.index',
                'furimadeck-sales.create',
                'furimadeck-sales.store',
                'furimadeck-sales.edit',
                'furimadeck-sales.update',
                'furimadeck-sales.cancel',
                'furimadeck-sales.status',
                'furimadeck-sales.return',
                'furimadeck-sales.return-profit',
            ], true)) {
            return $next($request);
        }

        $routeName = $request->route()?->getName();
        if ((bool) config('furimadeck_beta.free_beta_enabled', false)
            && is_string($routeName)
            && (str_starts_with($routeName, 'furimadeck-accounting.')
                || str_starts_with($routeName, 'furimadeck-export.')
                || str_starts_with($routeName, 'products.imports.')
                || str_starts_with($routeName, 'furimadeck-sales.import.'))) {
            abort(404);
        }

        if ($request->user()?->hasActiveSubscription()) {
            return $next($request);
        }

        $message = match ($request->route()?->getName()) {
            'furimadeck-analytics.index' => '売上分析はPremiumプランで利用できます。',
            'furimadeck-analytics.categories' => 'ジャンル別分析はPremiumプランで利用できます。',
            'furimadeck-improvement.index' => '販売改善はPremiumプランで利用できます。',
            default => 'この機能はPremiumプランで利用できます。',
        };
        if ($request->expectsJson()) {
            return response()->json(['message' => $message], 403);
        }

        return redirect()->route('furimadeck-billing.index')->with('error', $message);
    }
}
