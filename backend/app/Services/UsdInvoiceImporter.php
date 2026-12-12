<?php

namespace App\Services;

use App\Models\AuditLog;
use App\Models\Client;
use App\Models\PatentInvoiceIn;
use App\Models\RegisterPayment;
use App\Models\User;
use App\Services\Fx\FxRateService;
use App\Support\UsdBilling;
use App\Support\UsdFormBackfill;
use Carbon\Carbon;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;
use PhpOffice\PhpSpreadsheet\IOFactory;
use RuntimeException;

/**
 * Loads USD (export of services) invoices into the portal register from the firm's two sheets:
 *  - "register": the historic InvoiceTrak USD register (2018 to mid 2025), one row per invoice;
 *  - "form": the Google Form responses used from now on (Invoice No + Column 26 is the portal's own docket/UIN).
 * Rows are linked to the client by client code and to the case by docket, like the Zoho import. A preview writes nothing.
 * A repeat import skips identical rows, updates a changed row only while it is untouched (no payment, not edited in the
 * portal) and lists the rest. Everything is logged unpaid: payments are confirmed afterwards in the portal.
 */
class UsdInvoiceImporter
{
    public const SOURCE = 'usd_import';

    /** The fields the import owns on a row; their fingerprint tells a later import whether anyone has edited the row since. */
    private const HASHED = ['client_id', 'project_id', 'docket_number', 'invoice_uin', 'invoice_date', 'due_date', 'status', 'currency',
        'patent_office_fees', 'service_fees', 'other_expenses', 'discount_amount', 'invoice_amount'];

    private const LIST_CAP = 200;

    /** @var \Illuminate\Support\Collection|null firm staff, loaded once per import to match the sheet's names */
    private $staff = null;

    public function __construct(private readonly ZohoCaseMatcher $matcher, private readonly FxRateService $fx) {}

    /** The columns of the Form sheet, in order: the template, and the front of every export. */
    public const FORM_COLUMNS = ['S No', 'Sent/Pending', 'Column 26', 'Invoice No', 'Date', 'ClientCode', 'Entered By', 'Invention No', 'Invoice Date',
        "Client's reference", 'Patent office (WIPO Code)', 'First Inventor', 'Title', 'Application', 'Main services code', 'Service code 2', 'Service code 3',
        'Additional Info to Client', 'POS (Place of Supply)', 'client', 'POFee', 'Servicefee (Value in $)', 'Expenses', 'Remarks', 'Circle', 'Client manger',
        'Payment terms', 'Discount', 'currency'];

    /**
     * Reads a CSV or XLSX into header-keyed rows (headers normalised to lower-case letters and digits).
     *
     * @return array{0: string, 1: array<int, array<string, string>>}  [format, rows], each row with its sheet line under "_line"
     */
    public function load(string $path, string $ext): array
    {
        $grid = strtolower($ext) === 'xlsx' ? $this->grid($path) : $this->csvGrid($path);
        if ($grid === []) {
            throw new RuntimeException('The file is empty.');
        }
        $headers = array_map(fn ($h) => preg_replace('/[^a-z0-9]/', '', strtolower(trim((string) $h))), array_shift($grid));
        $format = $this->detect($headers);
        $rows = [];
        foreach ($grid as $i => $cells) {
            $row = ['_line' => (string) ($i + 2)];
            $any = false;
            foreach ($headers as $n => $h) {
                if ($h === '') {
                    continue;
                }
                $v = trim((string) ($cells[$n] ?? ''));
                $any = $any || $v !== '';
                // The first filled column wins when a header repeats.
                if (($row[$h] ?? '') === '') {
                    $row[$h] = $v;
                }
            }
            // Blank sheet rows (a lone serial number, say) are not invoices.
            $any = $any && (($row['clientcode'] ?? '') !== '' || ($row['invoiceno'] ?? '') !== '' || ($row['nuindocketref'] ?? '') !== '' || ($row['uin'] ?? '') !== '');
            if ($any) {
                $rows[] = $row;
            }
        }

        return [$format, $rows];
    }

