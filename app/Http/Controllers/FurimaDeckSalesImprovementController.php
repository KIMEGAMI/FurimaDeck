<?php

namespace App\Http\Controllers;

use App\Services\FurimaDeckSalesImprovementService;
use Illuminate\Http\Request;
use Illuminate\View\View;

class FurimaDeckSalesImprovementController extends Controller
{
    public function index(Request $request, FurimaDeckSalesImprovementService $improvement): View
    {
        $validated = $request->validate(['stagnant_days' => ['nullable', 'integer', 'between:1,3650']]);
        $threshold = (int) ($validated['stagnant_days'] ?? config('furimadeck.improvement.stagnant_days.0', 30));

        return view('furimadeck_improvement.index', [
            'actions' => $improvement->actions($request->user(), stagnantDays: $threshold),
            'stagnantDays' => $threshold,
        ]);
    }
}
