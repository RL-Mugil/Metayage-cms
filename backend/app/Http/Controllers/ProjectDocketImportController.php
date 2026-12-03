<?php

namespace App\Http\Controllers;

use App\Models\AuditLog;
use App\Models\Client;
use App\Models\Project;
use App\Models\ProjectStage;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;

/**
 * Imports legacy DocketTrak Excel exports into the Projects table.
 *
 * Reference number parsing strategy:
 *  1. Normalise raw string (strip parens, collapse whitespace/underscores, uppercase)
 *  2. Detect format: LEGACY_MY6 | STANDARD_4CHAR | LEGACY_NUMERIC | SKIP
 *  3. Extract: seq (3-digit matter number), office_code, service_code
 *  4. Docket is built AFTER client resolution: {client_code}{seq}{office}{service}
 *
 * Covered patterns (across 2,748 DocketTrak rows):
 *  LEGACY_MY6    MY015018, MY015006 IN, MY015012US, MY157001 (806+)
 *  STD_EMBEDDED  023M003IN, 023M039PCT, 269M151INP, 269M088USNP
 *  STD_SPACE     023M003 IN, 068M014 IN DSN, 023M047 NPEP
 *  STD_3TOK      097Y007 AU DIV, A00M001 UK 1 DSN
 *  LETTER_PFX    A00M001, A04Y002 IN, B07M001 AU DSN  (92 rows)
 *  SEQ_LETTER    269M060A INC  (A/B/C variant on seq)
 *  DIVISIONAL    042M003 D1 IN, 381Y009 DIV 1
 *  EP_VALIDATE   269Y001 EP_DE, 269Y001 EP_ES
 *  LEGACY_NUM    157199 DSN
 */
class ProjectDocketImportController extends Controller
{
    // Full-name → 2-char office/country code
    private const COUNTRY_MAP = [
        'india'                     => 'IN',
        'united states'             => 'US',
        'usa'                       => 'US',
        'pct'                       => 'WO',
        'wipo'                      => 'WO',
        'epo'                       => 'EP',
        'european patent office'    => 'EP',
        'united kingdom'            => 'GB',
        'uk'                        => 'GB',
        'australia'                 => 'AU',
        'singapore'                 => 'SG',
        'japan'                     => 'JP',
        'canada'                    => 'CA',
        'china'                     => 'CN',
        'germany'                   => 'DE',
        'finland'                   => 'FI',
        'south africa'              => 'ZA',
        'korea - south'             => 'KR',
        'korea south'               => 'KR',
        'south korea'               => 'KR',
        'france'                    => 'FR',
        'spain'                     => 'ES',
        'hong kong'                 => 'HK',
        'uae'                       => 'AE',
        'united arab emirates'      => 'AE',
        'netherlands'               => 'NL',
        'israel'                    => 'IL',
        'indonesia'                 => 'ID',
        'new zealand'               => 'NZ',
        'russia'                    => 'RU',
        'eapo'                      => 'EA',
        'eurasian patent office'    => 'EA',
        'laos'                      => 'LA',
        'switzerland'               => 'CH',
        'korea - north'             => 'KP',
        'north korea'               => 'KP',
        'kuwait'                    => 'KW',
        'saudi arabia'              => 'SA',
        'algeria'                   => 'DZ',
        'iceland'                   => 'IS',
        'cambodia'                  => 'KH',
        'brazil'                    => 'BR',
        'vietnam'                   => 'VN',
        'up'                        => 'UP',
        'unitary patent'            => 'UP',
        'eu'                        => 'EP',  // generic EU → EPO
        'european union'            => 'EP',
    ];

    // Known 2-char office codes — used to disambiguate 2-char tokens as country vs. service
    private const KNOWN_OFFICES = [
        'IN','US','GB','AU','SG','JP','CA','CN','DE','FI','ZA','KR','FR','ES',
        'HK','AE','NL','IL','ID','NZ','RU','EA','LA','CH','KP','KW','SA','DZ',
        'IS','KH','BR','VN','WO','EP','UP','UK',
    ];

    // PTO Status keywords
    private const GRANTED_KEYWORDS    = ['grant', 'patent', 'register', 'renew', 'annuit', 'publication'];
    private const ABANDONED_KEYWORDS  = ['abandon', 'not interested', 'will take care', 'client will take', "don't want", 'not want to pursue', 'closed', 'lapsed'];
    private const TRANSFERRED_KEYWORDS = ['changed their attorney', 'change of attorney', 'new attorney', 'transferred to another', 'transferred attorney'];

    // ── Public endpoints ───────────────────────────────────────────────────