    public function detect(array $headers): string
    {
        $set = array_flip($headers);
        if (isset($set['sentpending'], $set['invoiceno'])) {
            return 'form';
        }
        if (isset($set['nuindocketref'])) {
            return 'register';
        }
        throw new RuntimeException('This is not a USD invoice sheet. Use the InvoiceTrak USD register or the InvoiceTrak USD form export (see the template).');
    }

    /**
     * @return array<string, mixed>
     */
    public function run(string $path, string $ext, bool $dryRun, ?User $user = null, ?string $fileName = null, ?string $ip = null, ?string $agent = null): array
    {
        [$format, $rows] = $this->load($path, $ext);
        $clients = Client::query()->get(['id', 'client_code', 'legal_name', 'company_name'])->keyBy(fn ($c) => strtoupper(trim((string) $c->client_code)));
        $docketIndex = $this->matcher->globalDocketIndex();
        $prefixIndex = $this->matcher->globalDocketPrefixIndex();

        $report = ['format' => $format, 'rows' => count($rows), 'new' => 0, 'changed' => 0, 'identical' => 0, 'case_unmatched' => 0, 'applied' => ! $dryRun,
            'skipped' => [], 'skipped_count' => 0, 'blocked' => [], 'blocked_count' => 0, 'unmatched' => [], 'by_currency' => [], 'rate_missing' => 0, 'rates_added' => 0];

        $plans = $this->plans($format, $rows);
        $seen = [];
        $ready = [];
        foreach ($plans as $p) {
            $why = $p['skip'] ?? null;
            $client = $clients->get($p['client']);
            if (! $why && ! $client) {
                $why = 'Client code '.($p['client'] ?: '(blank)').' is not in the portal';
            } elseif (! $why && strtoupper(substr($p['client'], 3, 1)) !== 'Y') {
                $why = 'Client code '.$p['client'].' is not a USD account (4th character is not Y)';
            }
            if (! $why && isset($seen[strtoupper($p['uin'])])) {
                $why = 'Invoice number '.$p['uin'].' appears twice in this file (line '.$seen[strtoupper($p['uin'])].')';
            }
            if ($why) {
                $this->add($report, 'skipped', ['line' => $p['line'], 'number' => $p['uin'] ?: null, 'reason' => $why]);

                continue;
            }
            $seen[strtoupper($p['uin'])] = $p['line'];
            $ready[] = $p + ['client_model' => $client];
        }

        // Existing documents under the same numbers: ours (compare) or anyone else's (already in the portal).
        $existing = [];
        foreach (array_chunk(array_map(fn ($p) => $p['uin'], $ready), 500) as $chunk) {
            foreach (PatentInvoiceIn::where('type', 'invoice')->whereIn(DB::raw('UPPER(invoice_uin)'), array_map('strtoupper', $chunk))->get() as $row) {
                $existing[strtoupper((string) $row->invoice_uin)] = $row;
            }
        }

        $work = [];
        foreach ($ready as $p) {
            $project = $this->project($p, $docketIndex, $prefixIndex);
            $p['extra'] = $this->extras($p);
            $attrs = $this->attributes($p, $project);
            $row = $existing[strtoupper($p['uin'])] ?? null;
            if ($row && $row->source !== self::SOURCE) {
                $this->add($report, 'skipped', ['line' => $p['line'], 'number' => $p['uin'], 'reason' => 'Already in the portal register (source: '.($row->source ?: 'portal').')']);

                continue;
            }
            $cur = $attrs['currency'];
            $report['by_currency'][$cur] = ['count' => ($report['by_currency'][$cur]['count'] ?? 0) + 1, 'total' => round(($report['by_currency'][$cur]['total'] ?? 0) + ($attrs['status'] === 'Cancelled' ? 0 : $attrs['invoice_amount']), 2)];
            if (! $project) {
                $report['case_unmatched']++;
                $this->add($report, 'unmatched', ['line' => $p['line'], 'number' => $p['uin'], 'client' => $p['client']]);
            }
            if (! $row) {
                $report['new']++;
                $work[] = ['attrs' => $attrs, 'p' => $p, 'row' => null];

                continue;
            }
            $newHash = $this->fingerprint($attrs);
            if ($row->import_hash && $newHash === $row->import_hash && $this->fingerprint($row->only(self::HASHED)) === $row->import_hash) {
                $report['identical']++;

                continue;
            }
            if (! $row->import_hash || $this->fingerprint($row->only(self::HASHED)) !== $row->import_hash) {
                $this->add($report, 'blocked', ['line' => $p['line'], 'number' => $p['uin'], 'reason' => 'Edited in the portal since it was imported']);

                continue;
            }
            if ($row->payment_status !== 'Pending' || RegisterPayment::where('patent_invoice_in_id', $row->id)->exists()) {
                $this->add($report, 'blocked', ['line' => $p['line'], 'number' => $p['uin'], 'reason' => 'Has a payment recorded']);

                continue;
            }
            $report['changed']++;
            $work[] = ['attrs' => $attrs, 'p' => $p, 'row' => $row];
        }

        if ($dryRun || $work === []) {
            return $this->finish($report, $dryRun, $user, $fileName, $ip, $agent, []);
        }

        // Rates of each invoice date, from the ECB history (a failure leaves the INR value blank and says so).
        $rates = [];
        $newDocs = array_filter($work, fn ($w) => ! $w['row']);
        if ($newDocs) {
            $dates = array_map(fn ($w) => $w['attrs']['invoice_date'], $newDocs);
            try {
                $rates = $this->fx->history(min($dates), max($dates), array_unique(array_map(fn ($w) => $w['attrs']['currency'], $newDocs)));
                $report['rates_added'] = $this->fx->storeHistory($rates);
            } catch (\Throwable $e) {
                report($e);
                $rates = [];
            }
        }

        $clientIds = [];
        foreach (array_chunk($work, 100) as $chunk) {
            DB::transaction(function () use ($chunk, $rates, $user, &$report, &$clientIds) {
                foreach ($chunk as $w) {
                    $a = $w['attrs'];
                    $hash = $this->fingerprint($a);
                    $balance = $a['status'] === 'Sent' ? $a['invoice_amount'] : 0;
                    if ($w['row']) {
                        $rate = (float) $w['row']->exchange_rate;
                        $w['row']->update($a + ['balance_due' => $balance, 'total_bcy' => $rate > 0 ? round($a['invoice_amount'] * $rate, 2) : null, 'import_hash' => $hash]);
                    } else {
                        $rate = $this->rate($rates, $a['invoice_date'], $a['currency']);
                        if (! $rate) {
                            $report['rate_missing']++;
                        }
                        PatentInvoiceIn::create($a + $w['p']['extra'] + [
                            'type' => 'invoice', 'source' => self::SOURCE, 'created_by_id' => $user?->id, 'payment_status' => 'Pending', 'balance_due' => $balance,
                            'supply_type' => 'export_lut', 'forex_charge_pct' => 0, 'forex_charge_amount' => 0, 'rate_overridden' => false, 'import_hash' => $hash,
                            'exchange_rate' => $rate ? $rate['rate'] : null, 'rate_date' => $rate['date'] ?? null, 'rate_source' => $rate ? $this->fx->backfillSource() : null,
                            'total_bcy' => $rate ? round($a['invoice_amount'] * $rate['rate'], 2) : null,
                        ]);
                    }
                    $clientIds[$a['client_id']] = true;
                }
            });
        }
        foreach (array_keys($clientIds) as $id) {
            ClientLedgerSync::queue((int) $id);
        }

        return $this->finish($report, false, $user, $fileName, $ip, $agent, array_keys($clientIds));
    }

