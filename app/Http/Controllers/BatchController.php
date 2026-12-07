<?php

namespace App\Http\Controllers;

use App\Services\BatchStock;
use App\Services\Settings;
use Illuminate\Http\Request;
use Illuminate\Pagination\LengthAwarePaginator;

/** Batches and expiry — /batches (spec Section 9). */
class BatchController extends Controller
{
    private const SHOW = ['in_stock' => 'In stock', 'expiring' => 'Expiring Soon', 'expired' => 'Expired', 'all' => 'All, including sold out'];

    public function index(Request $request, BatchStock $stock, Settings $settings)
    {
        $bid = $request->user()->business_id;
        $show = is_string($request->query('show')) && isset(self::SHOW[$request->query('show')]) ? $request->query('show') : 'in_stock';
        $q = mb_strtolower(trim(is_string($request->query('q')) ? $request->query('q') : ''));

        $batches = $stock->all($bid);
        $shown = $batches
            ->filter(fn ($b) => match ($show) {
                'in_stock' => $b->state !== 'gone',
                'expiring' => in_array($b->state, ['soon', 'expired'], true),
                'expired' => $b->state === 'expired',
                default => true,
            })
            ->filter(fn ($b) => $q === '' || str_contains(mb_strtolower("{$b->batch_no} {$b->product?->name}"), $q))
            // Soonest expiry first; undated last.
            ->sort(fn ($a, $b) => [$a->expiry_date === null, $a->expiry_date?->toDateString(), $a->id] <=> [$b->expiry_date === null, $b->expiry_date?->toDateString(), $b->id])
            ->values();
        $page = LengthAwarePaginator::resolveCurrentPage();

        return view('stock.batches', [
            'batches' => new LengthAwarePaginator($shown->forPage($page, 25), $shown->count(), 25, $page,
                ['path' => $request->url(), 'query' => $request->query()]),
            'show' => $show,
            'options' => self::SHOW,
            'q' => $q,
            'soon' => $batches->where('state', 'soon')->count(),
            'expired' => $batches->where('state', 'expired')->count(),
            'days' => (int) $settings->get($bid, 'expiry_alert_days'),
            'tracking' => (bool) $settings->get($bid, 'track_batches'),
        ]);
    }
}
