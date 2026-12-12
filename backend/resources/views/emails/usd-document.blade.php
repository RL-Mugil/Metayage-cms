<!DOCTYPE html>
<html lang="en">
<head><meta charset="UTF-8"><title>{{ $doc->type === 'quote' ? 'Quotation' : 'Invoice' }}</title></head>
<body style="margin:0;padding:24px;background:#f4f4f5;font-family:Arial,sans-serif;color:#18181b">
  <div style="max-width:560px;margin:0 auto;background:#fff;border-radius:10px;padding:28px 32px">
    <p>Dear {{ $clientName }},</p>
    <p>Please find attached {{ $doc->type === 'quote' ? 'our quotation' : 'our invoice' }} <b>{{ $doc->invoice_uin }}</b> for case {{ $doc->docket_number }}@if($doc->invention_title) ({{ $doc->invention_title }})@endif.</p>
    <table style="width:100%;border-collapse:collapse;margin:16px 0">
      <tr><td style="color:#71717a;padding:4px 0">Date</td><td style="text-align:right">{{ $doc->invoice_date?->format('d M Y') }}</td></tr>
      @if($doc->type !== 'quote' && $doc->due_date)<tr><td style="color:#71717a;padding:4px 0">Due</td><td style="text-align:right">{{ $doc->due_date->format('d M Y') }}</td></tr>@endif
      <tr><td style="color:#71717a;padding:4px 0;border-top:1px solid #e4e4e7"><b>Total</b></td><td style="text-align:right;border-top:1px solid #e4e4e7"><b>{{ $doc->currency }} {{ number_format((float) $doc->invoice_amount, 2) }}</b></td></tr>
    </table>
    <p>Wire details are on the {{ $doc->type === 'quote' ? 'invoice we will send once you approve' : 'attached invoice' }}. Please reply to this email with any question.</p>
    <p style="color:#a1a1aa;font-size:12px;margin-top:24px">Metayage / MYPL</p>
  </div>
</body>
</html>