    /** @return array<string, mixed> */
    private function finish(array $report, bool $dryRun, ?User $user, ?string $fileName, ?string $ip, ?string $agent, array $clientIds): array
    {
        if (! $dryRun) {
            Cache::increment('dashboard_v');
            AuditLog::create(['user_id' => $user?->id, 'action' => 'import_usd_invoices', 'subject_type' => 'Finance', 'subject_id' => 0,
                'metadata' => ['file' => $fileName] + array_intersect_key($report, array_flip(['format', 'rows', 'new', 'changed', 'identical', 'skipped_count', 'blocked_count', 'case_unmatched', 'rate_missing'])),
                'ip_address' => $ip, 'user_agent' => $agent]);
        }

        return $report;
    }

    /**
     * One canonical plan per sheet row.
     *
     * @param  array<int, array<string, string>>  $rows
     * @return array<int, array<string, mixed>>
     */
    private function plans(string $format, array $rows): array
    {
        $plans = [];
        foreach ($rows as $r) {
            $plans[] = $format === 'form' ? $this->formPlan($r) : $this->registerPlan($r);
        }
        if ($format === 'register') {
            // The old register has no running suffix: the n-th invoice on a docket (by date) is docket, docket/1, docket/2 ...
            $order = array_keys($plans);
            usort($order, fn ($a, $b) => [$plans[$a]['date'] ?? '9999', $a] <=> [$plans[$b]['date'] ?? '9999', $b]);
            $count = [];
            foreach ($order as $i) {
                if (! empty($plans[$i]['skip']) || $plans[$i]['base'] === '') {
                    continue;
                }
                $k = strtoupper($plans[$i]['base']);
                $n = $count[$k] = ($count[$k] ?? -1) + 1;
                $plans[$i]['uin'] = $n === 0 ? $plans[$i]['base'] : $plans[$i]['base'].'/'.$n;
            }
        }

        return $plans;
    }

