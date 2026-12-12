<!DOCTYPE html>
<html>
<head>
<meta charset="utf-8">
<style>
  @page { margin: 90px 36px 80px 36px; }
  body { font-family: DejaVu Sans, sans-serif; font-size: 10px; color: #1f2937; }
  header { position: fixed; top: -76px; left: 0; right: 0; height: 60px; text-align: center; }
  header img { height: 44px; }
  footer { position: fixed; bottom: -66px; left: 0; right: 0; height: 56px; text-align: center; font-size: 8px; color: #374151; border-top: 1px solid #d1d5db; padding-top: 5px; }
  footer .co { color: #15803d; font-weight: bold; font-size: 10px; }
  h1 { font-size: 18px; margin: 0 0 2px; }
  .muted { color: #6b7280; }
  table { width: 100%; border-collapse: collapse; }
  .meta td { padding: 2px 0; vertical-align: top; }
  .meta td.l { width: 120px; color: #6b7280; }
  table.lines { margin-top: 14px; }
  table.lines th { background: #1e3a5f; color: #fff; font-size: 8.5px; text-transform: uppercase; padding: 5px 6px; text-align: left; }
  table.lines td { padding: 5px 6px; border-bottom: 1px solid #e5e7eb; }
  .r { text-align: right; white-space: nowrap; }
  tr.total td { font-weight: bold; font-size: 12px; border-top: 2px solid #1e3a5f; border-bottom: 0; }
  .box { border: 1px solid #e5e7eb; border-radius: 4px; padding: 8px 10px; margin-top: 12px; }
  .box h3 { margin: 0 0 4px; font-size: 10px; }
</style>
</head>
<body>
@php
  $m = fn ($v) => number_format((float) $v, 2);
  $name = $client?->legal_name ?: ($client?->company_name ?: $doc->client_name);
  $svc = (float) $doc->service_fees; $po = (float) $doc->patent_office_fees; $ex = (float) $doc->other_expenses;
  $disc = (float) $doc->discount_amount; $fx = (float) $doc->forex_charge_amount;
  $lutText = 'Supply meant for export under Letter of Undertaking without payment of IGST'
    .($lut ? ' (LUT '.$lut.($lutDate ? ', dated '.\Illuminate\Support\Carbon::parse($lutDate)->format('d M Y') : '').')' : '').'. No GST is charged.';
  $rateText = null;
  if ((float) $doc->exchange_rate > 0 && $currency === 'USD') {
    $rateText = 'Exchange rate used for our books: 1 USD = INR '.number_format((float) $doc->exchange_rate, 4)
      .($doc->rate_date ? ' ('.$doc->rate_date->format('d M Y').', '.$doc->rate_source.')' : '')
      .($doc->total_bcy ? ', equal to INR '.number_format((float) $doc->total_bcy, 2) : '').'.';
  }
@endphp
<header>@if(!empty($letterhead['logo_data_uri']))<img src="{{ $letterhead['logo_data_uri'] }}" alt="">@endif</header>
<footer><div class="co">{{ $letterhead['company_name'] }}</div>{{ $letterhead['address'] }}<br>{{ $letterhead['phone'] }} · {{ $letterhead['web'] }}</footer>

<h1>{{ $isQuote ? 'Quotation' : 'Invoice' }}</h1>
<div class="muted">{{ $isQuote ? 'Quotation' : 'Invoice' }} no. {{ $number }}</div>

<table class="meta" style="margin-top:10px"><tr>
  <td style="width:55%"><b>Bill to</b><br>{{ $name }}<br>@if($client?->client_code)<span class="muted">Client code {{ $client->client_code }}</span><br>@endif @if($doc->state_of_supply && $doc->state_of_supply !== 'Outside India'){{ $doc->state_of_supply }}@endif</td>
  <td>
    <table class="meta">
      <tr><td class="l">Date</td><td>{{ $doc->invoice_date?->format('d M Y') }}</td></tr>
      @if($doc->due_date && !$isQuote)<tr><td class="l">Due date</td><td>{{ $doc->due_date->format('d M Y') }}</td></tr>@endif
      @if($doc->payment_terms && !$isQuote)<tr><td class="l">Payment terms</td><td>{{ $doc->payment_terms }}</td></tr>@endif
      <tr><td class="l">Case</td><td>{{ $doc->docket_number }}</td></tr>
      @if($doc->patent_office_application_number)<tr><td class="l">Application no.</td><td>{{ $doc->patent_office_application_number }}</td></tr>@endif
      @if($doc->client_reference)<tr><td class="l">Your reference</td><td>{{ $doc->client_reference }}</td></tr>@endif
      @if($sac)<tr><td class="l">SAC</td><td>{{ $sac }}</td></tr>@endif
      <tr><td class="l">Place of supply</td><td>{{ $doc->place_of_supply ?: 'Outside India' }}</td></tr>
    </table>
  </td></tr></table>

@if($doc->invention_title)<div class="box"><h3>Matter</h3>{{ $doc->invention_title }}@if($doc->first_inventor_name)<br><span class="muted">First inventor: {{ $doc->first_inventor_name }}</span>@endif</div>@endif

<table class="lines">
  <thead><tr><th>Description</th><th class="r">Amount ({{ $currency }})</th></tr></thead>
  <tbody>
    @if($svc > 0)<tr><td>Professional fee @if($doc->service_code)<span class="muted">({{ collect([$doc->service_code, $doc->service_code_2, $doc->service_code_3])->filter()->implode(', ') }})</span>@endif</td><td class="r">{{ $m($svc) }}</td></tr>@endif
    @if($disc > 0)<tr><td>Discount</td><td class="r">- {{ $m($disc) }}</td></tr>@endif
    @if($po > 0)<tr><td>Official (patent office) fee</td><td class="r">{{ $m($po) }}</td></tr>@endif
    @if($ex > 0)<tr><td>Other expenses</td><td class="r">{{ $m($ex) }}</td></tr>@endif
    @if($fx > 0)<tr><td>Forex / bank conversion charges @if((float) $doc->forex_charge_pct > 0)<span class="muted">({{ rtrim(rtrim(number_format((float) $doc->forex_charge_pct, 2), '0'), '.') }}%)</span>@endif</td><td class="r">{{ $m($fx) }}</td></tr>@endif
    <tr class="total"><td>Total {{ $isQuote ? 'quoted' : 'payable' }}</td><td class="r">{{ $currency }} {{ $m($doc->invoice_amount) }}</td></tr>
  </tbody>
</table>

@if($doc->additional_information)<div class="box"><h3>Notes</h3>{{ $doc->additional_information }}</div>@endif

<div class="box">
  <h3>Export of services</h3>
  {{ $lutText }}
  @if($rateText)<br>{{ $rateText }}@endif
</div>

@if(!$isQuote && $bank)
<div class="box">
  <h3>Pay by wire transfer (SWIFT)</h3>
  @foreach(['account_name' => 'Account name', 'bank_name' => 'Bank', 'account_number' => 'Account no.', 'swift' => 'SWIFT', 'iban' => 'IBAN', 'branch' => 'Branch', 'address' => 'Bank address'] as $k => $label)
    @if(!empty($bank[$k]))<div><span class="muted">{{ $label }}:</span> {{ $bank[$k] }}</div>@endif
  @endforeach
  @if(!empty($bank['note']))<div class="muted" style="margin-top:4px">{{ $bank['note'] }}</div>@endif
  <div class="muted" style="margin-top:4px">Please quote invoice no. {{ $number }}. Bank charges at the remitter's end are borne by the sender.</div>
</div>
@endif
</body>
</html>
