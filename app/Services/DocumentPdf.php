<?php

namespace App\Services;

use Dompdf\Dompdf;
use Illuminate\Http\Response;

/**
 * Turns one of the printable pages (invoice, receipt, docket, purchase, order) into a PDF,
 * so it can be shared on WhatsApp looking the way it does on screen.
 * DejaVu Sans is the bundled font that has the Naira sign. Nothing is fetched from the web.
 */
class DocumentPdf
{
    /** A4 page. */
    public function a4(string $html): string
    {
        $pdf = $this->make($html);
        $pdf->setPaper('A4', 'portrait');
        $pdf->render();

        return $pdf->output();
    }

    /**
     * A narrow slip (receipt, docket) as one page exactly as tall as its content: measured on a first
     * pass using the element with id "doc-end", which the page puts after its last line.
     */
    public function slip(string $html, float $widthMm): string
    {
        $width = $widthMm / 25.4 * 72;

        $probe = $this->make($html);
        $probe->setPaper([0, 0, $width, 6000]);
        $probe->render();
        $height = 400.0;
        $marker = (new \DOMXPath($probe->getDom()))->query('//*[@id="doc-end"]')->item(0);
        if ($marker instanceof \DOMElement && ($frame = $probe->getTree()->get_frame((int) $marker->getAttribute('frame_id')))) {
            $height = max(120.0, (float) $frame->get_position('y') + 14);
        }

        $pdf = $this->make($html);
        $pdf->setPaper([0, 0, $width, $height]);
        $pdf->render();

        return $pdf->output();
    }

    public function response(string $bytes, string $name): Response
    {
        return response($bytes, 200, [
            'Content-Type' => 'application/pdf',
            'Content-Disposition' => 'inline; filename="'.preg_replace('/[^A-Za-z0-9._-]+/', '-', $name).'"',
        ]);
    }

    private function make(string $html): Dompdf
    {
        $pdf = new Dompdf(['defaultFont' => 'DejaVu Sans', 'isRemoteEnabled' => false]);
        $pdf->loadHtml($html, 'UTF-8');

        return $pdf;
    }
}
