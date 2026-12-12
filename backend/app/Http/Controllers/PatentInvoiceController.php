<?php

namespace App\Http\Controllers;

use App\Models\AuditLog;
use App\Models\PatentInvoiceIn;
use App\Models\Project;
use App\Models\Client;
use App\Services\PatentInvoiceUinService;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;

class PatentInvoiceController extends Controller
{
    // ── GST computation (Karnataka → CGST+SGST, others → IGST) ─────────────────

    private function computeGst(string $stateOfSupply, float $serviceFees): array
    {
        $isKarnataka = strtolower(trim($stateOfSupply)) === 'karnataka';
        if ($isKarnataka) {
            $cgst = round($serviceFees * 0.09, 2);
            $sgst = round($serviceFees * 0.09, 2);
            return ['igst' => 0.0, 'cgst' => $cgst, 'sgst' => $sgst];
        }
        return ['igst' => round($serviceFees * 0.18, 2), 'cgst' => 0.0, 'sgst' => 0.0];
    }

    // ── Invoice UIN serial ────────────────────────────────────────────────────────
    // First invoice for a project/type → docket_number
    // Second → docket_number/1, third → docket_number/2, etc.
    // (extracted to PatentInvoiceUinService so RenewalActionController's renewal
    // invoices use the exact same numbering)

    private function computeUin(string $docketNumber, string $type, ?int $excludeId = null): string
    {
        return app(PatentInvoiceUinService::class)->next($docketNumber, $type, $excludeId);
    }

    // ── Compute derived totals ────────────────────────────────────────────────────

    private function computeTotals(array $data, bool $export = false, float $forexPct = 0.0, ?float $exactDiscount = null): array
    {
        $pof          = (float) ($data['patent_office_fees'] ?? 0);
        $svc          = (float) ($data['service_fees']       ?? 0);
        $other        = (float) ($data['other_expenses']     ?? 0);
        $state        = $data['state_of_supply'] ?? '';

        // Discount applies to the professional (service) fee only — government
        // fees are statutory and never discounted — and is taken off before GST,
        // so GST is charged on the net service fee, not the pre-discount one.
        $discountPct  = (float) ($data['discount_percentage'] ?? 0);
        $discountAmt  = $exactDiscount !== null ? round(min(max($exactDiscount, 0), $svc), 2) : round($svc * ($discountPct / 100), 2);
        if ($exactDiscount !== null) {
            $data['discount_percentage'] = $svc > 0 ? round($discountAmt / $svc * 100, 2) : 0;
        }
        $netSvc       = $svc - $discountAmt;

        // Export of services under LUT: no GST. The forex / bank conversion charge is its own billed line.
        $gst          = $export ? ['igst' => 0.0, 'cgst' => 0.0, 'sgst' => 0.0] : $this->computeGst($state, $netSvc);
        $forex        = $export ? round(($pof + $netSvc + $other) * ($forexPct / 100), 2) : 0.0;
        $invoiceAmt   = $pof + $netSvc + $gst['igst'] + $gst['cgst'] + $gst['sgst'] + $other + $forex;
        $netRevenue   = $invoiceAmt
                        - (float) ($data['attorney_fees']   ?? 0)
                        - (float) ($data['consultant_fees'] ?? 0)
                        - (float) ($data['referral_fees']   ?? 0);

        return array_merge($data, [
            'discount_amount' => $discountAmt,
            'forex_charge_amount' => $forex,
            'igst_amount'    => $gst['igst'],
            'cgst_amount'    => $gst['cgst'],
            'sgst_amount'    => $gst['sgst'],
            'invoice_amount' => round($invoiceAmt, 2),
            'net_revenue'    => round($netRevenue, 2),
        ]);
    }

    /**
     * Export-of-services (USD) fields for a foreign client: currency, LUT, SAC, place of supply and the frozen rate.
     * The rate is the latest published at issue time (IST); finance may override it with a reason. Once a document has
     * a rate it keeps it, so a later rate move never changes an issued amount.
     *
     * @param array<string, mixed> $input request values
     * @return array<string, mixed>
     */
    private function exportFields(array $input, ?PatentInvoiceIn $existing = null): array
    {
        return \App\Support\UsdBilling::exportFields($input, $existing);
    }

    // ── LIST ──────────────────────────────────────────────────────────────────────

