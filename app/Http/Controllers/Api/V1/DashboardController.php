<?php

namespace App\Http\Controllers\Api\V1;

use App\Http\Controllers\Controller;
use App\Services\DashboardStats;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;

/** The website's dashboard figures, laid out as cards for a phone. */
class DashboardController extends Controller
{
    public function __invoke(Request $request, DashboardStats $dashboard): JsonResponse
    {
        $stats = $dashboard->for($request->user());
        $sales = $stats['sales'];
        $debt = $stats['debt'];
        $stock = $stats['stock'];

        $today = array_map(fn (array $card) => $this->card($card['title'], money($card['value']), $card['note'], array_map(
            fn (array $row) => ['name' => $row['name'], 'detail' => $row['detail'], 'value' => money($row['value'])], $card['rows'],
        )), $stats['day']);

        $month = array_values(array_filter([
            $sales ? $this->card('Total revenue', money($sales['month']['revenue']), 'Includes sales still owing') : null,
            $sales ? $this->card('Sales today', money($sales['today']['revenue']), $sales['today']['count'].' '.str('sale')->plural($sales['today']['count'])) : null,
            $sales && $stats['can']['profit'] ? $this->card('Gross profit', money($sales['month']['profit']), 'Sales less cost, before expenses') : null,
            $stats['money'] ? $this->card('Money received', money($stats['money']['month']['received']), 'Today '.money($stats['money']['today']['received'])) : null,
            $debt ? $this->card('Total debtors', money($debt['total']), $debt['count'].' '.str('debtor')->plural($debt['count']), $debt['list']->map(
                fn (array $row) => ['name' => $row['name'], 'detail' => $row['days'] ? $row['days'].' days overdue' : 'Not due', 'value' => money($row['amount'])],
            )->values()->all()) : null,
            $stats['spent'] ? $this->card('Total expenses', money($stats['spent']['month']), 'Today '.money($stats['spent']['today'])) : null,
            $stock ? $this->card('Products', (string) $stock['products'], $stock['low'].' low on stock', $stock['list']->take(5)->map(
                fn (array $row) => ['name' => $row['name'], 'detail' => $row['state'][1], 'value' => (string) $row['stock']],
            )->values()->all()) : null,
        ]));

        return response()->json([
            'date' => fmt_date(now()),
            'own_only' => $stats['ownOnly'],
            'sections' => array_values(array_filter([
                $today ? ['title' => 'Today', 'cards' => $today] : null,
                $month ? ['title' => 'This month', 'cards' => $month] : null,
            ])),
        ]);
    }

    /** @return array{title: string, value: string, note: string, rows: array} */
    private function card(string $title, string $value, string $note, array $rows = []): array
    {
        return compact('title', 'value', 'note', 'rows');
    }
}
