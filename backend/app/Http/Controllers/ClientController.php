<?php

namespace App\Http\Controllers;

use App\Models\Client;
use App\Models\ClientContact;
use App\Models\ClientLedger;
use App\Models\AuditLog;
use App\Http\PaginationHelper;
use App\Http\Requests\StoreClientRequest;
use App\Http\Requests\UpdateClientRequest;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Redis;
use Inertia\Inertia;

class ClientController extends Controller
{
    // ── Inertia routes ────────────────────────────────────────────────────────
    public function inertiaIndex(Request $request)
    {
        return Inertia::render('Clients');
    }

    public function inertiaShow(Request $request, $id)
    {
        return Inertia::render('ClientShow', ['clientId' => (int) $id]);
    }

    // ── Helpers ───────────────────────────────────────────────────────────────

    /**
     * Generate next sequential client code: C00–C99, D00–D99, … Z99.
     * Must be called inside a DB::transaction() — uses lockForUpdate() to prevent
     * duplicate codes under concurrent requests.
     */
    private function generateClientCode(string $nationality): string
    {
        // Load all existing codes from DB once per import; filter in PHP.
        // No table-wide lock needed — we only need to find the max code; the
        // unique constraint on client_code catches true duplicates at insert.
        $clients = Client::whereNotNull('client_code')
            ->get(['client_code']);

        $last = $clients
            ->filter(fn($c) => preg_match('/^[C-Z][0-9]{2}[MY]?$/', $c->client_code))
            ->sort(function ($a, $b) {
                if (strlen($a->client_code) !== strlen($b->client_code)) {
                    return strlen($b->client_code) - strlen($a->client_code);
                }
                return strcmp($b->client_code, $a->client_code);
            })
            ->first()?->client_code;

        if (!$last) {
            $base = 'C00';
        } else {
            $letter = $last[0];
            $num = (int) substr($last, 1, 2);

            if ($num < 99) {
                $base = $letter . str_pad($num + 1, 2, '0', STR_PAD_LEFT);
            } else {
                $next = chr(ord($letter) + 1);
                $base = ($next > 'Z') ? 'C00' : $next . '00';
            }
        }

        $suffix = strtolower(trim($nationality)) === 'india' ? 'M' : 'Y';
        $candidate = $base . $suffix;

        while (Client::withTrashed()->where('client_code', $candidate)->exists()) {
            $letter = $base[0];
            $num = (int) substr($base, 1, 2);

            if ($num < 99) {
                $base = $letter . str_pad($num + 1, 2, '0', STR_PAD_LEFT);
            } else {
                $next = chr(ord($letter) + 1);
                $base = ($next > 'Z') ? 'C00' : $next . '00';
            }

            $candidate = $base . $suffix;
        }

        return $candidate;
    }

    /**
     * Derive Indian GST classification from client data.
     * B2B          → Indian + registered (has GSTIN)
     * B2C          → Indian + unregistered + individual
     * Unregistered → Indian + unregistered + organization
     * Export       → non-Indian nationality, or a Foreign Company
     */
    private function computeGstType(string $nationality, bool $hasGstin, string $clientType, ?string $entitySubtype = null): string
    {
        if (strtolower(trim($nationality)) !== 'india' || $entitySubtype === self::FOREIGN_COMPANY)
            return 'Export';
        if ($hasGstin)
            return 'B2B';
        if ($clientType === 'individual')
            return 'B2C';
        return 'Unregistered';
    }

    private const FOREIGN_COMPANY = 'Foreign Company';

    /**
     * Country and the foreign-client rules for the New/Edit Client form. The form's Country
     * is saved to both `country` and `nationality` (nationality drives GST, the M/Y code
     * suffix and invoicing). A Foreign Company, or any client outside India, is Export:
     * Indian registrations (CIN, PAN, GSTIN) don't apply and are cleared.
     */
    private function applyCountryRules(array $v, ?Client $client = null): array
    {
        $country = trim((string) ($v['country'] ?? $v['nationality'] ?? $client?->country ?? $client?->nationality ?? 'India')) ?: 'India';
        if (in_array(strtolower($country), ['in', 'indian'], true)) {
            $country = 'India';
        }
        $v['country'] = $country;
        $v['nationality'] = $country;

        $subtype = array_key_exists('entity_subtype', $v) ? $v['entity_subtype'] : $client?->entity_subtype;
        $clientType = $v['client_type'] ?? $client?->client_type ?? 'organization';
        $foreignCompany = $clientType === 'organization' && $subtype === self::FOREIGN_COMPANY;
        if ($foreignCompany && strtolower($country) === 'india') {
            throw \Illuminate\Validation\ValidationException::withMessages([
                'country' => "A foreign company's country cannot be India. Choose its country.",
            ]);
        }
        if ($foreignCompany || strtolower($country) !== 'india') {
            $v['has_gstin'] = false;
            $v['gstin'] = null;
            $v['pan_number'] = null;
            $v['cin_number'] = null;
        }

        return $this->composeAddress($v, $client);
    }

    /**
     * When the address parts are saved, the one-line `address` (GSTIN/CIN address check,
     * older screens) is rebuilt from them, so the two never drift apart.
     */
    private function composeAddress(array $v, ?Client $client = null): array
    {
        if (! collect(['address_house', 'address_street', 'city', 'pincode'])->contains(fn ($k) => array_key_exists($k, $v))) {
            return $v;
        }
        if (array_key_exists('pincode', $v)) {
            $v['pincode'] = ($pin = preg_replace('/\s+/', '', (string) $v['pincode'])) !== '' ? strtoupper($pin) : null;
        }
        $parts = [];
        foreach (\App\Support\PostalAddress::PARTS as $k) {
            $parts[$k] = array_key_exists($k, $v) ? $v[$k] : $client?->{$k};
        }
        $line = \App\Support\PostalAddress::compose($parts);
        if ($line !== '') {
            $v['address'] = $line;
        }

        return $v;
    }