    /**
     * POST /api/projects/docket-import/preview
     * Dry-run: parse all rows, attempt client lookups, return summary.
     */
    public function preview(Request $request)
    {
        $user = $request->user();
        if (! in_array($user->role, ['super_admin', 'partner'], true)) {
            return response()->json(['message' => 'Forbidden'], 403);
        }

        $request->validate([
            'file'         => 'required|file|mimes:xlsx,xls,csv,txt',
            'mapping_file' => 'nullable|file|mimes:xlsx,xls,csv,txt',
        ]);
        $rows = $this->readExcel($request->file('file'));
        if (count($rows) > 3000) {
            return response()->json(['message' => 'File contains ' . count($rows) . ' rows — maximum allowed is 3,000 per upload. Split into smaller files.'], 422);
        }
        $parsed = array_map(fn ($r) => $this->parseRow($r), $rows);

        // Load explicit name→client_code mapping from the mapping file (if supplied)
        $explicitMap = $request->hasFile('mapping_file')
            ? $this->loadMappingFile($request->file('mapping_file'))
            : [];

        // Build fuzzy-match index: all existing clients keyed by normalised name
        $allClients   = Client::select('id', 'client_code', 'company_name', 'legal_name')->get();
        $clientIndex  = $this->buildClientIndex($allClients);

        // Bulk client resolution (read-only preview)
        $allNames = array_unique(array_filter(array_column($parsed, 'client_name')));
        $clientMap = [];
        foreach ($allNames as $name) {
            $clientMap[strtolower(trim($name))] = $this->resolveClient($name, $clientIndex, $explicitMap);
        }

        $total     = count($parsed);
        $skipped   = 0;
        $abandoned = 0;
        $granted   = 0;
        $knownClients   = [];
        $unknownClients = [];
        $tentativeDockets = [];
        $sampleRows = [];

        foreach ($parsed as $p) {
            if ($p['skip']) { $skipped++; continue; }

            $cname  = strtolower(trim($p['client_name']));
            $match  = $clientMap[$cname] ?? null;   // ['client'=>Client, 'matched_as'=>string, 'score'=>int]
            $client = $match['client'] ?? null;

            if ($client) {
                $knownClients[$cname] = ['name' => $p['client_name'], 'matched_as' => $match['matched_as'], 'score' => $match['score']];
                $docket = $client->client_code . $p['seq'] . $p['office_code'] . $p['service_code'];
            } else {
                $unknownClients[$cname] = $p['client_name'];
                $docket = '????' . $p['seq'] . $p['office_code'] . $p['service_code'];
            }

            $tentativeDockets[] = $docket;

            if (($p['status'] ?? '') === 'Closed') $abandoned++;
            if ($p['patent_granted'] ?? false) $granted++;

            if (count($sampleRows) < 10) {
                $sampleRows[] = array_merge($p, [
                    'tentative_docket' => $docket,
                    'client_match'     => $match ? ['matched_as' => $match['matched_as'], 'score' => $match['score']] : null,
                ]);
            }
        }

        // Conflict check on known-client dockets only
        $realDockets  = array_filter($tentativeDockets, fn ($d) => ! str_starts_with($d, '????'));
        $conflicts    = Project::whereIn('docket_number', array_values($realDockets))
                               ->pluck('docket_number')->toArray();

        return response()->json([
            'total'            => $total,
            'importable'       => $total - $skipped,
            'skipped'          => $skipped,
            'abandoned'        => $abandoned,
            'granted'          => $granted,
            'known_clients'    => count($knownClients),
            'unknown_clients'  => array_values($unknownClients),
            'docket_conflicts' => $conflicts,
            'sample'           => $sampleRows,
            'fuzzy_matches'    => array_values($knownClients),
        ]);
    }

