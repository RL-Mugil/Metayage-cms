<?php

namespace App\Services;

use App\Models\PatentInvoiceIn;
use App\Support\UsdBilling;

/** The USD (export of services) quotation or invoice as a PDF on the firm letterhead. USD documents are issued from the portal, never from Zoho. */
class UsdInvoicePdf
{
    /** @return array{bytes: string, name: string} */
    public function render(PatentInvoiceIn $doc): array
    {
        $doc->loadMissing('client');
        $settings = UsdBilling::settings();
        $isQuote = $doc->type === 'quote';
        $number = $doc->invoice_uin ?: $doc->docket_number;
        $pdf = \Barryvdh\DomPDF\Facade\Pdf::setOptions(['isRemoteEnabled' => false, 'isFontSubsettingEnabled' => true])
            ->loadView('pdf.usd-invoice', [
                'doc' => $doc, 'client' => $doc->client, 'isQuote' => $isQuote, 'number' => $number, 'bank' => $settings['bank'] ?? null,
                'sac' => $doc->sac_code ?: ($settings['sac_code'] ?? null), 'lut' => $doc->lut_number ?: ($settings['lut_number'] ?? null),
                'lutDate' => $doc->lut_date ?: ($settings['lut_date'] ?? null), 'letterhead' => app(Letterhead::class)->get(),
                'currency' => $doc->currency ?: 'USD',
            ])->setPaper('a4', 'portrait');

        return ['bytes' => $pdf->output(), 'name' => ($isQuote ? 'Quotation-' : 'Invoice-').preg_replace('/[^A-Za-z0-9_-]+/', '-', (string) $number).'.pdf'];
    }
}