    /** @param array<string, string> $r */
    private function formPlan(array $r): array
    {
        $client = strtoupper($this->g($r, 'clientcode'));
        $office = strtoupper($this->g($r, 'patentofficewipocode', 'patentoffice'));
        $svc = strtoupper($this->g($r, 'mainservicescode'));
        $number = $this->g($r, 'invoiceno');
        $suffix = $this->g($r, 'column26');
        $suffix = $suffix !== '' && $suffix[0] !== '/' ? '/'.$suffix : $suffix;
        $invention = preg_replace('/\D/', '', $this->g($r, 'inventionno'));
        if ($number === '' && $client !== '' && $invention !== '' && $office !== '' && $svc !== '') {
            $number = $client.str_pad($invention, 3, '0', STR_PAD_LEFT).$office.$svc;     // a cancelled row without a number
        }
        $uin = $number === '' ? '' : $number.($suffix !== '' && ! str_contains($number, '/') ? $suffix : '');
        $status = strtolower($this->g($r, 'sentpending'));
        $status = str_contains($status, 'cancel') ? 'Cancelled' : ($status === 'sent' ? 'Sent' : 'Draft');
        $date = $this->date($this->g($r, 'invoicedate')) ?? $this->date($this->g($r, 'date'));
        $po = $this->money($this->g($r, 'pofee'));
        $service = $this->money($this->gp($r, 'servicefee'));
        $expenses = $this->money($this->gp($r, 'expenses'));
        $discount = $this->money($this->g($r, 'discount'));
        $terms = $this->g($r, 'paymentterms');

        return $this->common($r, [
            'line' => $r['_line'], 'client' => $client, 'uin' => $uin, 'base' => $uin === '' ? '' : preg_replace('#/\d+$#', '', $uin), 'date' => $date?->toDateString(),
            'currency' => $this->g($r, 'currency'), 'office' => $office, 'invention' => $invention, 'svc' => [$svc, strtoupper($this->g($r, 'servicecode2')), strtoupper($this->g($r, 'servicecode3'))],
            'po' => $po, 'service' => $service, 'expenses' => $expenses, 'discount' => min($discount, $service), 'total' => null, 'status' => $status,
            'info' => $this->g($r, 'additionalinfotoclient'), 'pos' => $this->g($r, 'posplaceofsupply'), 'owner' => $this->g($r, 'client'),
            'terms' => $terms, 'received' => 0.0, 'legacy' => null,
            'inventor' => $this->g($r, 'firstinventor'), 'title' => $this->g($r, 'title'), 'application' => $this->g($r, 'application'), 'ref' => $this->g($r, 'clientsreference'), 'entity' => '',
            'entered' => $this->g($r, 'enteredby'), 'circle' => $this->g($r, 'circle'), 'manager' => $this->gp($r, 'clientman'),
            'notes' => array_filter([$this->g($r, 'remarks')]),
        ]);
    }