    public function index(Request $request)
    {
        $user = $request->user();
        $q    = PatentInvoiceIn::with(['project:id,project_code,docket_number', 'client:id,company_name,legal_name,client_code'])
            // Newest document first (imported Zoho records all share one created_at).
            ->orderByRaw('invoice_date DESC NULLS LAST')->orderByDesc('id');

        // Shared with the KPI cards (FinanceFigures::applyRegisterFilters): search covers the client code too.
        \App\Services\FinanceFigures::applyRegisterFilters($q, $request->only(\App\Services\FinanceFigures::REGISTER_FILTERS));
        // Imported rows still needing a look: no client matched, or the fee split not available yet.
        if ($request->boolean('needs_attention')) {
            $q->where(fn ($w) => $w->whereNull('client_id')->orWhereNull('project_id')->orWhere('amount_split_pending', true));
        }

        // Client logins (incl. client finance): their own client only. Staff: all finance, their
        // circle (galvanizer) or their CM / SCM cases — App\Support\DataAccess.
        if ($user->isClientRole()) {
            $q->where('client_id', $user->client_id ?: 0);
        } else {
            \App\Support\DataAccess::scopeFinance($q, $user);
        }

        $perPage = min((int) $request->get('per_page', 50), 200);
        $result  = $q->paginate($perPage);

        // Strip internal fields for client roles
        $isInternal = \App\Support\DataAccess::seesAllFinance($user) || $user->isGalvanizer();

        $data = $result->map(function ($r) use ($isInternal) {
            $arr = $r->toArray();
            if (!$isInternal) {
                unset($arr['attorney_fees'], $arr['consultant_fees'], $arr['referral_fees'], $arr['net_revenue']);
            }
            return $arr;
        });

        return response()->json([
            'data'         => $data,
            'total'        => $result->total(),
            'per_page'     => $result->perPage(),
            'current_page' => $result->currentPage(),
            'last_page'    => $result->lastPage(),
        ]);
    }

    // ── CREATE ────────────────────────────────────────────────────────────────────