    /**
     * POST /api/projects/docket-import/import
     * Actual import. One DB transaction per row; failures are collected, not fatal.
     */
    public function import(Request $request)
    {
        $user = $request->user();
        if (! in_array($user->role, ['super_admin', 'partner'], true)) {
            return response()->json(['message' => 'Forbidden'], 403);
        }

        $request->validate([
            'file'                  => 'required|file|mimes:xlsx,xls,csv,txt',
            'mapping_file'          => 'nullable|file|mimes:xlsx,xls,csv,txt',
            'skip_conflicts'        => 'boolean',
            'skip_transferred'      => 'boolean',
            'skip_unknown_clients'  => 'boolean',
            'default_partner_id'    => 'nullable|integer|exists:users,id',
            'default_manager_id'    => 'nullable|integer|exists:users,id',
        ]);

        set_time_limit(600); // large files can take several minutes

        $skipConflicts       = (bool) $request->input('skip_conflicts', true);
        $skipTransferred     = (bool) $request->input('skip_transferred', true);
        $skipUnknownClients  = (bool) $request->input('skip_unknown_clients', false);
        $defaultPartnerId    = $request->input('default_partner_id', $user->id);
        $defaultManagerId    = $request->input('default_manager_id', $user->id);

        $rows = $this->readExcel($request->file('file'));
        if (count($rows) > 3000) {
            return response()->json(['message' => 'File contains ' . count($rows) . ' rows — maximum allowed is 3,000 per upload. Split into smaller files.'], 422);
        }
        $parsed = array_map(fn ($r) => $this->parseRow($r), $rows);

        // Load explicit mapping if provided
        $explicitMap = $request->hasFile('mapping_file')
            ? $this->loadMappingFile($request->file('mapping_file'))
            : [];

        // Build fuzzy index once for the whole batch
        $allClients  = Client::select('id', 'client_code', 'company_name', 'legal_name')->get();
        $clientIndex = $this->buildClientIndex($allClients);

        // Pre-resolve all unique client names OUTSIDE transactions (fuzzy matching is expensive)
        $allNames   = array_unique(array_filter(array_column($parsed, 'client_name')));
        $clientCache = [];
        foreach ($allNames as $name) {
            $clientCache[strtolower(trim($name))] = $this->resolveClient($name, $clientIndex, $explicitMap);
        }

        $imported = 0;
        $skipped  = 0;
        $errors   = [];
        // Tracks clients created during this import so the same name isn't re-created
        $createdClients = []; // ['lower_name' => Client]

        foreach ($parsed as $idx => $p) {
            $rowNum  = $idx + 2;
            $nameLow = strtolower(trim($p['client_name']));

            if ($p['skip']) { $skipped++; continue; }

            if ($skipTransferred && ($p['transferred'] ?? false)) { $skipped++; continue; }

            $preResolved = $clientCache[$nameLow] ?? null;
            $createdBefore = array_keys($createdClients);

            try {
                DB::transaction(function () use (
                    $p, $nameLow, $user, $defaultPartnerId, $defaultManagerId,
                    $skipConflicts, $skipUnknownClients, $preResolved,
                    $rowNum, &$imported, &$skipped, &$errors, &$createdClients
                ) {
                    // Lock the pre-resolved client row; fuzzy matching already done above
                    $client = null;
                    if ($preResolved) {
                        $client = Client::where('id', $preResolved['client']->id)->lockForUpdate()->first();
                    }

                    if (! $client) {
                        // Check if we already created this client earlier in this import run
                        if (isset($createdClients[$nameLow])) {
                            $client = Client::where('id', $createdClients[$nameLow]->id)->lockForUpdate()->first();
                        }
                    }

                    if (! $client) {
                        if ($skipUnknownClients) {
                            $skipped++;
                            return;
                        }
                        $client = $this->createMinimalClient($p, $user);
                        $createdClients[$nameLow] = $client;
                    }

                    // Build the canonical 12-char docket
                    $docket = $client->client_code . $p['seq'] . $p['office_code'] . $p['service_code'];

                    if (Project::withTrashed()->where('docket_number', $docket)->lockForUpdate()->exists()) {
                        if ($skipConflicts) { $skipped++; return; }
                        $errors[] = "Row {$rowNum}: Docket '{$docket}' already exists — skipped.";
                        $skipped++;
                        return;
                    }

                    $project = Project::create([
                        'project_code'        => $docket,
                        'docket_number'       => $docket,
                        'client_id'           => $client->id,
                        'project_name'        => $p['title'] ?: ('Imported: ' . $docket),
                        'invention_title'     => $p['title'] ?: null,
                        'project_type'        => $p['project_type'],
                        'case_type'           => 'Filing',
                        'patent_office_code'  => $p['office_code'],
                        'service_code'        => $p['service_code'],
                        'application_number'  => $p['application_number'] ?: null,
                        'status'              => $p['status'],
                        'patent_granted'      => $p['patent_granted'],
                        'assigned_partner_id' => $defaultPartnerId,
                        'assigned_manager_id' => $defaultManagerId,
                        'notes'               => $this->buildNotes($p),
                        'circle'              => $p['circle'] ?: null,
                    ]);

                    // The same links a case made on the New case form gets: its invention family, the patent
                    // application (for prosecution services) and sibling application numbers. The stages stay the
                    // import's own (a closed or granted DocketTrak row must not restart a workflow).
                    $family = app(\App\Services\InventionFamilyService::class)->attach($project);
                    if (\App\Services\ServiceChangeService::isProsecution(strtoupper((string) $p['service_code']), $project->patent_office_code)) {
                        app(\App\Services\ServiceChangeService::class)->linkPatentApplication($project, $family);
                        $project->refresh();
                    }
                    if (! empty($p['application_number'])) {
                        app(\App\Services\ApplicationNumberSyncService::class)->backfill($project->fresh(), $p['application_number']);
                    }

                    $this->seedImportStages($project, $p);

                    AuditLog::create([
                        'user_id'      => $user->id,
                        'action'       => 'import',
                        'subject_type' => 'Project',
                        'subject_id'   => $project->id,
                        'metadata'     => ['source' => 'dockettrak', 'ref_number' => $p['raw_ref']],
                        'ip_address'   => request()->ip(),
                        'user_agent'   => request()->userAgent(),
                    ]);

                    $imported++;
                });
            } catch (\Throwable $e) {
                // The row rolled back, and so did any client it created: forget them so the next row creates it again.
                foreach (array_diff(array_keys($createdClients), $createdBefore) as $stale) {
                    unset($createdClients[$stale]);
                }
                report($e);
                $errors[] = "Row {$rowNum}: could not be imported (" . mb_substr($e->getMessage(), 0, 160) . ')';
                $skipped++;
            }
        }

        AuditLog::create([
            'user_id' => $user->id, 'action' => 'bulk_import_projects', 'subject_type' => 'DocketTrakImport', 'subject_id' => 0,
            'metadata' => ['source' => 'dockettrak', 'file' => $request->file('file')->getClientOriginalName(), 'imported' => $imported, 'skipped' => $skipped, 'failed_rows' => count($errors)],
            'ip_address' => $request->ip(), 'user_agent' => $request->userAgent(),
        ]);
        Cache::increment('dashboard_v');

        return response()->json(['imported' => $imported, 'skipped' => $skipped, 'errors' => $errors]);
    }

    /**
     * GET /api/projects/docket-import/sample?type=export|mapping
     * A sample of the file the importer reads: the DocketTrak export columns, or the client-name mapping file.
     */
    public function sample(Request $request)
    {
        if (! in_array($request->user()->role, ['super_admin', 'partner'], true)) {
            return response()->json(['message' => 'Forbidden'], 403);
        }
        $mapping = $request->query('type') === 'mapping';
        $book = new \PhpOffice\PhpSpreadsheet\Spreadsheet();
        $sheet = $book->getActiveSheet()->setTitle($mapping ? 'Mapping' : 'DocketTrak export');
        if ($mapping) {
            $sheet->fromArray(['DocketTrak Name', 'Client Code'], null, 'A1');
            $sheet->fromArray([['Acme Technologies Pvt Ltd', '023M'], ['Globex Corp.', '269M']], null, 'A2', true);
            $notes = ['One row per DocketTrak client name. "DocketTrak Name" is matched exactly as written in the export; "Client Code" is the portal client code it belongs to.',
                'A name found here is used before any automatic matching.'];
        } else {
            $sheet->fromArray(['Reference Number', 'Client', 'Title', 'Country', 'Application Number', 'PTO Status', 'Patent Number', 'Status'], null, 'A1');
            $sheet->fromArray([
                ['023M003 IN', 'Acme Technologies Pvt Ltd', 'Wireless charging pad', 'India', '202641012345', 'Under examination', '', 'Circle A'],
                ['269M088USNP', 'Globex Corp.', 'Battery cooling system', 'United States', '17/123,456', 'Patent granted', 'US 11,234,567 B2', ''],
                ['MY015006 IN', 'Initech Ltd', 'Sensor array', 'India', '', 'Abandoned', '', 'Circle B'],
            ], null, 'A2', true);
            $notes = ['Reference Number and Client are required; a row without either is skipped. Rows whose reference starts with IDPD are skipped.',
                'The reference is read in any of the DocketTrak formats (023M003IN, 023M003 IN DSN, MY015006 IN ...) and turned into the portal UIN: client code + number + office + service.',
                'PTO Status decides the case status (abandoned / transferred / granted keywords). "Circle A" or "Circle B" in Status sets the circle.',
                'Up to 3,000 rows per file. .xlsx, .xls and .csv are read; the first sheet that has a "Reference Number" column is used.'];
        }
        $sheet->getStyle('A1:H1')->getFont()->setBold(true);
        foreach (range('A', 'H') as $c) {
            $sheet->getColumnDimension($c)->setWidth(26);
        }
        $info = $book->createSheet()->setTitle('Notes');
        foreach ($notes as $n => $note) {
            $info->setCellValue('A' . ($n + 1), $note);
        }
        $info->getColumnDimension('A')->setWidth(120);
        $book->setActiveSheetIndex(0);
        $tmp = tempnam(sys_get_temp_dir(), 'dts') . '.xlsx';
        (new \PhpOffice\PhpSpreadsheet\Writer\Xlsx($book))->save($tmp);

        return response()->download($tmp, $mapping ? 'dockettrak-client-mapping-sample.xlsx' : 'dockettrak-export-sample.xlsx')->deleteFileAfterSend(true);
    }

