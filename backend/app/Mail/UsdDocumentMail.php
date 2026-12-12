<?php

namespace App\Mail;

use App\Models\PatentInvoiceIn;
use Illuminate\Bus\Queueable;
use Illuminate\Mail\Mailable;
use Illuminate\Mail\Mailables\Attachment;
use Illuminate\Mail\Mailables\Content;
use Illuminate\Mail\Mailables\Envelope;
use Illuminate\Queue\SerializesModels;

/** A USD quotation or invoice, PDF attached, sent to the client from USD Accounts. */
class UsdDocumentMail extends Mailable
{
    use Queueable, SerializesModels;

    public function __construct(public PatentInvoiceIn $doc, public string $clientName, public string $pdfBytes, public string $pdfName) {}

    public function envelope(): Envelope
    {
        $kind = $this->doc->type === 'quote' ? 'Quotation' : 'Invoice';

        return new Envelope(subject: "{$kind} {$this->doc->invoice_uin} — {$this->doc->docket_number}");
    }

    public function content(): Content
    {
        return new Content(view: 'emails.usd-document');
    }

    /** @return array<int, Attachment> */
    public function attachments(): array
    {
        return [Attachment::fromData(fn () => $this->pdfBytes, $this->pdfName)->withMime('application/pdf')];
    }
}