    public function store(Request $request)
    {
        $user = $request->user();
        abort_unless(\App\Support\DataAccess::canActOnFinance($user) || $user->isGalvanizer(), 403, 'Only Accounts, a Director, a System Admin or someone on the Financial access list can change invoices.');

        $v = $request->validate([
            'type'                             => 'required|in:invoice,quote',
            'project_id'                       => 'required|exists:projects,id',
            'docket_number'                    => 'required|string|max:70',
            'invoice_date'                     => 'required|date',
            'tax_invoice_date'                 => 'nullable|date',
            'tax_serial_number'                => 'nullable|string|max:60',
            'client_code_prefix'               => 'nullable|string|max:10',
            'invention_number'                 => 'nullable|string|max:10',
            'patent_office_code'               => 'nullable|string|max:10',
            'first_inventor_name'              => 'nullable|string|max:255',
            'invention_title'                  => 'nullable|string|max:500',
            'service_code'                     => 'nullable|string|max:20',
            'client_name'                      => 'nullable|string|max:255',
            'client_reference'                 => 'nullable|string|max:50',
            'state_of_supply'                  => 'nullable|string|max:100',
            'entity_status'                    => 'nullable|string|max:150',
            'patent_office_application_number' => 'nullable|string|max:150',
            'additional_information'           => 'nullable|string',
            'patent_office_acknowledgement'    => 'nullable|string',
            'remarks'                          => 'nullable|string',
            'uin_old'                          => 'nullable|string|max:80',
            'uin_old_2'                        => 'nullable|string|max:80',
            'patent_office_fees'               => 'required|numeric|min:0',
            'service_fees'                     => 'required|numeric|min:0',
            'discount_percentage'              => 'nullable|numeric|min:0|max:100',
            'other_expenses'                   => 'required|numeric|min:0',
            'attorney_fees'                    => 'nullable|numeric|min:0',
            'consultant_fees'                  => 'nullable|numeric|min:0',
            'referral_fees'                    => 'nullable|numeric|min:0',
            'currency'                         => 'nullable|string|max:5',
            'exchange_rate'                    => 'nullable|numeric|min:1|max:1000',
            'rate_override_reason'             => 'nullable|string|max:200',
            'discount_amount'                  => 'nullable|numeric|min:0',
            'entered_by_id'                    => 'nullable|exists:users,id',
            'client_manager_id'                => 'nullable|exists:users,id',
            'circle'                           => 'nullable|in:A,B,O',
            'payment_terms'                    => 'nullable|string|max:120',
            'payment_days'                     => 'nullable|integer|min:0|max:365',
            'service_code_2'                   => 'nullable|string|max:20',
            'service_code_3'                   => 'nullable|string|max:20',
        ]);

        // Derive client_id from project
        $project  = Project::findOrFail($v['project_id']);
        if ($user->isGalvanizer() && ! $user->canAccessCircle($project->circle)) {
            abort(403);
        }
        $clientId = $project->client_id;
        // Quote-first billing: a tax invoice before the client has paid needs a reason (logged).
        if (($v['type'] ?? 'invoice') === 'invoice') {
            \App\Services\QuoteFirst::check($clientId, null, $request->input('override_reason'), $user, 'new invoice');
        }

        $export = (bool) Client::find($clientId)?->isForeign();
        $exportFields = $export ? $this->exportFields($v) : [];

        $record = DB::transaction(function () use ($v, $user, $clientId, $export, $exportFields) {
            $data = $this->computeTotals($v, $export, (float) ($exportFields['forex_charge_pct'] ?? 0), isset($v['discount_amount']) ? (float) $v['discount_amount'] : null);
            $data['entered_by_id'] = $v['entered_by_id'] ?? $user->id;
            if (! empty($v['payment_terms']) || isset($v['payment_days'])) {
                $data['due_date'] = PatentInvoiceIn::dueDateFor($v['invoice_date'], $v['payment_terms'] ?? null, $v['payment_days'] ?? null);
            }
            $data['invoice_uin']    = $this->computeUin($v['docket_number'], $v['type']);
            $data['client_id']      = $clientId;
            $data['created_by_id']  = $user->id;
            $data['status']         = 'Draft';
            $data['currency']       = $v['currency'] ?? 'INR';
            unset($data['rate_override_reason'], $data['exchange_rate']);
            $data['supply_type'] = 'domestic';
            if ($export) {
                $data = array_merge($data, $exportFields);
                $data['total_bcy'] = round((float) $data['invoice_amount'] * (float) $exportFields['exchange_rate'], 2);
            }

            $rec = PatentInvoiceIn::create($data);

            AuditLog::create([
                'user_id'      => $user->id,
                'action'       => 'create_patent_' . $v['type'],
                'subject_type' => 'PatentInvoiceIn',
                'subject_id'   => $rec->id,
                'metadata'     => ['uin' => $rec->invoice_uin, 'amount' => $rec->invoice_amount],
                'ip_address'   => request()->ip(),
                'user_agent'   => request()->userAgent(),
            ]);

            return $rec;
        });

        $record->load(['project:id,project_code,docket_number', 'client:id,company_name,legal_name,client_code']);
        if ($export) {
            $record->setAttribute('rate_stale', app(\App\Services\Fx\FxRateService::class)->isStale(\Carbon\Carbon::parse($record->rate_date), now()));
        }

        return response()->json($record, 201);
    }

    // ── UPDATE ────────────────────────────────────────────────────────────────────