    // ── Client fuzzy matching ──────────────────────────────────────────────

    /**
     * Common company-type suffixes we normalise away before comparing.
     * Order matters: longer tokens first so "Private Limited" matches before "Limited".
     */
    private const SUFFIX_MAP = [
        'private limited'     => '',
        'pvt. ltd.'           => '',
        'pvt ltd'             => '',
        'pvt. ltd'            => '',
        'p. ltd.'             => '',
        'p ltd'               => '',
        'p. ltd'              => '',
        '(p) ltd'             => '',
        '(p) limited'         => '',
        'pty ltd'             => '',
        'pty. ltd.'           => '',
        'pty limited'         => '',
        'pte. ltd.'           => '',
        'pte ltd'             => '',
        'incorporated'        => '',
        'inc.'                => '',
        'inc'                 => '',
        'limited'             => '',
        'ltd.'                => '',
        'ltd'                 => '',
        'llc'                 => '',
        'llp'                 => '',
        'opc pvt. ltd.'       => '',
        'opc pvt ltd'         => '',
        'gmbh'                => '',
        'sdn bhd'             => '',
        'co., ltd.'           => '',
        'co. ltd'             => '',
        'solutions'           => '',
        'technologies'        => '',
        'technology'          => '',
        'innovations'         => '',
        'innovation'          => '',
        'enterprises'         => '',
        'systems'             => '',
        'services'            => '',
        'labs'                => '',
        'lab'                 => '',
        'private'             => '',
        'public'              => '',
        'foundation'          => '',
        'university'          => '',
    ];

    /**
     * Normalise a company name for matching:
     * lowercase → strip punctuation → collapse suffix words → trim whitespace.
     */
    private function normaliseName(string $name): string
    {
        $s = strtolower(trim($name));
        // Remove punctuation except spaces
        $s = preg_replace('/[^a-z0-9 ]/', ' ', $s);
        // Apply suffix removals (longest first is guaranteed by SUFFIX_MAP order)
        foreach (self::SUFFIX_MAP as $suffix => $_) {
            $s = preg_replace('/\b' . preg_quote($suffix, '/') . '\b/', ' ', $s);
        }
        // Collapse multiple spaces
        return preg_replace('/\s+/', ' ', trim($s));
    }

    /**
     * Build an index of all existing clients keyed by normalised name.
     * Each entry: ['client' => Client, 'norm' => string]
     */
    private function buildClientIndex($clients): array
    {
        $index = [];
        foreach ($clients as $c) {
            $names = array_filter(array_unique([$c->company_name, $c->legal_name ?? '']));
            foreach ($names as $name) {
                $norm = $this->normaliseName($name);
                if ($norm !== '') {
                    $index[] = ['client' => $c, 'norm' => $norm, 'original' => $name];
                }
            }
        }
        return $index;
    }

    /**
     * Parse a ClientMapping.xlsx (the one we generate/user edits) into an
     * explicit name→client_code lookup.
     *
     * Expects columns: A=DocketTrak Name, B=Client Code (user-edited)
     * Returns ['normalised_docket_trak_name' => 'CLIENT_CODE', ...]
     */
    private function loadMappingFile(\Illuminate\Http\UploadedFile $file): array
    {
        $rows = $this->readExcelRaw($file);
        $map  = [];
        foreach ($rows as $row) {
            // Column headers from our generated file: "DocketTrak Name..." and "Client Code..."
            // We accept any column whose header starts with "DocketTrak" and "Client Code"
            $name = '';
            $code = '';
            foreach ($row as $header => $value) {
                $hl = strtolower(trim($header));
                if (str_starts_with($hl, 'dockettrak')) $name = trim($value);
                if (str_starts_with($hl, 'client code')) $code = trim($value);
            }
            if ($name !== '' && $code !== '') {
                $map[strtolower(trim($name))] = strtoupper($code);
            }
        }
        return $map;
    }

