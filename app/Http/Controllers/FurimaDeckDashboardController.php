<?php

namespace App\Http\Controllers;

use App\Models\Sale;
use App\Services\FurimaDeckAnalyticsService;
use App\Services\FurimaDeckSalesImprovementService;
use App\Services\TodayWorkService;
use Carbon\CarbonImmutable;
use Illuminate\Http\Request;
use Illuminate\View\View;

class FurimaDeckDashboardController extends Controller
{
    public function __invoke(Request $request, FurimaDeckAnalyticsService $analytics, TodayWorkService $todayWork, FurimaDeckSalesImprovementService $improvement): View
    {
        $validated = $request->validate(['month' => ['nullable', 'date_format:Y-m']]);
        $month = CarbonImmutable::createFromFormat('!Y-m', $validated['month'] ?? now()->format('Y-m'));

        $dashboard = $analytics->dashboard($request->user(), $month);
        $canUsePremiumFeatures = $dashboard['can_use_premium_features'];

        return view('furimadeck_dashboard.index', [
            'month' => $month,
            'dashboard' => $dashboard,
            'todayWork' => $todayWork->summary($request->user()),
            'improvement' => (config('furimadeck_beta.free_beta_enabled', false) || $canUsePremiumFeatures) ? $improvement->actions($request->user()) : [],
            'recentSales' => (config('furimadeck_beta.free_beta_enabled', false) || $canUsePremiumFeatures)
                ? $request->user()->sales()->with('marketplace')->whereIn('status', Sale::VALID_SALES_STATUSES)->latest('sold_at')->limit(5)->get()
                : collect(),
            'recentProducts' => $request->user()->products()->latest('updated_at')->take(6)->get(),
        ]);
    }
}