    public function update(Request $request, $id)
    {
        $user   = $request->user();
        $record = PatentInvoiceIn::findOrFail($id);

        abort_unless(\App\Support\DataAccess::canActOnFinance($user) || $user->isGalvanizer(), 403, 'Only Accounts, a Director, a System Admin or someone on the Financial access list can change invoices.');
        if ($user->isGalvanizer() && ! $this->galvanizerCanAccessRecord($user, $record)) abort(403);

        $v = $request->validate([
            'type'                             => 'sometimes|in:invoice,quote',
            'status'                           => 'sometimes|string|max:30',
            'docket_number'                    => 'sometimes|string|max:70',
            'invoice_date'                     => 'sometimes|date',
            'tax_invoice_date'                 => 'nullable|date',
            'tax_serial_number'                => 'nullable|string|max:60',
            'client_code_prefix'               => 'nullable|string|max:10',
            'invention_number'                 => 'nullable|string|max:10',
            'patent_office_code'               => 'nullable|string|max:10',
            'first_inventor_name'              => 'nullable|string|max:255',
            'invention_title'                  => 'nullable|string|max:500',
            'service_code'                     => 'nullable|string|max:20',
            'client_name'                      => 'nullable|string|max:255',
            'client_reference'                 => 'nullable|string|max:50',
            'state_of_supply'                  => 'nullable|string|max:100',
            'entity_status'                    => 'nullable|string|max:150',
            'patent_office_application_number' => 'nullable|string|max:150',
            'additional_information'           => 'nullable|string',
            'patent_office_acknowledgement'    => 'nullable|string',
            'remarks'                          => 'nullable|string',
            'uin_old'                          => 'nullable|string|max:80',
            'uin_old_2'                        => 'nullable|string|max:80',
            'patent_office_fees'               => 'sometimes|numeric|min:0',
            'service_fees'                     => 'sometimes|numeric|min:0',
            'discount_percentage'              => 'nullable|numeric|min:0|max:100',
            'other_expenses'                   => 'sometimes|numeric|min:0',
            'attorney_fees'                    => 'nullable|numeric|min:0',
            'consultant_fees'                  => 'nullable|numeric|min:0',
            'referral_fees'                    => 'nullable|numeric|min:0',
            'exchange_rate'                    => 'nullable|numeric|min:1|max:1000',
            'rate_override_reason'             => 'nullable|string|max:200',
            'discount_amount'                  => 'nullable|numeric|min:0',
            'entered_by_id'                    => 'nullable|exists:users,id',
            'client_manager_id'                => 'nullable|exists:users,id',
            'circle'                           => 'nullable|in:A,B,O',
            'payment_terms'                    => 'nullable|string|max:120',
            'payment_days'                     => 'nullable|integer|min:0|max:365',
            'service_code_2'                   => 'nullable|string|max:20',
            'service_code_3'                   => 'nullable|string|max:20',
        ]);
        // Month close: neither the current nor the new invoice date may be in a locked month.
        \App\Support\FinancePeriod::assertOpen($record->invoice_date, $v['invoice_date'] ?? null);

        // Imported from Zoho: Zoho owns the amounts, dates and status (re-imported on every
        // sync); the portal keeps its own fields (internal fees, remarks, references).
        if ($record->isFromZoho()) {
            $v = array_diff_key($v, array_flip(PatentInvoiceIn::ZOHO_OWNED));
            if ($v === []) {
                return response()->json(['message' => 'Amounts, dates and status of a Zoho record are changed in Zoho Books; they update here automatically.'], 422);
            }
        }

        DB::transaction(function () use ($v, $record, $user) {
            if ($record->isFromZoho()) {
                // Internal fees change net revenue only; the Zoho amounts stay as imported.
                $internal = array_merge($record->only(['attorney_fees', 'consultant_fees', 'referral_fees']), array_intersect_key($v, array_flip(['attorney_fees', 'consultant_fees', 'referral_fees'])));
                $v['net_revenue'] = round((float) ($record->total_bcy ?? $record->invoice_amount) - array_sum(array_map('floatval', $internal)), 2);
                $record->update($v);
            } else {
                // Merge with current values for recomputation
                $merged = array_merge($record->toArray(), $v);
                $isExport = $record->supply_type === 'export_lut';
                // A dollar discount typed in is kept exactly; otherwise the saved amount stays as long as neither the fee nor the percentage moved.
                $exact = isset($v['discount_amount']) ? (float) $v['discount_amount']
                    : (! array_key_exists('discount_percentage', $v) && ! array_key_exists('service_fees', $v) ? (float) $record->discount_amount : null);
                $data   = $this->computeTotals($merged, $isExport, (float) ($record->forex_charge_pct ?? 0), $exact);
                if (array_key_exists('payment_terms', $v) || array_key_exists('payment_days', $v) || array_key_exists('invoice_date', $v)) {
                    $data['due_date'] = ($merged['payment_terms'] ?? null) || ($merged['payment_days'] ?? null) !== null
                        ? PatentInvoiceIn::dueDateFor($merged['invoice_date'], $merged['payment_terms'] ?? null, $merged['payment_days'] ?? null) : $record->due_date;
                }
                if ($isExport) {
                    $data = array_merge($data, $this->exportFields($v, $record));
                    $data['total_bcy'] = round((float) $data['invoice_amount'] * (float) $data['exchange_rate'], 2);
                }
                if (! $isExport) {
                    unset($data['rate_override_reason'], $data['exchange_rate']);
                }
                // A new total may not fall below what has already been received.
                abort_if((float) $data['invoice_amount'] + 0.009 < $record->paidAmount(), 422,
                    'The new total ('.number_format((float) $data['invoice_amount'], 2).') is below the '.number_format($record->paidAmount(), 2).' already received. Reverse a payment first.');
                $record->update($data);
                $record->refresh()->refreshBalance();
            }

            AuditLog::create([
                'user_id'      => $user->id,
                'action'       => 'update_patent_' . $record->type,
                'subject_type' => 'PatentInvoiceIn',
                'subject_id'   => $record->id,
                'metadata'     => ['uin' => $record->invoice_uin],
                'ip_address'   => request()->ip(),
                'user_agent'   => request()->userAgent(),
            ]);
        });

        return response()->json($record->fresh(['project:id,project_code,docket_number', 'client:id,company_name,legal_name,client_code']));
    }