    /**
     * Resolve a DocketTrak client name to an existing Client.
     *
     * Resolution order:
     *  0. Explicit mapping file (highest priority — user-confirmed)
     *  1. Exact DB match on company_name or legal_name
     *  2. Normalised-suffix exact match
     *  3. Fuzzy similar_text() ≥ 82% similarity
     *
     * Returns ['client' => Client, 'matched_as' => string, 'score' => int] or null.
     */
    private function resolveClient(string $rawName, array $index, array $explicitMap = []): ?array
    {
        $rawLower = strtolower(trim($rawName));

        // Pass 0: explicit mapping file takes priority
        if (isset($explicitMap[$rawLower])) {
            $code   = $explicitMap[$rawLower];
            $client = Client::where('client_code', $code)->first();
            if ($client) {
                return ['client' => $client, 'matched_as' => $client->company_name . ' (mapped)', 'score' => 100];
            }
        }

        // Pass 1: exact DB lookup
        $exact = Client::whereRaw('LOWER(TRIM(company_name)) = ?', [$rawLower])
                       ->orWhereRaw('LOWER(TRIM(legal_name)) = ?', [$rawLower])
                       ->first();
        if ($exact) {
            return ['client' => $exact, 'matched_as' => $rawName, 'score' => 100];
        }

        // Pass 2 & 3: normalised + fuzzy on in-memory index
        $normInput = $this->normaliseName($rawName);
        if ($normInput === '') return null;

        $bestScore = 0;
        $bestEntry = null;

        foreach ($index as $entry) {
            if ($entry['norm'] === $normInput) {
                return ['client' => $entry['client'], 'matched_as' => $entry['original'], 'score' => 99];
            }
            similar_text($normInput, $entry['norm'], $pct);
            $score = (int) round($pct);
            if ($score > $bestScore) {
                $bestScore = $score;
                $bestEntry = $entry;
            }
        }

        if ($bestScore >= 82 && $bestEntry !== null) {
            return ['client' => $bestEntry['client'], 'matched_as' => $bestEntry['original'], 'score' => $bestScore];
        }

        return null;
    }

    /** The client a DocketTrak name refers to (exact, normalised or fuzzy), for the reconcile import. */
    public function clientForName(string $name): ?Client
    {
        $this->clientIndexCache ??= $this->buildClientIndex(Client::select('id', 'client_code', 'company_name', 'legal_name')->get());

        return $this->resolveClient($name, $this->clientIndexCache)['client'] ?? null;
    }

    /** @var array<int,array<string,mixed>>|null */
    private ?array $clientIndexCache = null;

    // ── Row parsing ────────────────────────────────────────────────────────

    private function parseRow(array $row): array
    {
        $rawRef    = trim($row['Reference Number'] ?? '');
        $clientName = trim($row['Client'] ?? '');
        $title     = trim($row['Title'] ?? '');
        $country   = trim($row['Country'] ?? '');
        $appNum    = trim($row['Application Number'] ?? '');
        $ptoStatus = trim($row['PTO Status'] ?? '');
        $patentNum = trim($row['Patent Number'] ?? '');
        $status    = trim($row['Status'] ?? '');

        if ($rawRef === '' || $clientName === '') {
            return ['skip' => true];
        }

        // Skip IDPD entries (different practice system, no mapping to ours)
        if (stripos($rawRef, 'IDPD') === 0) {
            return ['skip' => true, 'skip_reason' => 'IDPD format'];
        }

        // Country column gives us a fallback office code
        $columnOffice = $this->mapCountry($country);

        $parsed = $this->parseRefNumber($rawRef, $columnOffice);

        if ($parsed['parse_error'] ?? false) {
            // Still import with best-effort values; note the parse issue
        }

        $ptoLower     = strtolower($ptoStatus);
        $isAbandoned  = $this->matchesKeywords($ptoLower, self::ABANDONED_KEYWORDS);
        $isTransferred = $this->matchesKeywords($ptoLower, self::TRANSFERRED_KEYWORDS);
        $isGranted    = $patentNum !== '' || $this->matchesKeywords($ptoLower, self::GRANTED_KEYWORDS);

        $projectStatus = 'In Progress';
        if ($isAbandoned || $isTransferred) {
            $projectStatus = 'Closed';
        } elseif ($isGranted) {
            $projectStatus = 'Completed';
        }

        $circle = null;
        if (stripos($status, 'circle a') !== false) {
            $circle = 'A';
        } elseif (stripos($status, 'circle b') !== false) {
            $circle = 'B';
        }

        return [
            'skip'               => false,
            'raw_ref'            => $rawRef,
            'client_name'        => $clientName,
            'title'              => $title,
            'seq'                => $parsed['seq'],
            'office_code'        => $parsed['office_code'],
            'service_code'       => $parsed['service_code'],
            'project_type'       => $parsed['project_type'],
            'application_number' => $appNum,
            'patent_number'      => $patentNum,
            'status'             => $projectStatus,
            'patent_granted'     => $isGranted,
            'abandoned'          => $isAbandoned,
            'transferred'        => $isTransferred,
            'pto_status'         => $ptoStatus,
            'circle'             => $circle,
            'extra_notes'        => $parsed['extra_notes'] ?? '',
            'parse_error'        => $parsed['parse_error'] ?? false,
        ];
    }