    /** @param array<string, string> $r */
    private function registerPlan(array $r): array
    {
        $client = strtoupper($this->g($r, 'clientcode'));
        $office = strtoupper($this->gp($r, 'patentoffice'));
        $invention = preg_replace('/\D/', '', $this->gp($r, 'invention'));
        $svc = strtoupper($this->g($r, 'servicecode1'));
        $legacy = $this->g($r, 'uin');
        $docket = strtoupper(preg_replace('#/\d+$#', '', $this->g($r, 'nuindocketref')));
        if ($docket === '' && $client !== '' && $invention !== '' && $office !== '' && $svc !== '') {
            $docket = $client.str_pad($invention, 3, '0', STR_PAD_LEFT).$office.$svc;
        }
        $base = $docket !== '' ? $docket : strtoupper($legacy);
        $po = $this->money($this->g($r, 'pofee'));
        $service = $this->money($this->gp($r, 'servicefee'));
        $expenses = $this->money($this->g($r, 'expenses'));
        $total = $this->g($r, 'invamount') === '' ? null : $this->money($this->g($r, 'invamount'));
        $received = $this->money($this->g($r, 'received'));

        return $this->common($r, [
            'line' => $r['_line'], 'client' => $client, 'uin' => '', 'base' => $base, 'date' => ($this->date($this->g($r, 'date')))?->toDateString(),
            'currency' => $this->g($r, 'currency'), 'office' => $office, 'invention' => $invention, 'svc' => [$svc, strtoupper($this->g($r, 'servicecode2')), strtoupper($this->g($r, 'servicecode3'))],
            'po' => $po, 'service' => $service, 'expenses' => $expenses, 'discount' => 0.0, 'total' => $total, 'status' => 'Sent',
            'info' => $this->gp($r, 'additionalinfo'), 'pos' => $this->g($r, 'supplyat'), 'owner' => $this->g($r, 'clientownerofip'),
            'terms' => '', 'received' => $received, 'legacy' => $legacy ?: null, 'docket_from_sheet' => $docket !== '',
            'inventor' => $this->g($r, 'firstinventor'), 'title' => $this->g($r, 'title'), 'application' => $this->g($r, 'application'), 'ref' => $this->g($r, 'clientsreference'), 'entity' => $this->g($r, 'entitystatus'),
            'entered' => $this->g($r, 'enteredby'),
            'notes' => array_filter([$this->g($r, 'remarks'), $this->label('Legacy UIN', $legacy),
                $received > 0 ? 'Received per old register: '.number_format($received, 2) : null]),
            'extra_fees' => ['attorney_fees' => $this->money($this->g($r, 'attorneyfee')), 'consultant_fees' => $this->money($this->g($r, 'consultantfee')), 'referral_fees' => $this->money($this->g($r, 'referralfee'))],
        ]);
    }

    /** Fields every sheet shares: currency, totals, the skip reasons. */
    private function common(array $r, array $p): array
    {
        $cur = strtoupper(trim($p['currency']));
        $cur = in_array($cur, ['', 'US', 'USD', '$'], true) ? 'USD' : $cur;
        if ($cur === 'INR') {
            $p['skip'] = 'Currency is INR: this is not a USD account invoice';
        } elseif (! preg_match('/^[A-Z]{3}$/', $cur)) {
            $p['skip'] = 'Currency "'.$p['currency'].'" is not a currency code: fix it in the sheet';
        }
        $p['currency'] = $cur;
        $p['total'] = $p['total'] ?? round($p['po'] + $p['service'] - $p['discount'] + $p['expenses'], 2);
        if (empty($p['skip']) && $p['uin'] === '' && $p['base'] === '') {
            $p['skip'] = 'No invoice number, and not enough (client, invention, office, service) to make one';
        } elseif (empty($p['skip']) && ! $p['date']) {
            $p['skip'] = 'No readable invoice date';
        } elseif (empty($p['skip']) && $p['status'] !== 'Cancelled' && $p['total'] <= 0) {
            $p['skip'] = 'No amount';
        }
        $p['extra_fees'] ??= [];

        return $p;
    }