    // ── DELETE (cancel) ──────────────────────────────────────────────────────────

    public function destroy(Request $request, $id)
    {
        $user   = $request->user();
        $record = PatentInvoiceIn::findOrFail($id);

        abort_unless(\App\Support\DataAccess::canActOnFinance($user) || $user->isGalvanizer(), 403);
        if ($user->isGalvanizer() && ! $this->galvanizerCanAccessRecord($user, $record)) abort(403);
        if ($record->isFromZoho()) abort(422, 'This record comes from Zoho Books: void or delete it in Zoho and it is cancelled here automatically.');
        \App\Support\FinancePeriod::assertOpen($record->invoice_date);
        abort_if($record->paidAmount() > 0.009, 422, 'A payment has been recorded on this document. Reverse the payment before cancelling it.');

        $record->update(['status' => 'Cancelled']);

        AuditLog::create([
            'user_id'      => $user->id,
            'action'       => 'cancel_patent_' . $record->type,
            'subject_type' => 'PatentInvoiceIn',
            'subject_id'   => $record->id,
            'metadata'     => ['uin' => $record->invoice_uin],
            'ip_address'   => $request->ip(),
            'user_agent'   => $request->userAgent(),
        ]);

        return response()->json(['message' => 'Record cancelled.']);
    }

    // ── BATCH STATUS UPDATE ───────────────────────────────────────────────────────

    public function batch(Request $request)
    {
        $user = $request->user();
        abort_unless(\App\Support\DataAccess::canActOnFinance($user) || $user->isGalvanizer(), 403, 'Only Accounts, a Director, a System Admin or someone on the Financial access list can change invoices.');

        $v = $request->validate([
            'ids'    => 'required|array|min:1',
            'ids.*'  => 'integer|exists:patent_invoices_in,id',
            'action' => 'required|string|in:mark_sent,mark_accepted,mark_rejected,cancel',
        ]);

        $statusMap = [
            'mark_sent'     => 'Sent',
            'mark_accepted' => 'Accepted',
            'mark_rejected' => 'Rejected',
            'cancel'        => 'Cancelled',
        ];
        $newStatus = $statusMap[$v['action']];
        $updated   = 0;
        $skipped   = [];

        DB::transaction(function () use ($v, $user, $newStatus, &$updated, &$skipped) {
            $recordsQuery = PatentInvoiceIn::whereIn('id', $v['ids']);
            if ($user->isGalvanizer()) {
                $recordsQuery->whereHas('project', fn ($project) => $user->applyProjectScope($project));
            }
            $records = $recordsQuery->lockForUpdate()->get();
            $skip = function (PatentInvoiceIn $r, string $why) use (&$skipped): void {
                $skipped[] = ['id' => $r->id, 'uin' => $r->invoice_uin, 'reason' => $why];
            };
            $found = $records->pluck('id')->all();
            foreach (array_diff($v['ids'], $found) as $missing) {
                $skipped[] = ['id' => $missing, 'uin' => null, 'reason' => 'Not found or not in your scope'];
            }
            foreach ($records as $record) {
                if ($record->status === 'Cancelled') { $skip($record, 'Already cancelled'); continue; }
                if ($record->isFromZoho()) { $skip($record, 'Zoho owns this record\'s status'); continue; }   // Zoho owns a Zoho record's status
                try {
                    \App\Support\FinancePeriod::assertOpen($record->invoice_date);
                } catch (\Symfony\Component\HttpKernel\Exception\HttpException $e) {
                    $skip($record, 'Month is closed'); continue;
                }
                if ($v['action'] === 'cancel' && $record->paidAmount() > 0.009) { $skip($record, 'A payment has been recorded; reverse it first'); continue; }
                $record->update(['status' => $newStatus]);
                $record->refresh()->refreshBalance();
                AuditLog::create([
                    'user_id'      => $user->id,
                    'action'       => 'batch_' . $v['action'],
                    'subject_type' => 'PatentInvoiceIn',
                    'subject_id'   => $record->id,
                    'metadata'     => ['uin' => $record->invoice_uin, 'new_status' => $newStatus],
                    'ip_address'   => request()->ip(),
                    'user_agent'   => request()->userAgent(),
                ]);
                $updated++;
            }
        });

        return response()->json(['updated' => $updated, 'skipped' => $skipped]);
    }