    /**
     * Parse a DocketTrak reference number into its components.
     *
     * Returns:
     *   seq          – 3-digit matter sequence within the client
     *   office_code  – 2-char patent office / country code
     *   service_code – 3-char service code (PAT, PCT, DSN, CPT, NPA, DIV, INC, POA, CVP…)
     *   project_type – human label
     *   extra_notes  – any disambiguation notes
     *   parse_error  – true if the format was unrecognised
     */
    private function parseRefNumber(string $raw, string $defaultOffice): array
    {
        // Normalise
        $upper = strtoupper(trim($raw));
        $upper = preg_replace('/\s*\([^)]*\)/', '', $upper);   // strip "(text in parens)"
        $upper = preg_replace('/[\s_]+/', ' ', $upper);         // _ and multi-space → single space
        $upper = trim($upper);

        $parts  = explode(' ', $upper);
        $base   = $parts[0];
        $tokens = array_slice($parts, 1);

        $serviceCode = 'PAT';
        $officeCode  = null;   // resolved from ref; fallback = $defaultOffice
        $projectType = 'Utility Patent';
        $seq         = '001';
        $extraNotes  = '';

        // ── LEGACY_MY6: MY + exactly 6 digits + optional embedded 2-char country ──
        // MY015018, MY015006IN, MY015012US, MY157366
        if (preg_match('/^MY(\d{3})(\d{3})([A-Z]{2,3})?$/', $base, $m)) {
            $seq      = $m[2];
            $embedded = $m[3] ?? '';

            if ($embedded !== '') {
                [$officeCode, $serviceCode, $projectType] = $this->parseEmbeddedSuffix(
                    $embedded, $officeCode ?? $defaultOffice, $serviceCode, $projectType
                );
            }

            [$officeCode, $serviceCode, $projectType, $seqOff, $note] = $this->processTokens(
                $tokens, $officeCode, $serviceCode, $projectType
            );
            if ($note) $extraNotes .= $note;
            if ($seqOff > 0) $seq = sprintf('%03d', ((int) $seq) + $seqOff - 1);

            $officeCode = $officeCode ?? $defaultOffice ?: 'IN';
            return $this->buildResult($seq, $officeCode, $serviceCode, $projectType, $extraNotes);
        }

        // ── STANDARD: {4-char-prefix}[A-Z0-9]{3}[MY]  +  {3-digit seq}  +  optional letter variant  +  optional embedded suffix ──
        // Covers numeric prefixes (023M, 018Y) AND letter prefixes (A00M, B07M)
        // Also covers embedded: 023M039PCT, 269M151INP, 269M088USNP, 023M003IN
        // IMPORTANT: known multi-char suffixes (PCT, USNP, INP, USP, NP) must be listed BEFORE [A-Z]{2}
        // and [A-Z]? so they don't get greedily split into seqLetter + partial suffix.
        if (preg_match('/^([A-Z0-9]{3}[MY])(\d{3})(PCT|USNP|INP|USP|NP|[A-Z]{2}|[A-Z]?)(.*)$/', $base, $m)) {
            $seq    = $m[2];
            $suffix = $m[3];  // known multi-char suffix, 2-char country, or single seq-letter A/B/C
            $tail   = $m[4];  // anything remaining after captured suffix

            // Distinguish single-letter seq variant (A/B/C) from an embedded country/service suffix
            if (preg_match('/^[A-Z]$/', $suffix)) {
                $seqLetter = $suffix;
                $embedded  = $tail;
            } else {
                $seqLetter = '';
                $embedded  = $suffix . $tail;
            }

            if ($seqLetter !== '') {
                $extraNotes .= "Seq variant: {$seqLetter}. ";
            }

            if ($embedded !== '') {
                [$officeCode, $serviceCode, $projectType] = $this->parseEmbeddedSuffix(
                    $embedded, $officeCode ?? $defaultOffice, $serviceCode, $projectType
                );
            }

            [$officeCode, $serviceCode, $projectType, $seqOff, $note] = $this->processTokens(
                $tokens, $officeCode, $serviceCode, $projectType
            );
            if ($note) $extraNotes .= $note;
            if ($seqOff > 0) $seq = sprintf('%03d', ((int) $seq) + $seqOff - 1);

            $officeCode = $officeCode ?? $defaultOffice ?: 'IN';
            return $this->buildResult($seq, $officeCode, $serviceCode, $projectType, $extraNotes);
        }

        // ── LEGACY NUMERIC: all-digit base, e.g. "157199 DSN" ──
        if (preg_match('/^\d+$/', $base)) {
            $seq = sprintf('%03d', (int) substr($base, -3));
            [$officeCode, $serviceCode, $projectType, $seqOff, $note] = $this->processTokens(
                $tokens, $officeCode, $serviceCode, $projectType
            );
            if ($note) $extraNotes .= $note;
            $officeCode = $officeCode ?? $defaultOffice ?: 'IN';
            return $this->buildResult($seq, $officeCode, $serviceCode, $projectType, $extraNotes);
        }

        // ── UNRECOGNISED ──
        return [
            'seq'          => '001',
            'office_code'  => $defaultOffice ?: 'IN',
            'service_code' => 'PAT',
            'project_type' => 'Utility Patent',
            'extra_notes'  => "Unrecognised ref format: {$raw}",
            'parse_error'  => true,
        ];
    }

    /**
     * Handle chars embedded directly after the matter seq in the base token.
     * Examples: "IN" (country), "PCT" (PCT office), "INP" (India NP), "USNP" (US NP), "USP" (US patent).
     */
    private function parseEmbeddedSuffix(string $embedded, string $currentOffice, string $svc, string $pt): array
    {
        return match ($embedded) {
            'PCT'  => ['WO', 'PCT', 'Patent - PCT'],
            'INP'  => ['IN', 'CPT', 'Utility Patent'],   // India Non-Provisional
            'USNP' => ['US', 'CPT', 'Utility Patent'],   // US Non-Provisional
            'USP'  => ['US', 'PAT', 'Utility Patent'],   // US Patent granted
            'NP'   => ['US', 'CPT', 'Utility Patent'],   // Non-Provisional (US default)
            'EP'   => ['EP', $svc, $pt],
            'WO'   => ['WO', 'PCT', 'Patent - PCT'],
            default => (strlen($embedded) === 2)
                ? [$embedded, $svc, $pt]   // 2-char = country code embedded
                : [$currentOffice, $this->lookupServiceSuffix($embedded) ?? $svc, $pt],
        };
    }