    /** The descriptive fields set when a row is first created (the import does not overwrite them later). @return array<string, mixed> */
    private function extras(array $p): array
    {
        $client = $p['client_model'];
        $svc = array_values(array_filter($p['svc']));
        $info = trim((string) $p['info']);
        $staff = $this->staff ??= User::whereIn('role', User::FIRM_STAFF_ROLES)->get(['id', 'name']);
        $enteredId = UsdFormBackfill::person($staff, $p['entered'] ?? '');
        $managerId = UsdFormBackfill::person($staff, $p['manager'] ?? '');
        $notes = $p['notes'];
        if (! $enteredId) {
            $notes[] = $this->label('Entered by', (string) ($p['entered'] ?? ''));
        }
        if (! $managerId) {
            $notes[] = $this->label('Client manager', (string) ($p['manager'] ?? ''));
        }
        $notes = array_filter($notes);
        $terms = trim((string) ($p['terms'] ?? ''));
        $usd = UsdBilling::settings();

        return ['client_code_prefix' => substr($p['client'], 0, 10), 'invention_number' => $p['invention'] ?: null, 'patent_office_code' => $p['office'] ?: null,
            'first_inventor_name' => $p['inventor'] ?: null, 'invention_title' => $p['title'] ?: null, 'service_code' => $svc[0] ?? null,
            'client_name' => $p['owner'] ?: ($client->legal_name ?: $client->company_name), 'client_reference' => substr($p['ref'], 0, 50) ?: null, 'entity_status' => $p['entity'] ?: null,
            'patent_office_application_number' => $p['application'] ?: null, 'state_of_supply' => $p['pos'] ?: null,
            'place_of_supply' => 'Outside India'.($p['pos'] ? ' ('.$p['pos'].')' : ''), 'additional_information' => $info ?: null,
            'remarks' => implode(' | ', $notes) ?: null, 'uin_old' => $p['legacy'],
            'entered_by_id' => $enteredId, 'client_manager_id' => $managerId, 'circle' => UsdFormBackfill::circle($p['circle'] ?? null),
            'payment_terms' => $terms !== '' ? mb_substr($terms, 0, 120) : null, 'payment_days' => preg_match('/(\d+)\s*days?/i', $terms, $m) ? (int) $m[1] : null,
            'service_code_2' => $svc[1] ?? null, 'service_code_3' => $svc[2] ?? null,
            'lut_number' => $usd['lut_number'], 'lut_date' => $usd['lut_date'], 'sac_code' => $usd['sac_code']] + ($p['extra_fees'] ?? []);
    }

    /** @return array<string, mixed> the fields the import owns and keeps in step with the sheet */
    private function attributes(array $p, $project): array
    {
        $client = $p['client_model'];
        $docket = $p['uin'] !== '' ? preg_replace('#/\d+$#', '', $p['uin']) : $p['base'];
        $date = $p['date'];
        $due = $date;
        if (preg_match('/(\d+)\s*days?/i', (string) $p['terms'], $m)) {
            $due = Carbon::parse($date)->addDays((int) $m[1])->toDateString();
        }

        return [
            'client_id' => $client->id, 'project_id' => $project?->id, 'docket_number' => $docket, 'invoice_uin' => $p['uin'], 'invoice_date' => $date, 'due_date' => $due,
            'status' => $p['status'], 'currency' => $p['currency'], 'patent_office_fees' => $p['po'], 'service_fees' => $p['service'], 'other_expenses' => $p['expenses'],
            'discount_amount' => $p['discount'], 'discount_percentage' => $p['service'] > 0 ? round($p['discount'] / $p['service'] * 100, 2) : 0, 'invoice_amount' => $p['total'],
        ];
    }

