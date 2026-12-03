<?php

namespace App\Http\Controllers;

use Illuminate\Http\Request;

/**
 * Gated landing page for modules that belong to later phases. It exists so the
 * Section 5 sidebar is complete and the permission gate is testable now; it has no
 * live behaviour and is replaced when the phase ships.
 */
class PlaceholderController extends Controller
{
    private const PHASES = [
        1 => 'Phase 1 — Sell (products, POS, sales history, returns, register)',
        2 => 'Phase 2 — Credit, billing & deliveries',
        3 => 'Phase 3 — Buy & stock control',
        4 => 'Phase 4 — Insight (dashboard stats, reports, activity logs)',
    ];

    public function __invoke(Request $request, string $label, int $phase)
    {
        return view('placeholder', ['title' => $label, 'phase' => self::PHASES[$phase] ?? "Phase $phase"]);
    }
}