    /**
     * Process space-separated suffix tokens (after the base token).
     *
     * Returns: [officeCode, serviceCode, projectType, seqOffset, extraNotes]
     *   seqOffset > 0 means "UK 2" or "EU 2" → synthetic seq increment
     */
    private function processTokens(array $tokens, ?string $officeCode, string $serviceCode, string $projectType): array
    {
        $extraNotes = '';
        $seqOffset  = 0;
        $i = 0;
        $count = count($tokens);

        while ($i < $count) {
            $tok = $tokens[$i];

            // Pure numeric: disambiguation counter like "UK 1", "EU 2"
            if (ctype_digit($tok)) {
                $seqOffset = (int) $tok;
                $i++;
                continue;
            }

            // D1 / D2 → divisional
            if (preg_match('/^D[12]$/', $tok)) {
                $serviceCode = 'DIV';
                $projectType = 'Utility Patent';
                $i++;
                // Optional country next
                if (isset($tokens[$i]) && $this->isOfficeToken($tokens[$i])) {
                    $officeCode = $this->resolveOfficeToken($tokens[$i]);
                    $i++;
                }
                continue;
            }

            // DIV (text form)
            if ($tok === 'DIV') {
                $serviceCode = 'DIV';
                $i++;
                continue;
            }

            // UK → GB
            if ($tok === 'UK') {
                $officeCode = 'GB';
                $i++;
                continue;
            }

            // EP followed by 2-char validation country: "EP DE", "EP ES"
            if ($tok === 'EP' && isset($tokens[$i+1]) && strlen($tokens[$i+1]) === 2 && ctype_alpha($tokens[$i+1])) {
                $officeCode = 'EP';
                $extraNotes .= "Validated in {$tokens[$i+1]}. ";
                $i += 2;
                continue;
            }

            // 2-char token → country / office
            if ($this->isOfficeToken($tok)) {
                $resolved = $this->resolveOfficeToken($tok);
                if ($resolved !== null) {
                    $officeCode = $resolved;
                }
                $i++;
                continue;
            }

            // 3+ char token → try as service code
            $svcResult = $this->lookupServiceToken($tok);
            if ($svcResult !== null) {
                // PCT is special: also sets office
                if ($tok === 'PCT' && ($officeCode === null || $officeCode === 'IN')) {
                    $officeCode = 'WO';
                }
                [$serviceCode, $projectType] = $svcResult;
            }
            $i++;
        }

        return [$officeCode, $serviceCode, $projectType, $seqOffset, $extraNotes];
    }

    /** True if the token is a known 2-char office/country code. */
    private function isOfficeToken(string $tok): bool
    {
        return strlen($tok) === 2 && ctype_alpha($tok) && in_array(strtoupper($tok), self::KNOWN_OFFICES, true);
    }

    /** Map a 2-char token to our normalised office code (UK → GB). */
    private function resolveOfficeToken(string $tok): ?string
    {
        $upper = strtoupper($tok);
        if ($upper === 'UK') return 'GB';
        if (in_array($upper, self::KNOWN_OFFICES, true)) return $upper;
        return null;
    }

    /**
     * Map a service suffix embedded in the base token.
     * Returns the service code string, or null if unrecognised.
     */
    private function lookupServiceSuffix(string $tok): ?string
    {
        return match (strtoupper($tok)) {
            'DSN'         => 'DSN',
            'PCT'         => 'PCT',
            'INC'         => 'INC',
            'NPEP', 'NPA' => 'NPA',
            'CVP'         => 'CVP',
            'POA'         => 'POA',
            'DIV'         => 'DIV',
            'FER'         => 'FER',
            'PRV'         => 'PRV',
            'CPT'         => 'CPT',
            'HRG'         => 'HRG',
            'FTO'         => 'FTO',
            'PAS', 'SRH'  => 'PAS',
            default       => null,
        };
    }

    /**
     * Map a space-token to [serviceCode, projectType], or null if it's not a service token.
     */
    private function lookupServiceToken(string $tok): ?array
    {
        return match (strtoupper($tok)) {
            'DSN'         => ['DSN', 'Design Patent'],
            'PCT'         => ['PCT', 'Patent - PCT'],
            'INC'         => ['INC', 'Utility Patent'],
            'NPEP', 'NPA' => ['NPA', 'Utility Patent'],
            'CVP'         => ['CVP', 'Utility Patent'],
            'POA'         => ['POA', 'Utility Patent'],
            'DIV'         => ['DIV', 'Utility Patent'],
            'NP'          => ['CPT', 'Utility Patent'],   // Non-Provisional
            'INP'         => ['CPT', 'Utility Patent'],   // India NP
            'USP'         => ['PAT', 'Utility Patent'],   // US granted
            'TM', 'TMK'   => ['TM',  'Trademark'],
            'FER'         => ['FER', 'Utility Patent'],
            'PAS', 'SRH'  => ['PAS', 'Utility Patent'],
            'PRV'         => ['PRV', 'Utility Patent'],
            'CPT'         => ['CPT', 'Utility Patent'],
            'HRG'         => ['HRG', 'Utility Patent'],
            'FTO'         => ['FTO', 'Utility Patent'],
            'FP'          => ['FP',  'Utility Patent'],
            default       => null,
        };
    }

    private function buildResult(string $seq, string $office, string $service, string $type, string $notes): array
    {
        return [
            'seq'          => str_pad($seq, 3, '0', STR_PAD_LEFT),
            'office_code'  => strtoupper(substr($office, 0, 2)),
            'service_code' => strtoupper(substr($service, 0, 3)),
            'project_type' => $type,
            'extra_notes'  => trim($notes),
            'parse_error'  => false,
        ];
    }

    private function mapCountry(string $name): string
    {
        if (strlen($name) === 2 && ctype_upper($name)) return $name;
        $key = strtolower(trim($name));
        return self::COUNTRY_MAP[$key] ?? '';
    }

    private function matchesKeywords(string $haystack, array $keywords): bool
    {
        foreach ($keywords as $kw) {
            if (str_contains($haystack, $kw)) return true;
        }
        return false;
    }

    // ── Stage seeding ──────────────────────────────────────────────────────

