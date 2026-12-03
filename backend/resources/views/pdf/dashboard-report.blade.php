<!DOCTYPE html>
<html>
<head>
<meta charset="utf-8">
<style>
  @page { margin: 92px 34px 78px 34px; }
  body { font-family: DejaVu Sans, sans-serif; font-size: 8.6px; color: #1f2937; }
  header { position: fixed; top: -78px; left: 0; right: 0; height: 60px; text-align: center; }
  header img { height: 44px; }
  footer { position: fixed; bottom: -64px; left: 0; right: 0; height: 56px; text-align: center; font-size: 8.2px; color: #374151; border-top: 1px solid #d1d5db; padding-top: 5px; }
  footer .co { color: #15803d; font-weight: bold; font-size: 10px; }
  footer .page:after { content: "Page " counter(page); }
  h1 { font-size: 15px; margin: 0 0 2px; }
  .muted { color: #6b7280; }
  .tiles { width: 100%; border-collapse: separate; border-spacing: 5px; margin: 8px -5px 4px; }
  .tile { background: #f8fafc; border: 1px solid #e5e7eb; border-radius: 6px; padding: 6px 7px; }
  .tile b { display: block; font-size: 12.5px; }
  .tile span { font-size: 7.5px; text-transform: uppercase; color: #6b7280; letter-spacing: .3px; }
  .tile.hot { background: #fef2f2; border-color: #fecaca; }
  h2 { font-size: 11px; margin: 12px 0 4px; padding-bottom: 2px; border-bottom: 1.5px solid #1e3a5f; color: #1e3a5f; }
  table.data { width: 100%; border-collapse: collapse; }
  table.data th { background: #1e3a5f; color: #fff; font-size: 7.6px; text-transform: uppercase; padding: 4px 4px; text-align: left; }
  table.data td { padding: 3.2px 4px; border-bottom: 1px solid #eef2f7; vertical-align: top; word-wrap: break-word; }
  table.data tr:nth-child(even) td { background: #f9fafb; }
  .r { text-align: right; white-space: nowrap; }
  .bar { height: 9px; background: #3b82f6; display: inline-block; vertical-align: middle; border-radius: 2px; }
  .bar.c { background: #10b981; }
  .bar.o { background: #f59e0b; }
  .bar.p { background: #8b5cf6; }
  .chart td { padding: 2px 3px; font-size: 8px; vertical-align: middle; }
  .seal { margin-top: 12px; width: 260px; margin-left: auto; }
  .seal td { vertical-align: middle; }
  .seal img { width: 52px; height: 52px; }
  .seal .n { font-weight: bold; font-size: 8.6px; color: #92400e; }
  .seal .n.u { color: #475569; }
  .seal .m { font-size: 7.4px; color: #6b7280; line-height: 1.35; }
  .more { font-size: 7.6px; color: #6b7280; font-style: italic; padding-top: 3px; }
  .split td { vertical-align: top; }
  .note { font-size: 8px; color: #475569; margin: 3px 0 0; }
</style>
</head>
<body>
@php
  $inr = fn ($v) => '₹'.number_format((float) $v, 2);
  $isClient = ($d['audience'] ?? 'staff') === 'client';
  $tables = \App\Services\Reports\DashboardReportData::tables($d);
  $charted = ['Key figures', 'Billed vs collected', 'Outstanding by age'];
  $fin = $d['finance'] ?? null;
  $dl = $d['deadlines'] ?? null;
  $maxM = $fin ? max(1, collect($fin['monthly'])->max(fn ($m) => max($m['billed'], $m['collected']))) : 1;
  $maxA = $fin ? max(1, collect($fin['ageing'])->max('amount')) : 1;
  $limit = 60;
@endphp
<header>@if ($letterhead['logo_data_uri'])<img src="{{ $letterhead['logo_data_uri'] }}" alt="">@endif</header>
<footer>
  <div class="co">{{ $letterhead['company_name'] }}</div>
  <div>{{ $letterhead['address'] }}</div>
  <div>☎ {{ $letterhead['phone'] }} | Web: {{ $letterhead['web'] }} &nbsp;·&nbsp; <span class="page"></span></div>
</footer>

<h1>{{ $title }}</h1>
<div class="muted">Client: {{ $d['client'] }} · As at {{ now()->format('d M Y, H:i') }}</div>

<table class="tiles"><tr>
  @foreach ($d['kpis'] as $k)
    <td class="tile"><b>{{ $k['format'] === 'inr' ? $inr($k['value']) : ($k['format'] === 'percent' ? $k['value'].'%' : number_format((float) $k['value'])) }}</b><span>{{ $k['label'] }}</span></td>
  @endforeach
</tr></table>

@if ($fin)
  <table class="split" width="100%"><tr>
    <td width="58%">
      <h2>Billed vs collected: 12 months</h2>
      <table class="chart" width="100%">
        @foreach ($fin['monthly'] as $m)
          <tr><td width="14%" class="muted">{{ $m['month'] }}</td>
            <td><span class="bar" style="width: {{ max(1, round($m['billed'] / $maxM * 170)) }}px"></span> <span class="muted">{{ $inr($m['billed']) }}</span><br>
                <span class="bar c" style="width: {{ max(1, round($m['collected'] / $maxM * 170)) }}px"></span> <span class="muted">{{ $inr($m['collected']) }}</span></td></tr>
        @endforeach
      </table>
      <div class="muted" style="margin-top:3px"><span class="bar" style="width:10px"></span> Billed &nbsp; <span class="bar c" style="width:10px"></span> Collected</div>
    </td>
    <td width="42%" style="padding-left:12px">
      <h2>Outstanding by age</h2>
      <table class="chart" width="100%">
        @foreach ($fin['ageing'] as $a)
          <tr><td width="30%">{{ $a['label'] }}</td><td><span class="bar o" style="width: {{ max(1, round($a['amount'] / $maxA * 120)) }}px"></span> {{ $inr($a['amount']) }} ({{ $a['count'] }})</td></tr>
        @endforeach
      </table>
      <h2>Collection rate</h2>
      <div><b style="font-size:13px">{{ $fin['collection']['rate'] }}%</b> <span class="muted">paid {{ $inr($fin['collection']['paid']) }} of {{ $inr($fin['collection']['base']) }} (invoices {{ $inr($fin['collection']['invoiced']) }} + open quotes {{ $inr($fin['collection']['quoted']) }})</span></div>
      <div class="note">A part-paid invoice or quote counts only its remaining balance as outstanding.</div>
    </td>
  </tr></table>
@endif

@if ($dl)
  @php $by = $dl['summary']['by_owner']; @endphp
  <h2>Statutory deadline risk</h2>
  <table class="tiles"><tr>
    @foreach ([['overdue', 'Overdue', true], ['next_7_days', 'Next 7 days', false], ['unreviewed', $isClient ? 'Dates being verified' : 'Unreviewed', false], ['critical', 'Critical', true]] as [$key, $label, $hot])
      <td class="tile {{ $hot && $dl['summary'][$key] > 0 ? 'hot' : '' }}"><b>{{ $dl['summary'][$key] }}</b><span>{{ $label }}</span><br>
        <span>{{ $isClient ? 'You' : 'Client' }} {{ $by[$key]['client'] }} · Us {{ $by[$key]['us'] }}</span></td>
    @endforeach
  </tr></table>
  @if ($isClient && ($dl['summary']['unreviewed_detail']['count'] ?? 0) > 0)
    <div class="note"><b>Being verified:</b> {{ $dl['summary']['unreviewed_detail']['count'] }} date(s) our attorneys are still confirming{{ $dl['summary']['unreviewed_detail']['earliest_due'] ? ', earliest '.$dl['summary']['unreviewed_detail']['earliest_due'] : '' }}. They are tracked now and become final once confirmed.</div>
  @endif
@endif

@foreach ($tables as $t)
  @continue(in_array($t['name'], $charted, true) || ($t['name'] === 'Deadline risk'))
  <h2>{{ $t['name'] }} ({{ count($t['rows']) }})</h2>
  <table class="data">
    <tr>@foreach ($t['columns'] as $i => $col)<th class="{{ in_array($i, $t['money'], true) ? 'r' : '' }}">{{ $col }}</th>@endforeach</tr>
    @forelse (array_slice($t['rows'], 0, $limit) as $row)
      <tr>@foreach ($row as $i => $v)<td class="{{ in_array($i, $t['money'], true) ? 'r' : '' }}">{{ in_array($i, $t['money'], true) && is_numeric($v) ? $inr($v) : (is_scalar($v) ? $v : '') }}</td>@endforeach</tr>
    @empty
      <tr><td colspan="{{ count($t['columns']) }}" class="muted">Nothing here.</td></tr>
    @endforelse
  </table>
  @if (count($t['rows']) > $limit)<div class="more">{{ count($t['rows']) - $limit }} more rows: see the Excel export.</div>@endif
@endforeach

<table class="seal"><tr>
  <td width="58"><img src="{{ $seal }}" alt=""></td>
  <td>
    @if ($signature)
      <div class="n">Digitally signed · {{ $signature['name'] }}</div>
      <div class="m">{{ $signature['role'] }} · {{ $signature['at'] }}<br>Code {{ $signature['code'] }} · verify at {{ $signature['url'] }}</div>
    @else
      <div class="n u">Unsigned draft</div>
      <div class="m">Generated without a signature PIN.</div>
    @endif
  </td>
</tr></table>
</body>
</html>
