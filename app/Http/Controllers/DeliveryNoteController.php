<?php

namespace App\Http\Controllers;

use App\Models\DeliveryNote;
use App\Models\Invoice;
use App\Services\ActivityLogger;
use App\Services\DocumentPdf;
use App\Services\Invoicing;
use Illuminate\Http\Request;

/** Delivery Notes (spec Section 8). The driver shown on one comes from its sale's delivery (Section 14). */
class DeliveryNoteController extends Controller
{
    public function __construct(private Invoicing $invoicing) {}

    /** "New" — only possible when the invoice has no note, e.g. after one was deleted. */
    public function store(Request $request, Invoice $invoice)
    {
        $note = $this->invoicing->raise($request->user(), $invoice);

        return $note
            ? redirect()->route('delivery-notes.show', $note)->with('success', "Delivery note {$note->number} raised.")
            : back()->with('error', 'Delivery notes are switched off in Settings.');
    }

    public function show(Request $request, DeliveryNote $note)
    {
        return view('delivery-notes.show', $this->document($request, $note));
    }

    public function print(Request $request, DeliveryNote $note)
    {
        $pdf = $request->boolean('pdf');
        $page = view('delivery-notes.print', $this->document($request, $note) + ['pdf' => $pdf]);

        return $pdf ? app(DocumentPdf::class)->response(app(DocumentPdf::class)->a4($page->render()), 'Delivery note '.$note->number.'.pdf') : $page;
    }

    public function update(Request $request, DeliveryNote $note)
    {
        $note->update($request->validate([
            'delivery_address' => ['nullable', 'string', 'max:500'],
            'terms' => ['nullable', 'string', 'max:500'],
        ]));
        // The deliveries list must send the driver to the same place the note does.
        $delivery = $note->invoice->sale->delivery;
        if ($delivery && ! $delivery->isDelivered()) {
            $delivery->update(['address' => $note->delivery_address]);
        }
        ActivityLogger::log('update', 'Invoices', "Edited delivery note {$note->number}");

        return back()->with('success', 'Delivery note saved.');
    }

    public function destroy(Request $request, DeliveryNote $note)
    {
        $note->delete();
        ActivityLogger::log('delete', 'Invoices', "Deleted delivery note {$note->number}");

        return redirect()->route('invoices.show', $note->invoice_id)->with('success', "Delivery note {$note->number} deleted.");
    }

    private function document(Request $request, DeliveryNote $note): array
    {
        $note->load(['user', 'invoice.customer', 'invoice.store', 'invoice.sale.items', 'invoice.sale.delivery.driver']);

        return ['note' => $note, 'invoice' => $note->invoice, 'business' => $request->user()->business];
    }
}