    private function project(array $p, $docketIndex, $prefixIndex)
    {
        $docket = strtoupper($p['uin'] !== '' ? preg_replace('#/\d+$#', '', $p['uin']) : $p['base']);
        $hit = $docketIndex->get($docket) ?? $prefixIndex->get(substr($docket, 0, 9));
        // A case of another client is never linked.
        if ($hit && (int) $hit->client_id !== (int) $p['client_model']->id) {
            return null;
        }

        return $hit;
    }

    /** @return array{rate: float, date: string}|null INR per 1 unit of the currency on or before the date */
    private function rate(array $history, string $date, string $currency): ?array
    {
        $day = $history[$date] ?? null;
        $inr = $day['INR'] ?? null;
        if (! $inr) {
            return null;
        }
        if ($currency === 'USD') {
            return ['rate' => round($inr, 6), 'date' => $date];
        }
        $perUsd = $day[$currency] ?? null;

        return $perUsd ? ['rate' => round($inr / $perUsd, 6), 'date' => $date] : null;
    }

    /** @param array<string, mixed> $a */
    private function fingerprint(array $a): string
    {
        $out = [];
        foreach (self::HASHED as $k) {
            $v = $a[$k] ?? null;
            $out[] = $v instanceof \DateTimeInterface ? $v->format('Y-m-d') : (is_numeric($v) && ! in_array($k, ['docket_number', 'invoice_uin'], true) ? number_format((float) $v, 2, '.', '') : trim((string) $v));
        }

        return md5(implode('|', $out));
    }

    private function add(array &$report, string $list, array $item): void
    {
        $report[$list.'_count'] = ($report[$list.'_count'] ?? 0) + 1;
        if (count($report[$list]) < self::LIST_CAP) {
            $report[$list][] = $item;
        }
    }

    /** @param array<string, string> $r */
    private function g(array $r, string ...$keys): string
    {
        foreach ($keys as $k) {
            if (($r[$k] ?? '') !== '') {
                return $r[$k];
            }
        }

        return '';
    }

    /** First column whose normalised header starts with the prefix. @param array<string, string> $r */
    private function gp(array $r, string $prefix): string
    {
        foreach ($r as $k => $v) {
            if ($k !== '_line' && str_starts_with((string) $k, $prefix) && $v !== '') {
                return $v;
            }
        }

        return '';
    }

    private function label(string $label, string $value): ?string
    {
        return $value === '' ? null : $label.': '.$value;
    }

    private function money(string $v): float
    {
        $n = preg_replace('/[^0-9.\-]/', '', str_replace(',', '', $v));

        return in_array($n, ['', '-', '.'], true) ? 0.0 : round((float) $n, 2);
    }

    private function date(string $v): ?Carbon
    {
        $v = trim($v);
        if ($v === '') {
            return null;
        }
        // Two-digit years first: "15-Nov-18" must not be read as the year 18, and a time of day must not be trailing data.
        foreach (['j-M-y', 'j-M-Y', 'n/j/Y G:i:s', 'n/j/Y G:i', 'n/j/Y', 'Y-m-d H:i:s', 'Y-m-d'] as $format) {
            $d = \DateTime::createFromFormat($format, $v);
            $e = \DateTime::getLastErrors();
            if ($d && (! $e || ($e['warning_count'] === 0 && $e['error_count'] === 0))) {
                return Carbon::instance($d)->startOfDay();
            }
        }

        return null;
    }

    /** @return array<int, array<int, string>> */
    private function csvGrid(string $path): array
    {
        $handle = fopen($path, 'rb');
        if (! $handle) {
            throw new RuntimeException('The file could not be read.');
        }
        $grid = [];
        while (($cells = fgetcsv($handle, 0, ',', '"', '')) !== false) {
            if ($grid === [] && isset($cells[0])) {
                $cells[0] = preg_replace('/^\xEF\xBB\xBF/', '', (string) $cells[0]);
            }
            $grid[] = array_map(fn ($c) => (string) $c, $cells);
        }
        fclose($handle);

        return $grid;
    }

    /** @return array<int, array<int, string>> */
    private function grid(string $path): array
    {
        $sheet = IOFactory::load($path)->getActiveSheet();

        return array_map(fn ($row) => array_map(fn ($c) => (string) $c, $row), $sheet->toArray(null, true, true, false));
    }
}