    private function seedImportStages(Project $project, array $p): void
    {
        if ($p['status'] === 'Closed') {
            $stageName = ($p['abandoned'] ?? false) ? 'Abandoned' : 'Case Transferred';
            ProjectStage::create([
                'project_id'     => $project->id,
                'stage_name'     => $stageName,
                'status'         => 'Completed',
                'sequence_order' => 0,
                'duration_days'  => 0,
                'due_date'       => now(),
            ]);
            return;
        }

        if ($p['patent_granted'] ?? false) {
            ProjectStage::create([
                'project_id'     => $project->id,
                'stage_name'     => 'Granted',
                'status'         => 'Completed',
                'sequence_order' => 0,
                'duration_days'  => 0,
                'due_date'       => now(),
            ]);
            return;
        }

        $stages = $this->defaultStagesForService(strtoupper($p['service_code']));
        foreach ($stages as $i => $name) {
            ProjectStage::create([
                'project_id'     => $project->id,
                'stage_name'     => $name,
                'status'         => $i === 0 ? 'In Progress' : 'Pending',
                'sequence_order' => $i,
                'duration_days'  => 15,
                'due_date'       => now()->addDays(($i + 1) * 15),
            ]);
        }
    }

    private function defaultStagesForService(string $svc): array
    {
        // Single source of truth — delegate to ProjectController::stagesForCode()
        // so import-created matters always match the canonical stage arrays.
        return app(ProjectController::class)->stagesForCode($svc);
    }

    // ── Client creation ────────────────────────────────────────────────────

    private function createMinimalClient(array $p, $user): Client
    {
        $rawRef    = $p['raw_ref'] ?? '';
        $isIndian  = (bool) preg_match('/\d{3}M|MY\d{3}|^[A-Z]\d{2}M/', strtoupper($rawRef));
        $nationality = $isIndian ? 'India' : 'Unknown';
        $gstType     = $isIndian ? 'B2C' : 'Export';

        $suffix = $isIndian ? 'M' : 'Y';

        // Use the same pattern as ClientController::generateClientCode()
        // Codes are [Letter][2-digits][M|Y], e.g. C00M, C01M, C99M, D00M …
        $all  = Client::whereNotNull('client_code')->lockForUpdate()->get(['client_code']);
        $last = $all->filter(fn($c) => preg_match('/^[C-Z][0-9]{2}[MY]?$/', $c->client_code))
                    ->sort(fn($a, $b) => strcmp($b->client_code, $a->client_code))
                    ->first()?->client_code;

        $base = $last ? substr($last, 0, 3) : 'C00';
        $letter = $base[0];
        $num    = (int) substr($base, 1, 2);
        if ($num < 99) {
            $base = $letter . str_pad($num + 1, 2, '0', STR_PAD_LEFT);
        } else {
            $base = chr(ord($letter) + 1) . '00';
        }

        $code = $base . $suffix;
        // Guard against any remaining collision
        while (Client::withTrashed()->where('client_code', $code)->exists()) {
            $letter = $base[0];
            $num    = (int) substr($base, 1, 2);
            if ($num < 99) {
                $base = $letter . str_pad($num + 1, 2, '0', STR_PAD_LEFT);
            } else {
                $base = chr(ord($letter) + 1) . '00';
            }
            $code = $base . $suffix;
        }

        $client = Client::create([
            'client_code'  => $code,
            'company_name' => $p['client_name'],
            'legal_name'   => $p['client_name'],
            'client_type'  => 'organization',
            'nationality'  => $nationality,
            'gst_type'     => $gstType,
            'status'       => 'Active',
        ]);

        AuditLog::create([
            'user_id'      => $user->id,
            'action'       => 'create',
            'subject_type' => 'Client',
            'subject_id'   => $client->id,
            'metadata'     => ['source' => 'dockettrak_import', 'name' => $p['client_name']],
            'ip_address'   => request()->ip(),
            'user_agent'   => request()->userAgent(),
        ]);

        return $client;
    }

    // ── Notes builder ──────────────────────────────────────────────────────

    private function buildNotes(array $p): ?string
    {
        $parts = [];
        if ($p['pto_status'])  $parts[] = 'PTO Status: '  . $p['pto_status'];
        if ($p['patent_number']) $parts[] = 'Patent No: ' . $p['patent_number'];
        if ($p['extra_notes']) $parts[] = 'Parse notes: ' . $p['extra_notes'];
        $parts[] = 'Imported from DocketTrak (ref: ' . $p['raw_ref'] . ')';
        return implode("\n", $parts);
    }

    /**
     * readExcelRaw — same as readExcel but for any xlsx (no DocketTrak-specific assumptions).
     * Used for reading the mapping file.
     */
    private function readExcelRaw(\Illuminate\Http\UploadedFile $file): array
    {
        return $this->readExcel($file);
    }

    // ── Excel reader ───────────────────────────────────────────────────────

    /**
     * Read the upload with PhpSpreadsheet (.xlsx, .xls or .csv): the first sheet that has a "Reference Number" column
     * (else the first sheet), cell values as displayed so dates stay dates, rows keyed by their header.
     */
    private function readExcel(\Illuminate\Http\UploadedFile $file): array
    {
        try {
            $book = \PhpOffice\PhpSpreadsheet\IOFactory::load($file->getRealPath());
        } catch (\Throwable) {
            abort(422, 'Cannot read the uploaded file. Use an .xlsx, .xls or .csv exported from DocketTrak (a sample is available to download).');
        }

        $sheet = null;
        foreach ($book->getAllSheets() as $candidate) {
            $header = $candidate->rangeToArray('A1:' . $candidate->getHighestColumn() . '1', null, true, true, false)[0] ?? [];
            if (collect($header)->contains(fn ($h) => strcasecmp(trim((string) $h), 'Reference Number') === 0)) { $sheet = $candidate; break; }
        }
        $sheet ??= $book->getSheet(0);

        $raw = $sheet->toArray(null, true, true, false);
        if (count($raw) < 1) return [];
        $headers = array_map(fn ($h) => trim((string) ($h ?? '')), array_shift($raw));
        $rows = [];
        foreach ($raw as $line) {
            $values = array_map(fn ($v) => trim((string) ($v ?? '')), array_slice(array_pad($line, count($headers), ''), 0, count($headers)));
            if (implode('', $values) === '') continue;     // an empty line
            $rows[] = array_combine($headers, $values);
        }

        return $rows;
    }
}