    // ── CONVERT QUOTE → INVOICE ───────────────────────────────────────────────────

    public function convert(Request $request, $id)
    {
        $user   = $request->user();
        $record = PatentInvoiceIn::findOrFail($id);

        abort_unless(\App\Support\DataAccess::canActOnFinance($user) || $user->isGalvanizer(), 403, 'Only Accounts, a Director, a System Admin or someone on the Financial access list can change invoices.');
        if ($user->isGalvanizer() && ! $this->galvanizerCanAccessRecord($user, $record)) abort(403);
        if ($record->type !== 'quote') abort(422, 'Only quotations can be converted to invoices.');
        if ($record->isFromZoho()) abort(422, 'Convert this quote to an invoice in Zoho Books; the invoice is imported here automatically.');
        if ($record->status === 'Cancelled') abort(422, 'Cannot convert a cancelled quotation.');
        abort_if($record->converted_invoice_id, 422, 'This quote is already an invoice.');
        // Quote-first billing: convert once the client has paid (or give a reason).
        \App\Services\QuoteFirst::check($record->client_id, $record, $request->input('override_reason'), $user, 'convert quote');

        $invoice = DB::transaction(function () use ($record, $user) {
            $record = PatentInvoiceIn::whereKey($record->id)->lockForUpdate()->firstOrFail();
            abort_if(\App\Models\ZohoQuoteExport::where('source_type', 'in')->where('source_id', $record->id)->where('state', '!=', 'rejected')->exists(), 422,
                'This quote is handled in Zoho Books. The accountant must create the invoice there.');
            $record->update(['status' => 'Accepted']);

            $data = $record->toArray();
            foreach (['id', 'created_at', 'updated_at', 'invoice_uin', 'status',
                      'tax_invoice_date', 'tax_serial_number'] as $k) {
                unset($data[$k]);
            }
            $data['type']           = 'invoice';
            $data['status']         = 'Draft';
            $data['invoice_date']   = now()->toDateString();
            $data['created_by_id']  = $user->id;
            if ($record->payment_terms || $record->payment_days !== null) {
                $data['due_date'] = PatentInvoiceIn::dueDateFor($data['invoice_date'], $record->payment_terms, $record->payment_days);
            }
            $data['invoice_uin']    = $this->computeUin($record->docket_number, 'invoice');
            // A USD quote's rate was frozen when it was raised; the invoice is a new issue, so it takes the rate in force today
            // (IST). The money-received check below still compares USD amounts, so a payment on the quote carries over unchanged.
            if ($record->supply_type === 'export_lut' && ! $record->rate_overridden) {
                $fx = \App\Support\UsdBilling::exportFields([], $record, true);
                $data = array_merge($data, \Illuminate\Support\Arr::only($fx, ['exchange_rate', 'rate_date', 'rate_source', 'rate_overridden', 'rate_override_reason']));
                $data['total_bcy'] = round((float) $record->invoice_amount * (float) $fx['exchange_rate'], 2);
            }

            $inv = PatentInvoiceIn::create($data);
            // Money received on the quote now settles the invoice.
            $moved = \App\Models\RegisterPayment::where('patent_invoice_in_id', $record->id)->get();
            if ($moved->isNotEmpty()) {
                \App\Models\RegisterPayment::whereIn('id', $moved->pluck('id'))->update(['patent_invoice_in_id' => $inv->id]);
                $left = round(max(0, (float) $inv->invoice_amount - (float) $moved->sum('amount')), 2);
                $inv->update(['balance_due' => $left, 'payment_status' => $left <= 0.009 ? 'Confirmed' : 'Partially Paid']);
            }
            $record->update(['converted_invoice_id' => $inv->id]);

            AuditLog::create([
                'user_id'      => $user->id,
                'action'       => 'convert_quote_to_invoice',
                'subject_type' => 'PatentInvoiceIn',
                'subject_id'   => $inv->id,
                'metadata'     => ['from_quote_id' => $record->id, 'uin' => $inv->invoice_uin],
                'ip_address'   => request()->ip(),
                'user_agent'   => request()->userAgent(),
            ]);

            return $inv;
        });

        return response()->json(
            $invoice->load(['project:id,project_code,docket_number', 'client:id,company_name,legal_name,client_code']),
            201
        );
    }

    private function galvanizerCanAccessRecord($user, PatentInvoiceIn $record): bool
    {
        $project = $record->project ?: Project::find($record->project_id);

        return $project && $user->canAccessCircle($project->circle);
    }
}