    /** The portal logins on the New Client form, Accounts Person first; emails must not repeat. */
    private function portalLoginsFromForm(array $v): array
    {
        $logins = [];
        if (! empty($v['accounts_portal']['email'])) {
            $logins[] = [
                'name'        => trim((string) ($v['accounts_person'] ?? '')) ?: 'Accounts',
                'email'       => $v['accounts_portal']['email'],
                'phone'       => $v['accounts_portal']['phone'] ?? null,
                'password'    => $v['accounts_portal']['password'],
                'designation' => 'Accounts Person',
            ];
        }
        foreach ($v['portal_users'] ?? [] as $index => $row) {
            if (($row['designation'] ?? null) === 'Inventor') {
                // Checked before the client is created, so a missing address saves nothing.
                \App\Services\ClientPortalUsers::inventorParticulars($row, "portal_users.{$index}.inventor");
            }
            $logins[] = $row;
        }
        $emails = array_map(fn (array $login) => strtolower(trim($login['email'])), $logins);
        if (count($emails) !== count(array_unique($emails))) {
            throw \Illuminate\Validation\ValidationException::withMessages(['portal_users' => 'Each portal user needs a different email.']);
        }

        return $logins;
    }

    // ── API CRUD ──────────────────────────────────────────────────────────────

    public function stats(Request $request)
    {
        $this->authorize('viewAny', Client::class);
        $user = $request->user();
        $base = Client::query();

        if ($user->isClientRole()) {
            $base->visibleToUser($user);
        } elseif ($user->isGalvanizer()) {
            $user->applyClientScope($base);
        } else {
            \App\Support\DataAccess::scopeManagedClients($base, $user);
        }

        $cacheKey = "client_stats_{$user->id}_{$user->role}_" . implode('-', $user->galvanizerCircleCodes())
            . '_' . (\App\Support\DataAccess::seesAllClients($user) ? 'all' : 'own') . "_v" . Cache::get('dashboard_v', 0);
        $stats = Cache::remember($cacheKey, 300, function () use ($base) {
            $row = (clone $base)->selectRaw("
                COUNT(*) as total,
                SUM(CASE WHEN status = 'Active' THEN 1 ELSE 0 END) as active,
                SUM(CASE WHEN status = 'Inactive' THEN 1 ELSE 0 END) as inactive,
                SUM(CASE WHEN status = 'Prospect' THEN 1 ELSE 0 END) as prospect,
                SUM(CASE WHEN gst_type = 'B2B' THEN 1 ELSE 0 END) as b2b,
                SUM(CASE WHEN gst_type = 'B2C' THEN 1 ELSE 0 END) as b2c,
                SUM(CASE WHEN gst_type = 'Export' THEN 1 ELSE 0 END) as export,
                SUM(CASE WHEN gst_type = 'Unregistered' THEN 1 ELSE 0 END) as unregistered
            ")->first();
            return [
                'total' => (int) ($row?->total ?? 0),
                'active' => (int) ($row?->active ?? 0),
                'inactive' => (int) ($row?->inactive ?? 0),
                'prospect' => (int) ($row?->prospect ?? 0),
                'b2b' => (int) ($row?->b2b ?? 0),
                'b2c' => (int) ($row?->b2c ?? 0),
                'export' => (int) ($row?->export ?? 0),
                'unregistered' => (int) ($row?->unregistered ?? 0),
            ];
        });

        return response()->json($stats);
    }

    public function index(Request $request)
    {
        $this->authorize('viewAny', Client::class);
        $user = $request->user();
        $query = Client::with('accountManager');

        if ($user->isClientRole()) {
            $query->visibleToUser($user);
        } elseif ($user->isGalvanizer()) {
            $user->applyClientScope($query);
        } elseif ($request->boolean('mine') && ! \App\Support\DataAccess::seesAllPortal($user)) {
            // The Client Portal picker follows the Client Portal switch.
            \App\Support\DataAccess::scopeOwnClients($query, $user);
        } else {
            // Patent Analysts / Attorneys: own clients unless Open access > Clients is on.
            \App\Support\DataAccess::scopeManagedClients($query, $user);
        }

        if ($request->filled('search')) {
            $s = str_replace(['\\', '%', '_'], ['\\\\', '\\%', '\\_'], $request->search);
            $query->where(function ($q) use ($s) {
                $q->where('company_name', 'ilike', "%{$s}%")
                    ->orWhere('client_code', 'ilike', "%{$s}%")
                    ->orWhere('legal_name', 'ilike', "%{$s}%")
                    ->orWhere('pan_number', 'ilike', "%{$s}%");
            });
        }

        if ($request->filled('status') && $request->status !== 'All') {
            $query->where('status', $request->status);
        }

        if ($request->filled('account_manager_id')) {
            $query->where('account_manager_id', (int) $request->account_manager_id);
        }

        if ($request->filled('gst_type')) {
            $query->where('gst_type', $request->gst_type);
        }

        $sortBy = in_array($request->sort_by, ['company_name', 'legal_name', 'client_code', 'status', 'gst_type', 'date_onboarded'])
            ? $request->sort_by : 'company_name';
        $sortDir = $request->sort_dir === 'desc' ? 'desc' : 'asc';
        $query->orderBy($sortBy, $sortDir);

        return response()->json(PaginationHelper::paginate($query, $request));
    }

    public function show(Request $request, $id)
    {
        $user = $request->user();
        $client = Client::with(['contacts', 'accountManager', 'projects' => fn ($q) => $q->excludingRenewals()])->findOrFail($id);

        if ($user->isClientRole() && ! $client->isVisibleToUser($user)) {
            return response()->json(['message' => 'Unauthorized Access'], 403);
        }
        $this->authorize('view', $client);

        return response()->json($client);
    }

    public function store(StoreClientRequest $request)
    {
        $user = $request->user();
        $v = $this->applyCountryRules($request->validated());

        // Portal logins made with the client: the Accounts Person (Finance) and any others.
        $portalLogins = $this->portalLoginsFromForm($v);
        unset($v['accounts_portal'], $v['portal_users']);
        if ($portalLogins !== [] && ! in_array($user->role, \App\Services\ClientPortalUsers::MANAGE_ROLES, true)) {
            return response()->json(['message' => 'Only a partner, manager, HR or admin can create portal logins. Save the client without them.'], 403);
        }

        $nationality = $v['nationality'];
        $hasGstin = (bool) ($v['has_gstin'] ?? false);
        $clientType = $v['client_type'];

        $client = \DB::transaction(function () use ($v, $nationality, $hasGstin, $clientType, $user, $request, $portalLogins) {
            if ($user->isGalvanizer()) {
                $v['circle'] = $v['circle'] ?? $user->defaultGalvanizerCircleCode();
                if (! $user->canAccessCircle($v['circle'] ?? null)) {
                    throw \Illuminate\Validation\ValidationException::withMessages([
                        'circle' => 'Select one of your assigned circles.',
                    ]);
                }
            }

            $recordMode = $v['record_mode'] ?? 'new';
            $v['client_code'] = $recordMode === 'existing'
                ? strtoupper(trim((string) $v['client_code']))
                : $this->generateClientCode($nationality);
            $v['nationality'] = $nationality;
            $v['has_gstin'] = $hasGstin;
            $v['gst_type'] = $this->computeGstType($nationality, $hasGstin, $clientType, $v['entity_subtype'] ?? null);
            $v['company_name'] = $v['legal_name'];
            $v['account_manager_id'] = $v['account_manager_id'] ?? $user->id;
            $v['date_onboarded'] = now()->toDateString();
            $v['status'] = $v['status'] ?? 'Active';
            unset($v['record_mode']);

            $client = Client::create($v);

            // Seed a zero-balance opening entry so concurrent invoice/payment
            // creation always has a row to lockForUpdate() against.
            ClientLedger::create([
                'client_id' => $client->id,
                'transaction_date' => now()->toDateString(),
                'document_type' => 'Opening Balance',
                'document_reference' => $client->client_code,
                'debit' => 0,
                'credit' => 0,
                'balance' => 0,
                'notes' => 'Auto-seeded on client creation',
            ]);

            AuditLog::create([
                'user_id' => $user->id,
                'action' => 'create',
                'subject_type' => 'Client',
                'subject_id' => $client->id,
                'metadata' => ['legal_name' => $client->legal_name, 'client_code' => $client->client_code],
                'ip_address' => $request->ip(),
                'user_agent' => $request->userAgent(),
            ]);

            $portalUsers = app(\App\Services\ClientPortalUsers::class);
            foreach ($portalLogins as $login) {
                $portalUsers->add($client, $login, $user, $request->ip(), $request->userAgent());
            }

            return $client;
        });

        Cache::increment('dashboard_v');
        return response()->json($client->load('accountManager'), 201);
    }

    public function update(UpdateClientRequest $request, $id)
    {
        $user = $request->user();
        $client = Client::findOrFail($id);
        $v = $request->validated();
        $this->authorize('update', $client);

        if ($user->isGalvanizer() && array_key_exists('circle', $v) && ! $user->canAccessCircle($v['circle'])) {
            return response()->json(['message' => 'You cannot move a client outside your assigned circle.'], 403);
        }

        $claimed = array_key_exists('account_manager_id', $v)
            && (int) $v['account_manager_id'] === (int) $user->id
            && (int) $client->account_manager_id !== (int) $user->id;

        $v = $this->applyCountryRules($v, $client);
        $nationality = $v['nationality'];
        $hasGstin = array_key_exists('has_gstin', $v) ? (bool) $v['has_gstin'] : (bool) $client->has_gstin;
        $clientType = $v['client_type'] ?? $client->client_type ?? 'organization';
        $subtype = array_key_exists('entity_subtype', $v) ? $v['entity_subtype'] : $client->entity_subtype;

        $v['gst_type'] = $this->computeGstType($nationality, $hasGstin, $clientType, $subtype);

        if (isset($v['legal_name'])) {
            $v['company_name'] = $v['legal_name'];
        }

        $client->update($v);

        // Sync circle to all projects belonging to this client
        if (array_key_exists('circle', $v)) {
            \App\Models\Project::where('client_id', $client->id)
                ->update(['circle' => $client->circle]);
        }

        AuditLog::create([
            'user_id' => $user->id,
            'action' => 'update',
            'subject_type' => 'Client',
            'subject_id' => $client->id,
            'metadata' => $claimed ? [...array_keys($v), 'claimed' => true] : array_keys($v),
            'ip_address' => $request->ip(),
            'user_agent' => $request->userAgent(),
        ]);

        return response()->json($client->fresh()->load('accountManager'));
    }

    public function destroy(Request $request, $id)
    {
        $user = $request->user();
        $client = Client::findOrFail($id);
        $this->authorize('delete', $client);

        // Prevent deletion if financial records exist (data integrity)
        $invoiceCount = \App\Models\Invoice::where('client_id', $id)->count();
        if ($invoiceCount > 0) {
            return response()->json([
                'message' => "Cannot delete client with {$invoiceCount} invoice(s). Use status 'Inactive' instead.",
            ], 422);
        }

        $name = $client->legal_name ?? $client->company_name;
        $client->contacts()->delete();
        $client->delete();

        AuditLog::create([
            'user_id' => $user->id,
            'action' => 'delete',
            'subject_type' => 'Client',
            'subject_id' => $id,
            'metadata' => ['name' => $name],
            'ip_address' => $request->ip(),
            'user_agent' => $request->userAgent(),
        ]);

        Cache::increment('dashboard_v');
        return response()->json(['message' => 'Client deleted']);
    }

    // ── Import ────────────────────────────────────────────────────────────────

    public function import(Request $request)
    {
        $user = $request->user();
        if (!in_array($user->role, ['super_admin', 'partner', 'manager', 'galvanizer'])) {
            return response()->json(['message' => 'Forbidden'], 403);
        }

        $request->validate([
            'file'             => 'required_without:google_sheet_url|nullable|file|mimes:csv,xlsx,xls|max:5120',
            'google_sheet_url' => 'required_without:file|nullable|string',
            'skip_duplicates'  => 'nullable|string',
        ]);

        try {
            if ($request->hasFile('file')) {
                $rows = $this->parseUploadedFile($request->file('file'));
            } else {
                $rows = $this->parseGoogleSheet($request->input('google_sheet_url'));
            }
        } catch (\Exception $e) {
            return response()->json(['message' => $e->getMessage()], 422);
        }

        // ── Phase 1: detect duplicates before user has decided ────────────────
        if (! $request->has('skip_duplicates')) {
            $duplicates = $this->detectClientDuplicates($rows);
            if (! empty($duplicates)) {
                return response()->json([
                    'requires_confirmation' => true,
                    'duplicates'            => $duplicates,
                ]);
            }
        }

        $skipDuplicates = filter_var($request->input('skip_duplicates', 'false'), FILTER_VALIDATE_BOOLEAN);
        $dupIndexes     = $request->has('skip_duplicates') ? $this->detectClientDuplicateIndexes($rows) : [];

        $imported = 0;
        $skipped = 0;
        $errors = [];

        // Each row gets its own transaction so a single failure cannot abort
        // the entire batch (PostgreSQL SQLSTATE 25P02 cascade).
        foreach ($rows as $index => $row) {
            $legalName = trim((string) ($row['legal_name'] ?? $row['company_name'] ?? $row['full_name'] ?? ''));
            if (!$legalName) {
                $skipped++;
                continue;
            }

            if (isset($dupIndexes[$index])) {
                if ($skipDuplicates) { $skipped++; continue; }
            }

            // For Google Sheet imports, silently skip codes that already exist
            // rather than erroring — the user chose "import anyway" for name
            // duplicates, not necessarily for code conflicts.
            if (!empty($row['_use_existing_code']) && !empty($row['client_code'])) {
                if (Client::where('client_code', (string) $row['client_code'])->exists()) {
                    $skipped++;
                    continue;
                }
            }

            try {
                \DB::transaction(function () use ($row, $user, $legalName, $request, &$imported) {
                    // Every field of the New client form is a column; each row is checked with the form's own rules.
                    $nationality = trim((string) ($row['nationality'] ?? 'India')) ?: 'India';
                    $payload = $this->clientImportPayload($row, $legalName, $nationality, $user);
                    $useExistingCode = !empty($row['_use_existing_code']);
                    $payload['client_code'] = $useExistingCode ? (string) $row['client_code'] : $this->generateClientCode($nationality);
                    $payload['gst_type'] = !empty($row['gst_type']) ? (string) $row['gst_type']
                        : $this->computeGstType($nationality, (bool) $payload['has_gstin'], $payload['client_type'], $payload['entity_subtype'] ?? null);

                    $client = Client::create($payload);
                    // Same opening ledger row as the New client form, so invoices and payments can lock against it.
                    ClientLedger::create([
                        'client_id' => $client->id, 'transaction_date' => now()->toDateString(), 'document_type' => 'Opening Balance',
                        'document_reference' => $client->client_code, 'debit' => 0, 'credit' => 0, 'balance' => 0, 'notes' => 'Auto-seeded on client creation',
                    ]);
                    AuditLog::create([
                        'user_id' => $user->id, 'action' => 'create', 'subject_type' => 'Client', 'subject_id' => $client->id,
                        'metadata' => ['legal_name' => $client->legal_name, 'client_code' => $client->client_code, 'source' => 'import'],
                        'ip_address' => $request->ip(), 'user_agent' => $request->userAgent(),
                    ]);
                    $imported++;
                });
            } catch (\Illuminate\Validation\ValidationException $ve) {
                $errors[] = 'Row ' . ($index + 2) . ': ' . (collect($ve->errors())->flatten()->first() ?? 'not valid') . ' (row skipped)';
                $skipped++;
            } catch (\Exception $e) {
                report($e);
                $errors[] = 'Row ' . ($index + 2) . ': could not be saved (row skipped). It is in the server log for the admin.';
                $skipped++;
            }
        }

        if ($imported > 0) {
            Cache::increment('dashboard_v');
        }

        return response()->json([
            'imported' => $imported,
            'skipped' => $skipped,
            'errors' => $errors,
        ]);
    }

    /**
     * One import row as the New client form's payload. Throws a ValidationException (shown against the row) for anything
     * the form would refuse: a bad GSTIN, e-mail, tier, jurisdiction, referrer or account manager.
     *
     * @param  array<string, mixed>  $row
     * @return array<string, mixed>
     */
    private function clientImportPayload(array $row, string $legalName, string $nationality, \App\Models\User $importer): array
    {
        $text = fn (string $k) => trim((string) ($row[$k] ?? ''));
        $list = fn (string $k) => array_values(array_filter(array_map('trim', preg_split('/[;|]/', $text($k)) ?: []), fn ($v) => $v !== ''));
        $hasGstin = filter_var($row['has_gstin'] ?? false, FILTER_VALIDATE_BOOLEAN);
        $clientType = in_array($text('client_type'), ['individual', 'organization'], true) ? $text('client_type') : 'organization';
        $status = in_array($text('status'), ['Active', 'Inactive', 'Prospect', 'On Hold'], true) ? $text('status') : 'Active';

        // The account manager: a firm user by login email or name; blank means the person importing.
        $accountManagerId = $importer->id;
        if ($text('account_manager') !== '') {
            $needle = strtolower($text('account_manager'));
            $matches = \App\Models\User::where('status', 'Active')->whereIn('role', \App\Models\User::FIRM_STAFF_ROLES)
                ->where(fn ($q) => $q->whereRaw('lower(email) = ?', [$needle])->orWhereRaw('lower(name) = ?', [$needle]))->pluck('id');
            if ($matches->count() !== 1) {
                throw \Illuminate\Validation\ValidationException::withMessages(['account_manager' => $matches->isEmpty()
                    ? "no firm user named or with the email '{$text('account_manager')}' (account_manager)"
                    : "'{$text('account_manager')}' matches more than one firm user; use the login email (account_manager)"]);
            }
            $accountManagerId = $matches->first();
        }

        $payload = array_filter([
            'legal_name'     => $legalName,
            'company_name'   => $legalName,
            'client_type'    => $clientType,
            'nationality'    => $nationality,
            'country'        => $text('country') ?: null,
            'has_gstin'      => $hasGstin,
            'gstin'          => $hasGstin && $text('gstin') !== '' ? strtoupper($text('gstin')) : null,
            'pan_number'     => $text('pan_number') !== '' ? strtoupper($text('pan_number')) : null,
            'cin_number'     => $text('cin_number') !== '' ? strtoupper($text('cin_number')) : null,
            'entity_type'    => $text('entity_type') ?: null,
            'entity_subtype' => $text('entity_subtype') ?: null,
            'fee_entity_tier' => $text('fee_entity_tier') ?: null,
            'trade_name'     => $text('trade_name') ?: null,
            'website'        => $text('website') ?: null,
            'contact_name'   => $text('contact_name') ?: null,
            'contact_email'  => $text('contact_email') ?: null,
            'phone'          => $text('phone') ?: null,
            ...$this->importAddress($row, $nationality),
            'primary_jurisdiction' => $text('primary_jurisdiction') ?: null,
            'language_preference'  => $text('language_preference') ?: null,
            'industry'       => $text('industry') ?: null,
            'payment_terms'  => $text('payment_terms') ?: 'Net 30',
            'billing_frequency' => $text('billing_frequency') ?: null,
            'communication_preference' => $list('communication_preference') ?: null,
            'reminder_cadence_override' => array_map('intval', $list('reminder_cadence_override')) ?: null,
            'payment_clearance_pattern' => $text('payment_clearance_lead_days') !== '' ? ['lead_days' => (int) $text('payment_clearance_lead_days')] : null,
            'account_manager_id' => $accountManagerId,
            'bank_name'      => $text('bank_name') ?: null,
            'bank_account'   => $text('bank_account') ?: null,
            'bank_ifsc'      => $text('bank_ifsc') ?: null,
            'referred_by_code' => $text('referred_by_code') ?: null,
            'accounts_person' => $text('accounts_person') ?: null,
            'circle'         => $text('circle') !== '' ? strtoupper($text('circle')) : null,
            'remarks'        => $text('remarks') ?: null,
            'status'         => $status,
            'date_onboarded' => now()->toDateString(),
        ], fn ($v) => $v !== null);

        // The New client form's rules for these fields (portal logins and the unique code are handled separately).
        $rules = \App\Http\Requests\StoreClientRequest::create('/', 'POST', $payload)->rules();
        foreach (array_keys($rules) as $key) {
            if ($key === 'record_mode' || $key === 'client_code' || str_starts_with($key, 'accounts_portal') || str_starts_with($key, 'portal_users')) {
                unset($rules[$key]);
            }
        }
        \Illuminate\Support\Facades\Validator::make($payload, $rules)->validate();

        return $payload;
    }

    private function detectClientDuplicates(array $rows): array
    {
        $duplicates = [];
        $seenInFile = [];
        $seenCodesInFile = [];
        foreach ($rows as $i => $row) {
            $name = mb_strtolower(trim((string) ($row['legal_name'] ?? $row['company_name'] ?? $row['full_name'] ?? '')));
            if ($name === '') continue;
            $line = $i + 2;
            $displayName = trim((string) ($row['legal_name'] ?? $row['company_name'] ?? $row['full_name'] ?? ''));

            // Client-code check (Google Sheet imports use existing codes)
            if (!empty($row['_use_existing_code']) && !empty($row['client_code'])) {
                $code = (string) $row['client_code'];
                if (isset($seenCodesInFile[$code])) {
                    $duplicates[] = ['line' => $line, 'name' => $displayName, 'reason' => "code {$code} duplicated in file (row {$seenCodesInFile[$code]})"];
                    continue;
                }
                $seenCodesInFile[$code] = $line;
                if (\App\Models\Client::where('client_code', $code)->exists()) {
                    $duplicates[] = ['line' => $line, 'name' => $displayName, 'reason' => "code {$code} already in system"];
                    continue;
                }
            }

            if (isset($seenInFile[$name])) {
                $duplicates[] = ['line' => $line, 'name' => $displayName, 'reason' => "same as row {$seenInFile[$name]} in this file"];
                continue;
            }
            $seenInFile[$name] = $line;
            $exists = \App\Models\Client::whereRaw('LOWER(legal_name) = ?', [$name])
                ->orWhereRaw('LOWER(company_name) = ?', [$name])
                ->exists();
            if ($exists) {
                $duplicates[] = ['line' => $line, 'name' => $displayName, 'reason' => 'already exists in system'];
            }
        }
        return $duplicates;
    }

    private function detectClientDuplicateIndexes(array $rows): array
    {
        $indexes    = [];
        $seenInFile = [];
        $seenCodesInFile = [];
        foreach ($rows as $i => $row) {
            $name = mb_strtolower(trim((string) ($row['legal_name'] ?? $row['company_name'] ?? $row['full_name'] ?? '')));
            if ($name === '') continue;

            if (!empty($row['_use_existing_code']) && !empty($row['client_code'])) {
                $code = (string) $row['client_code'];
                if (isset($seenCodesInFile[$code])) { $indexes[$i] = true; continue; }
                $seenCodesInFile[$code] = $i;
                if (\App\Models\Client::where('client_code', $code)->exists()) { $indexes[$i] = true; continue; }
            }

            if (isset($seenInFile[$name])) { $indexes[$i] = true; continue; }
            $seenInFile[$name] = $i;
            $exists = \App\Models\Client::whereRaw('LOWER(legal_name) = ?', [$name])
                ->orWhereRaw('LOWER(company_name) = ?', [$name])
                ->exists();
            if ($exists) $indexes[$i] = true;
        }
        return $indexes;
    }

    private function parseUploadedFile(\Illuminate\Http\UploadedFile $file): array
    {
        $ext = strtolower($file->getClientOriginalExtension());
        if (in_array($ext, ['xlsx', 'xls'])) {
            return $this->parseXlsx($file->getRealPath());
        }
        return $this->parseCsvFile($file->getRealPath());
    }

    private function parseCsvFile(string $path): array
    {
        $rows = [];
        $headers = null;

        if (($handle = fopen($path, 'r')) !== false) {
            // Skip a UTF-8 byte-order mark BEFORE parsing: left in place it sits in front of a quoted first header (how Excel saves
            // a CSV), so fgetcsv keeps the quote characters and the first column (legal_name) is never recognised.
            if (fread($handle, 3) !== "\xEF\xBB\xBF") {
                rewind($handle);
            }
            while (($line = fgetcsv($handle, 0, ',', '"', '')) !== false) {
                if ($line === [null]) continue;   // an empty line
                if ($headers === null) {
                    // The template starts with a UTF-8 byte-order mark (so Excel reads it right): drop it from the first header.
                    $headers = array_map(
                        fn($h) => strtolower(str_replace([' ', '-'], '_', trim(ltrim((string) ($h ?? ''), "\xEF\xBB\xBF")))),
                        $line
                    );
                    continue;
                }
                // A row shorter than the header is padded, not dropped.
                $rows[] = array_combine($headers, array_slice(array_pad($line, count($headers), null), 0, count($headers)));
            }
            fclose($handle);
        }

        return $rows;
    }

    private function parseXlsx(string $path): array
    {
        $spreadsheet = \PhpOffice\PhpSpreadsheet\IOFactory::load($path);
        $sheet = $spreadsheet->getActiveSheet();
        $rawRows = $sheet->toArray(null, true, true, false);

        if (empty($rawRows))
            return [];

        $headers = array_map(
            fn($h) => strtolower(str_replace([' ', '-'], '_', trim((string) ($h ?? '')))),
            $rawRows[0]
        );
        $headers = array_filter($headers, fn($h) => $h !== '');

        $result = [];
        for ($i = 1; $i < count($rawRows); $i++) {
            $row = array_slice($rawRows[$i], 0, count($headers));
            while (count($row) < count($headers)) {
                $row[] = null;
            }
            $result[] = array_combine($headers, $row);
        }

        return $result;
    }

    private function parseGoogleSheet(string $url): array
    {
        if (!preg_match('/\/spreadsheets\/d\/([a-zA-Z0-9_-]+)/', $url, $m)) {
            throw new \Exception('Invalid Google Sheet URL. Expected: https://docs.google.com/spreadsheets/d/{ID}/...');
        }

        $sheetId = $m[1];
        $gid = '0';
        if (preg_match('/[?&]gid=(\d+)/', $url, $gm)) {
            $gid = $gm[1];
        }

        $csvUrl = "https://docs.google.com/spreadsheets/d/{$sheetId}/export?format=csv&gid={$gid}";
        $response = Http::timeout(30)->get($csvUrl);

        if (!$response->ok()) {
            throw new \Exception('Could not fetch Google Sheet. Make sure it is set to "Anyone with link can view".');
        }

        $tmpFile = tempnam(sys_get_temp_dir(), 'gsheet_');
        file_put_contents($tmpFile, $response->body());

        $rows = [];
        $handle = fopen($tmpFile, 'r');
        $rowNum = 0;
        $lcHeaders = null;

        while (($cols = fgetcsv($handle, 0, ',', '"', '\\')) !== false) {
            $rowNum++;

            // Row 1 might be an instruction row (first cell empty or not a column name)
            // Row 2 might be the real headers — detect by checking if first cell looks like a data header
            if ($lcHeaders === null) {
                $firstCell = strtolower(trim((string)($cols[0] ?? '')));
                if ($firstCell === 'clientcode' || $firstCell === 'client_code' || $firstCell === 'client code') {
                    $lcHeaders = array_map(fn($h) => strtolower(trim((string)$h)), $cols);
                }
                // else: skip this row (instruction row), keep reading for the real header
                continue;
            }

            $mapped = $this->normalizeGoogleSheetClientRow($cols, $lcHeaders);
            if ($mapped !== null) {
                $rows[] = $mapped;
            }
        }

        fclose($handle);
        @unlink($tmpFile);

        return $rows;
    }

    private function normalizeGoogleSheetClientRow(array $cols, array $lcHeaders): ?array
    {
        $get = function (string $needle) use ($cols, $lcHeaders): string {
            $idx = array_search($needle, $lcHeaders);
            return $idx !== false ? trim((string)($cols[$idx] ?? '')) : '';
        };

        $clientCode = $get('clientcode') ?: $get('client_code') ?: $get('client code');
        if ($clientCode === '') return null;

        $legalName = $get('legal name [no mr.etc]') ?: $get('legal name');
        if ($legalName === '') return null;

        // GSTIN: valid if 15 alphanumeric chars matching Indian GSTIN pattern
        $gstnRaw = $get('gstn') ?: $get('gstin');
        $hasGstin = preg_match('/^[0-9]{2}[A-Z]{5}[0-9]{4}[A-Z][0-9A-Z]Z[0-9A-Z]$/i', $gstnRaw) === 1;

        // Territory from 4th character of client code (M = Indian, Y = abroad)
        $fourthChar = strlen($clientCode) >= 4 ? strtoupper($clientCode[3]) : '';
        $isIndian = $fourthChar === 'M';

        if ($hasGstin) {
            $gstType = 'B2B';
        } elseif ($isIndian) {
            $gstType = 'B2C';
        } else {
            $gstType = 'Export';
        }

        // Nationality: ResidentOf column holds ISO country code (IN, GB, US, …)
        $residentOf = $get('residentof') ?: $get('resident of');
        $nationality = strtoupper($residentOf) === 'IN' ? 'India' : ($residentOf ?: ($isIndian ? 'India' : ''));

        // Contact name — field header is "contact name (if different from name), phone"
        // May contain "Name, Phone" so take the part before the first digit-looking segment
        $contactNameRaw = '';
        foreach ($lcHeaders as $idx => $h) {
            if (str_contains($h, 'contact name')) {
                $contactNameRaw = trim((string)($cols[$idx] ?? ''));
                break;
            }
        }
        // Strip trailing phone if appended (e.g. "Ravi Kumar, 9876543210")
        $contactName = preg_replace('/,\s*[\d\s\+\-\(\)]{7,}$/', '', $contactNameRaw) ?: null;

        // Email — header "email " (with trailing space); find first valid address
        $emailRaw = '';
        foreach ($lcHeaders as $idx => $h) {
            if (str_contains($h, 'email') || str_contains($h, 'e-mail') || str_contains($h, 'e mail')) {
                $emailRaw = trim((string)($cols[$idx] ?? ''));
                break;
            }
        }
        $email = null;
        foreach (array_map('trim', explode(',', $emailRaw)) as $e) {
            if (filter_var($e, FILTER_VALIDATE_EMAIL)) { $email = $e; break; }
        }

        // Address
        $address = $get('address');
        $address = $address !== '' ? str_replace(["\r\n", "\r", "\n"], ', ', $address) : null;

        return [
            'client_code'        => $clientCode,
            'legal_name'         => $legalName,
            'has_gstin'          => $hasGstin,
            'gstin'              => $hasGstin ? strtoupper($gstnRaw) : null,
            'gst_type'           => $gstType,
            'nationality'        => $nationality,
            'client_type'        => 'organization',
            'contact_name'       => $contactName,
            'contact_email'      => $email,
            'address'            => $address,
            'status'             => 'Active',
            '_use_existing_code' => true,
        ];
    }

    /** Address columns for an imported row: the parts when given, otherwise the old one-line address split. */
    private function importAddress(array $row, ?string $country): array
    {
        $get = fn (string $k) => trim((string) ($row[$k] ?? ''));
        $parts = ['address_house' => $get('address_house'), 'address_street' => $get('address_street'), 'city' => $get('city'),
            'state' => $get('state'), 'country' => $country, 'pincode' => preg_replace('/\s+/', '', $get('pincode'))];
        if ($parts['address_house'] === '' && $parts['address_street'] === '' && $parts['city'] === '' && $get('address') !== '') {
            $split = \App\Support\PostalAddress::split($get('address'), $parts['state'] ?: null, $country);
            unset($split['confidence']);
            $parts = array_merge($parts, array_filter($split, fn ($val) => $val !== ''));
        }
        $composed = \App\Support\PostalAddress::compose($parts);
        $parts = array_map(fn ($val) => $val === '' ? null : $val, $parts);
        unset($parts['country']);

        return [...$parts, 'address' => $get('address') !== '' ? $get('address') : ($composed !== '' ? $composed : null)];
    }

    // ── Contacts ──────────────────────────────────────────────────────────────

    public function detail(Request $request, $id)
    {
        $user = $request->user();
        $client = Client::with('contacts')->findOrFail($id);

        // RBAC: portal users only see their own client; a finance login has no case view and
        // inventors see only their own cases, so neither opens the client detail.
        if ($user->role === 'client_finance' || $user->isInventor()) {
            return response()->json(['message' => 'Forbidden'], 403);
        }
        if ($user->isClientRole() && ! $client->isVisibleToUser($user)) {
            return response()->json(['message' => 'Forbidden'], 403);
        }
        $this->authorize('view', $client);

        $projectsQuery = \App\Models\Project::with(['stages' => fn($q) => $q->orderBy('sequence_order')])
            ->where('client_id', $client->id)
            ->when($user->seesOnlyOwnCases(), fn ($q) => $q->assignedTo($user->id))
            ->orderBy('created_at', 'desc');

        $projects = $projectsQuery->get()->map(function ($p) {
            $active = $p->stages->firstWhere('status', 'In Progress');
            return [
                'id'           => $p->id,
                'docket_number'=> $p->docket_number,
                'project_name' => $p->project_name,
                'service_code' => $p->service_code,
                'status'       => $p->status,
                'filing_date'  => $p->filing_date,
                'hard_deadline'=> $p->hard_deadline,
                'current_stage'=> $active?->stage_name ?? $p->stages->last()?->stage_name,
            ];
        });

        // The portal register (portal-raised + imported from Zoho Books) and older invoices.
        $figures = app(\App\Services\FinanceFigures::class);
        $invoices = $figures->rows($request->user(), $client->id)
            ->sortByDesc(fn (array $row) => $row['date']?->timestamp ?? 0)
            ->map(fn (array $row) => [
                'id' => $row['id'], 'invoice_code' => $row['number'], 'status' => ucfirst($row['status']),
                'total_amount' => $row['invoice_amount'], 'balance_due' => $row['balance_due'] ?? $row['outstanding'],
                'currency' => $row['currency'], 'created_at' => $row['date']?->toDateString(), 'source' => $row['source'],
            ])->values();

        $summary = $figures->summary($request->user(), $client->id);
        $invoiceSummary = [
            'total_invoiced' => $summary['billed'],
            'total_received' => $summary['received'],
            'total_pending'  => $summary['outstanding'],
        ];

        $statement = app(\App\Services\ClientStatement::class);
        $ledger = $statement->lines($client->id);
        $quotesOpen = $statement->openQuotes($user, $client->id);
        $ledgerSummary = $statement->summary($ledger);
        $ledgerSummary['quoted'] = round((float) collect($quotesOpen)->sum('net_due'), 2);
        // Total receivable = ledger balance + proformas due.
        $ledgerSummary = \App\Services\ClientStatement::withProformas($ledgerSummary);

        return response()->json([
            'client'          => $client,
            'projects'        => $projects,
            'invoice_summary' => $invoiceSummary,
            'invoices'        => $invoices,
            'ledger'          => $ledger,
            'ledger_summary'  => $ledgerSummary,
            // Proformas sent but not invoiced: listed apart in "Ledger with quotes", never in the balance.
            'quotes_open'     => $quotesOpen,
        ]);
    }

    /**
     * The client's statement as PDF or Excel: "client" (the ledger, ready to send) or
     * "internal" (with source notes and the open proforma quotes).
     */
    public function statement(Request $request, $id)
    {
        $user = $request->user();
        $client = Client::findOrFail($id);
        if ($user->role === 'client_finance' || $user->isInventor()) {
            return response()->json(['message' => 'Forbidden'], 403);
        }
        if ($user->isClientRole() && ! $client->isVisibleToUser($user)) {
            return response()->json(['message' => 'Forbidden'], 403);
        }
        $this->authorize('view', $client);
        // plain = ledger without proformas; client = ledger + proformas listed apart (ready to send); internal = client + notes.
        $data = $request->validate(['format' => 'nullable|in:pdf,xlsx', 'view' => 'nullable|in:plain,client,internal']);
        $view = $data['view'] ?? 'client';
        if ($user->isClientRole() && $view === 'internal') {
            $view = 'client';
        }

        $file = app(\App\Services\ClientStatement::class)->render($client, $user, $data['format'] ?? 'pdf', $view);
        \App\Models\AuditLog::create([
            'user_id' => $user->id, 'action' => 'download_statement', 'subject_type' => 'Client', 'subject_id' => $client->id,
            'metadata' => ['format' => $data['format'] ?? 'pdf', 'view' => $view],
            'ip_address' => $request->ip(), 'user_agent' => $request->userAgent(),
        ]);

        return response($file['bytes'], 200, [
            'Content-Type' => $file['mime'],
            'Content-Disposition' => 'attachment; filename="'.$file['name'].'"',
            'Cache-Control' => 'no-store',
        ]);
    }

    public function addContact(Request $request, $id)
    {
        $user = $request->user();
        if (!in_array($user->role, ['super_admin', 'partner', 'manager', 'galvanizer'])) {
            return response()->json(['message' => 'Forbidden'], 403);
        }

        $client = Client::findOrFail($id);
        $this->authorize('update', $client);
        $validated = $request->validate([
            'name' => 'required|string|max:255',
            'title' => 'nullable|string|max:255',
            'email' => 'required|email|unique:client_contacts,email',
            'phone' => 'nullable|string',
            'role_type' => 'nullable|string',
        ]);

        $validated['client_id'] = $client->id;
        return response()->json(ClientContact::create($validated), 201);
    }
}
