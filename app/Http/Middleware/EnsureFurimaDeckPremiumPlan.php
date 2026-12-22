<?php

namespace App\Http\Middleware;

use Closure;
use Illuminate\Http\Request;
use Symfony\Component\HttpFoundation\Response;

class EnsureFurimaDeckPremiumPlan
{
    public function handle(Request $request, Closure $next): Response
    {
        $routeName = $request->route()?->getName();

        if ((bool) config('furimadeck_beta.free_beta_enabled', false) && is_string($routeName)) {
            if (in_array($routeName, ['furimadeck-sales.import.yahoo-auctions', 'furimadeck-sales.import.mercari-shops'], true)) {
                abort(404);
            }

            if (str_starts_with($routeName, 'furimadeck-accounting.')) {
                abort(404);
            }

            $freeFeaturePrefixes = [
                'furimadeck-sales.',
                'products.imports.',
                'furimadeck-export.',
                'furimadeck-analytics.',
                'furimadeck-improvement.',
            ];

            foreach ($freeFeaturePrefixes as $prefix) {
                if (str_starts_with($routeName, $prefix)) {
                    return $next($request);
                }
            }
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
