<?php

namespace App\Http\Controllers;

use App\Http\Requests\StoreProjectRequest;
use App\Models\AuditLog;
use App\Models\Client;
use App\Models\Inventor;
use App\Models\Project;
use App\Models\User;
use App\Services\ForeignFilingPermission;
use App\Services\GoogleCalendarService;
use App\Services\TrademarkMatterService;
use Illuminate\Http\Request;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Validator;
use Illuminate\Validation\ValidationException;
use PhpOffice\PhpSpreadsheet\Cell\Coordinate;
use PhpOffice\PhpSpreadsheet\Cell\DataValidation;
use PhpOffice\PhpSpreadsheet\Spreadsheet;
use PhpOffice\PhpSpreadsheet\Writer\Xlsx;

/**
 * Bulk case import, one client at a time (the client is chosen in the UI; the file carries case fields).
 *
 * Every input of the "New case" form has a column. Each row is checked with the same rules as the form,
 * saved on its own (one bad row never loses the rest), and reported by its row number. Nothing is silently
 * defaulted: an invalid Case Type, Urgency, Status, date or person is an error on that row.
 */
class ProjectImportController extends Controller
{
    private const CASE_TYPES = [
        'Patent – Utility', 'Patent – Design', 'Patent – PCT',
        'Trademark', 'Copyright', 'Geographical Indication',
        'Plant Variety', 'Semiconductor Layout Design',
        'Trade Secret', 'IP Litigation', 'IP Licensing',
        'IP Audit', 'Technology Transfer', 'General Advisory',
    ];
    private const URGENCIES = ['Low', 'Normal', 'High', 'Critical'];
    private const STATUSES  = ['Open', 'In Progress', 'On Hold'];
    private const CIRCLES   = ['A', 'B'];

    /** key => header shown in the template (the importer matches on the key, so punctuation in a header does not matter). */
    public const COLUMNS = [
        'uin_docket'         => 'UIN / Docket (blank = auto)',
        'invention_title'    => 'Invention Title',
        'case_type'          => 'Case Type',
        'patent_office_code' => 'Patent Office Code',
        'service_code'       => 'Service Code',
        'application_number' => 'Application Number',
        'technology_field'   => 'Technology Field',
        'filing_date'        => 'Filing Date (YYYY-MM-DD)',
        'target_filing_date' => 'Target Filing Date (YYYY-MM-DD)',
        'hard_deadline'      => 'Hard Deadline (YYYY-MM-DD)',
        'idf_received_date'  => 'IDF Received Date (YYYY-MM-DD)',
        'advance_payment_date' => 'Advance Payment Date (YYYY-MM-DD)',
        'partial_payment_date' => 'Partial Payment Date (YYYY-MM-DD)',
        'full_payment_date'  => 'Full Payment Date (YYYY-MM-DD)',
        'urgency'            => 'Urgency',
        'status'             => 'Status',
        'circle'             => 'Circle (A or B)',
        'client_manager'     => 'Client Manager (name or email)',
        'partner'            => 'Partner (name or email)',
        'secondary_manager'  => 'Secondary Manager (name or email)',
        'person_responsible' => 'Person Responsible (name or email)',
        'inventors'          => 'Inventors (names or emails, separated by ;)',
        'mark_text'          => 'Mark Text (trademarks)',
        'mark_type'          => 'Mark Type (trademarks)',
        'nice_classes'       => 'Nice Classes (trademarks, e.g. 9, 42)',
        'notes'              => 'Notes',
    ];

    private const DATE_KEYS = ['filing_date', 'target_filing_date', 'hard_deadline', 'idf_received_date', 'advance_payment_date', 'partial_payment_date', 'full_payment_date'];

    /** Older and alternative header names, mapped to the current keys (the first template called the UIN column "Project Name"). */
    private const ALIASES = [
        'project_name' => 'uin_docket', 'uin' => 'uin_docket', 'docket' => 'uin_docket', 'docket_number' => 'uin_docket', 'case_id' => 'uin_docket',
        'patent_title' => 'invention_title', 'title' => 'invention_title',
        'patent_engineer' => 'person_responsible', 'manager' => 'client_manager',
    ];

    private function denyUnauthorized(Request $request): ?\Illuminate\Http\JsonResponse
    {
        if (in_array($request->user()->role, User::CLIENT_ROLES, true)) {
            return response()->json(['message' => 'Forbidden'], 403);
        }
        return null;
    }

    private static function offices(): array
    {
        static $codes;
        if ($codes !== null) return $codes;
        // Prefer DB-managed list (Settings → System → Country Codes)
        $json = DB::table('system_settings')->where('key', 'dropdown_country_codes')->value('value');
        $rows = $json ? json_decode($json, true) : null;
        if (!empty($rows)) {
            $codes = array_column($rows, 'label', 'code');
            return $codes;
        }
        // Fall back to static config
        $cfg   = require config_path('project_import_codes.php');
        $codes = $cfg['offices'] ?? [];
        return $codes;
    }

    private static function services(): array
    {
        static $codes;
        if ($codes !== null) return $codes;
        // Prefer DB-managed list (Settings → System → Service Codes)
        $json = DB::table('system_settings')->where('key', 'dropdown_service_codes')->value('value');
        $rows = $json ? json_decode($json, true) : null;
        if (!empty($rows)) {
            $codes = array_column($rows, 'label', 'code');
            return $codes;
        }
        // Fall back to static config
        $cfg   = require config_path('project_import_codes.php');
        $codes = $cfg['services'] ?? [];
        return $codes;
    }

    /** Downloadable .xlsx template: dropdowns on the enum columns, an Example sheet, and a Reference sheet of every code. */
    public function template(Request $request)
    {
        if ($deny = $this->denyUnauthorized($request)) return $deny;

        $wb = new Spreadsheet();
        $offices = self::offices();
        $services = self::services();
        $markTypes = TrademarkMatterService::markTypes();

        // ── Lists sheet (hidden) drives the dropdowns ──
        $lists = $wb->createSheet();
        $lists->setTitle('Lists');
        $sets = ['A' => self::CASE_TYPES, 'B' => array_keys($offices), 'C' => array_keys($services), 'D' => self::URGENCIES, 'E' => self::STATUSES, 'F' => self::CIRCLES, 'G' => $markTypes];
        foreach ($sets as $col => $values) {
            foreach (array_values($values) as $i => $v) {
                $lists->setCellValue($col . ($i + 1), $v);
            }
        }
        $lists->setSheetState(\PhpOffice\PhpSpreadsheet\Worksheet\Worksheet::SHEETSTATE_HIDDEN);

        // ── Reference sheet: how to fill it, and every code with its meaning ──
        $ref = $wb->createSheet();
        $ref->setTitle('Reference');
        $ref->setCellValue('A1', 'How to fill the Cases sheet');
        $notes = [
            'One row per case. The client is chosen in the portal when you upload, not in the file.',
            'UIN / Docket: leave blank and the portal makes the next one for the client; or type the full UIN (client + 3-digit number + office + service).',
            'Patent Office Code and Service Code are required when the UIN is blank. See the code lists to the right.',
            'Dates: YYYY-MM-DD (e.g. 2026-12-31). Urgency, Status, Case Type, Circle have dropdowns; anything else is reported against its row.',
            'Client Manager, Partner, Secondary Manager and Person Responsible: a firm user\'s name or login email. Blank Partner / Client Manager = you.',
            'Inventors: names or emails of this client\'s inventors, separated by ;  Mark Text / Mark Type / Nice Classes only for trademark service codes (TMF = one class, TMC = two or more).',
            'A row that fails is skipped and reported by row number; the other rows are still imported.',
        ];
        foreach ($notes as $n => $note) {
            $ref->setCellValue('A' . ($n + 2), $note);
        }
        $ref->setCellValue('D1', 'Patent Office Codes');
        $r = 2;
        foreach ($offices as $code => $label) {
            $ref->setCellValue("D{$r}", $code);
            $ref->setCellValue("E{$r}", $label);
            $r++;
        }
        $ref->setCellValue('G1', 'Service Codes');
        $r = 2;
        foreach ($services as $code => $label) {
            $ref->setCellValue("G{$r}", $code);
            $ref->setCellValue("H{$r}", $label);
            $r++;
        }
        foreach (['A1', 'D1', 'G1'] as $c) {
            $ref->getStyle($c)->getFont()->setBold(true);
        }
        $ref->getColumnDimension('A')->setWidth(90);
        $ref->getColumnDimension('E')->setWidth(38);
        $ref->getColumnDimension('H')->setWidth(48);

        // ── Example sheet: filled rows to copy from (kept out of the Cases sheet so it is never imported by accident) ──
        $example = $wb->createSheet();
        $example->setTitle('Example');
        $letters = [];
        foreach (array_keys(self::COLUMNS) as $i => $key) {
            $letters[$key] = Coordinate::stringFromColumnIndex($i + 1);
        }
        foreach (self::COLUMNS as $key => $header) {
            $example->setCellValue($letters[$key] . '1', $header);
        }
        $samples = [
            ['invention_title' => 'Wireless charging pad', 'case_type' => 'Patent – Utility', 'patent_office_code' => 'IN', 'service_code' => 'PRV', 'technology_field' => 'Consumer electronics',
                'filing_date' => '2026-03-15', 'target_filing_date' => '2026-03-31', 'hard_deadline' => '2027-03-15', 'urgency' => 'Normal', 'status' => 'Open', 'circle' => 'A',
                'client_manager' => 'manager@firm.example', 'person_responsible' => 'Asha Rao', 'inventors' => 'Ravi Kumar; priya@client.example', 'notes' => 'Provisional filed in India'],
            ['invention_title' => 'ACME wordmark', 'case_type' => 'Trademark', 'patent_office_code' => 'IN', 'service_code' => 'TMF', 'urgency' => 'High', 'status' => 'Open',
                'mark_text' => 'ACME', 'mark_type' => $markTypes[0] ?? '', 'nice_classes' => '9'],
        ];
        foreach ($samples as $n => $sample) {
            foreach ($sample as $key => $value) {
                $example->setCellValueExplicit($letters[$key] . ($n + 2), (string) $value, \PhpOffice\PhpSpreadsheet\Cell\DataType::TYPE_STRING);
            }
        }
        $example->getStyle('A1:' . end($letters) . '1')->getFont()->setBold(true);
        foreach ($letters as $col) {
            $example->getColumnDimension($col)->setWidth(24);
        }

        // ── Main sheet ──
        $sheet = $wb->getSheet(0);
        $sheet->setTitle('Cases');
        foreach (self::COLUMNS as $key => $header) {
            $sheet->setCellValue($letters[$key] . '1', $header);
            $sheet->getColumnDimension($letters[$key])->setWidth(max(18, min(40, strlen($header) + 4)));
        }
        $lastCol = end($letters);
        $sheet->getStyle("A1:{$lastCol}1")->getFont()->setBold(true);
        $sheet->getStyle("A1:{$lastCol}1")->getFill()
            ->setFillType(\PhpOffice\PhpSpreadsheet\Style\Fill::FILL_SOLID)
            ->getStartColor()->setARGB('FFDDEBF7');
        $sheet->freezePane('A2');

        // Dates and codes must arrive as text, so Excel never turns them into numbers or dates.
        foreach (array_merge(self::DATE_KEYS, ['uin_docket', 'application_number', 'nice_classes']) as $key) {
            $sheet->getStyle("{$letters[$key]}2:{$letters[$key]}500")->getNumberFormat()->setFormatCode('@');
        }

        // Dropdown validations for rows 2–500
        $dropdowns = [
            'case_type' => 'Lists!$A$1:$A$' . count(self::CASE_TYPES),
            'patent_office_code' => 'Lists!$B$1:$B$' . max(1, count($offices)),
            'service_code' => 'Lists!$C$1:$C$' . max(1, count($services)),
            'urgency' => 'Lists!$D$1:$D$' . count(self::URGENCIES),
            'status' => 'Lists!$E$1:$E$' . count(self::STATUSES),
            'circle' => 'Lists!$F$1:$F$' . count(self::CIRCLES),
            'mark_type' => 'Lists!$G$1:$G$' . max(1, count($markTypes)),
        ];
        foreach ($dropdowns as $key => $range) {
            $dv = new DataValidation();
            $dv->setType(DataValidation::TYPE_LIST)
                ->setErrorStyle(DataValidation::STYLE_STOP)
                ->setAllowBlank(true)
                ->setShowDropDown(true)
                ->setShowErrorMessage(true)
                ->setErrorTitle('Invalid value')
                ->setError('Pick a value from the dropdown list.')
                ->setFormula1($range);
            $sheet->setDataValidation("{$letters[$key]}2:{$letters[$key]}500", $dv);
        }

        $wb->setActiveSheetIndex(0);

        $tmp = tempnam(sys_get_temp_dir(), 'tpl') . '.xlsx';
        (new Xlsx($wb))->save($tmp);

        return response()->download($tmp, 'case-import-template-v3.xlsx', [
            'Content-Type' => 'application/vnd.openxmlformats-officedocument.spreadsheetml.sheet',
        ])->deleteFileAfterSend(true);
    }

    /** Return list of sheets in the uploaded file so the user can pick which one to import. */
    public function inspectSheets(Request $request)
    {
        if ($deny = $this->denyUnauthorized($request)) return $deny;

        $request->validate(['file' => 'required|file|mimes:xlsx,xls,csv|max:10240']);

        $file = $request->file('file');
        $ext  = strtolower($file->getClientOriginalExtension());

        if (in_array($ext, ['xlsx', 'xls'])) {
            $spreadsheet = \PhpOffice\PhpSpreadsheet\IOFactory::load($file->getRealPath());
            $sheets = [];
            foreach ($spreadsheet->getAllSheets() as $sheet) {
                $name = $sheet->getTitle();
                if (in_array(strtolower($name), self::SYSTEM_SHEETS, true)) continue;
                $rows = max(0, $sheet->getHighestDataRow() - 1); // subtract header row
                $sheets[] = ['name' => $name, 'rows' => $rows, 'is_data_sheet' => $rows > 0];
            }
            return response()->json(['sheets' => $sheets]);
        }

        // CSV — single "sheet"
        return response()->json(['sheets' => [['name' => 'Sheet1', 'rows' => -1, 'is_data_sheet' => true]]]);
    }

    private const SYSTEM_SHEETS = ['lists', 'reference', 'example', 'instructions'];

    /** Import cases for ONE client from the filled template. */
    public function import(Request $request)
    {
        if ($deny = $this->denyUnauthorized($request)) return $deny;

        $request->validate([
            'client_id'       => 'required|integer|exists:clients,id',
            'file'            => 'required|file|mimes:xlsx,xls,csv,txt|max:10240',
            'skip_duplicates' => 'nullable|string',
            'sheet_name'      => 'nullable|string|max:100',
        ]);

        $client = Client::findOrFail($request->client_id);
        $rows   = $this->parseUploadedFile($request->file('file'), $request->input('sheet_name'));

        // ── Phase 1: detect duplicates before the user has decided ────────────
        $duplicates = $this->detectDuplicates($rows, $client);
        if (! $request->has('skip_duplicates') && $duplicates) {
            return response()->json(['requires_confirmation' => true, 'duplicates' => array_values($duplicates)]);
        }
        $skipDuplicates = filter_var($request->input('skip_duplicates', 'false'), FILTER_VALIDATE_BOOLEAN);

        // ── Phase 2: import, one row at a time ────────────────────────────────
        $ctx = ['offices' => self::offices(), 'services' => self::services(), 'staff' => $this->staffIndex(), 'inventors' => $this->inventorIndex($client), 'user' => $request->user()];
        $imported = 0;
        $skipped  = 0;
        $errors   = [];
        $created  = [];

        foreach ($rows as $i => $row) {
            $line = $i + 2; // 1-based + header row
            if ($this->blank($row['uin_docket'] ?? null) && $this->blank($row['invention_title'] ?? null)) { $skipped++; continue; }

            if (isset($duplicates[$i]) && $skipDuplicates) { $skipped++; continue; }

            [$payload, $inventorIds, $problem] = $this->buildRow($row, $client, $ctx);
            // "Import anyway" on a duplicate UIN gets a fresh docket instead of the clashing one.
            if ($payload && isset($duplicates[$i]) && ! empty($payload['docket_number'])) {
                $payload['docket_number'] = null;
            }
            if ($problem) { $errors[] = "Row {$line}: {$problem} (row skipped)"; $skipped++; continue; }

            try {
                $project = DB::transaction(function () use ($payload, $inventorIds, $request, $line) {
                    $project = app(ProjectController::class)->createFromImport($payload);
                    if ($inventorIds) {
                        $project->syncInventors($inventorIds);
                    }
                    // Inventor of another nationality → foreign filing permission step before filing.
                    app(ForeignFilingPermission::class)->sync($project);
                    AuditLog::create([
                        'user_id' => $request->user()->id, 'action' => 'create', 'subject_type' => 'Project', 'subject_id' => $project->id,
                        'metadata' => ['project_name' => $project->project_name, 'project_code' => $project->project_code, 'source' => 'bulk_import', 'row' => $line],
                        'ip_address' => $request->ip(), 'user_agent' => $request->userAgent(),
                    ]);

                    return $project;
                });
                if ($project->hard_deadline) {
                    rescue(fn () => app(GoogleCalendarService::class)->syncProjectDeadline($project->fresh()));
                }
                $created[] = $project->docket_number;
                $imported++;
            } catch (ValidationException $ve) {
                $errors[] = "Row {$line}: " . (collect($ve->errors())->flatten()->first() ?? 'not valid') . ' (row skipped)';
                $skipped++;
            } catch (\Throwable $e) {
                report($e);
                $errors[] = "Row {$line}: could not be saved (row skipped). It is in the server log for the admin.";
                $skipped++;
            }
        }

        AuditLog::create([
            'user_id'      => $request->user()->id,
            'action'       => 'bulk_import_projects',
            'subject_type' => 'Client',
            'subject_id'   => $client->id,
            'metadata'     => ['imported' => $imported, 'skipped' => $skipped, 'failed_rows' => count($errors), 'client' => $client->company_name],
            'ip_address'   => $request->ip(),
            'user_agent'   => $request->userAgent(),
        ]);

        Cache::increment('dashboard_v');

        return response()->json([
            'imported' => $imported,
            'skipped'  => $skipped,
            'errors'   => $errors,
            'dockets'  => $created,
            'client'   => $client->company_name,
        ]);
    }

    private function blank($value): bool
    {
        return trim((string) ($value ?? '')) === '';
    }

    /**
     * One file row to the form's payload, or the reason it cannot be imported. Nothing is guessed: a value that is
     * not allowed is a problem on that row.
     *
     * @return array{0: ?array<string, mixed>, 1: array<int, int>, 2: ?string}  [payload, inventor ids, problem]
     */
    private function buildRow(array $row, Client $client, array $ctx): array
    {
        $text = fn (string $key) => trim((string) ($row[$key] ?? ''));
        $uin = strtoupper($text('uin_docket'));
        $title = $text('invention_title');
        $office = strtoupper($text('patent_office_code'));
        $service = strtoupper($text('service_code'));

        // A full UIN is client(4) + number(3) + office(2) + service(3): read what the sheet left blank from it.
        if (strlen($uin) >= 12) {
            $office = $office !== '' ? $office : strtoupper(substr($uin, 7, 2));
            $service = $service !== '' ? $service : strtoupper(substr($uin, 9, 5));
        }
        if ($uin === '' && ($office === '' || $service === '')) {
            return [null, [], 'Patent Office Code and Service Code are required when the UIN is blank'];
        }
        if ($office !== '' && ! array_key_exists($office, $ctx['offices'])) {
            return [null, [], "unknown Patent Office Code '{$office}' (see the Reference sheet)"];
        }
        if ($service !== '' && ! array_key_exists($service, $ctx['services'])) {
            return [null, [], "unknown Service Code '{$service}' (see the Reference sheet)"];
        }

        $caseType = $text('case_type') !== '' ? $this->pickStrict($text('case_type'), self::CASE_TYPES) : null;
        if ($text('case_type') !== '' && $caseType === null) return [null, [], "Case Type '{$text('case_type')}' is not one of: " . implode(', ', self::CASE_TYPES)];
        $urgency = $text('urgency') !== '' ? $this->pickStrict($text('urgency'), self::URGENCIES) : 'Normal';
        if ($urgency === null) return [null, [], "Urgency '{$text('urgency')}' must be one of: " . implode(', ', self::URGENCIES)];
        $status = $text('status') !== '' ? $this->pickStrict($text('status'), self::STATUSES) : 'Open';
        if ($status === null) return [null, [], "Status '{$text('status')}' must be one of: " . implode(', ', self::STATUSES)];
        $circle = strtoupper($text('circle'));
        if ($circle !== '' && ! in_array($circle, self::CIRCLES, true)) return [null, [], "Circle '{$circle}' must be A or B"];

        $dates = [];
        foreach (self::DATE_KEYS as $key) {
            $value = $this->parseDate($row[$key] ?? null);
            if ($value === false) return [null, [], self::COLUMNS[$key] . " '{$text($key)}' is not a date (use YYYY-MM-DD)"];
            $dates[$key] = $value;
        }

        // People: by name or login email; blank Partner / Client Manager = the person importing.
        $people = [];
        foreach (['partner' => 'assigned_partner_id', 'client_manager' => 'assigned_manager_id', 'secondary_manager' => 'secondary_manager_id', 'person_responsible' => 'patent_engineer_id'] as $col => $field) {
            if ($text($col) === '') { $people[$field] = in_array($col, ['partner', 'client_manager'], true) ? $ctx['user']->id : null; continue; }
            $found = $ctx['staff'][strtolower($text($col))] ?? null;
            if ($found === null) return [null, [], "no firm user named or with the email '{$text($col)}' ({$col})"];
            if ($found === false) return [null, [], "'{$text($col)}' matches more than one firm user; use the login email ({$col})"];
            $people[$field] = $found;
        }

        $inventorIds = [];
        foreach (array_filter(array_map('trim', preg_split('/[;|]/', $text('inventors')) ?: [])) as $token) {
            $found = $ctx['inventors'][strtolower($token)] ?? null;
            if (! $found) return [null, [], "no inventor named or with the email '{$token}' on this client"];
            $inventorIds[] = $found;
        }

        // Trademark block: only for TM service codes.
        $trademark = null;
        $hasMarkColumns = $text('mark_text') !== '' || $text('mark_type') !== '' || $text('nice_classes') !== '';
        if (TrademarkMatterService::isTrademarkCode($service)) {
            $markType = $text('mark_type') !== '' ? $this->pickStrict($text('mark_type'), TrademarkMatterService::markTypes()) : null;
            if ($text('mark_type') !== '' && $markType === null) return [null, [], "Mark Type '{$text('mark_type')}' must be one of: " . implode(', ', TrademarkMatterService::markTypes())];
            $classes = array_values(array_filter(array_map('trim', preg_split('/[,;\s]+/', $text('nice_classes')) ?: []), fn ($c) => $c !== ''));
            foreach ($classes as $c) {
                if (! ctype_digit($c)) return [null, [], "Nice Classes '{$text('nice_classes')}' must be numbers from 1 to 45 (e.g. 9, 42)"];
            }
            $trademark = ['mark_text' => $text('mark_text') ?: null, 'mark_type' => $markType, 'nice_classes' => array_map('intval', $classes)];
        } elseif ($hasMarkColumns) {
            return [null, [], 'Mark Text / Mark Type / Nice Classes are only for trademark service codes (TMF, TMC ...)'];
        }

        $payload = array_filter([
            'client_id'           => $client->id,
            'project_name'        => $title !== '' ? $title : $uin,
            'project_type'        => $caseType ? explode(' –', $caseType)[0] : 'Patent',
            'case_type'           => $caseType,
            'docket_number'       => $uin !== '' ? $uin : null,
            'patent_office_code'  => $office,
            'service_code'        => $service,
            'invention_title'     => $title ?: null,
            'application_number'  => $text('application_number') ?: null,
            'technology_field'    => $text('technology_field') ?: null,
            'urgency'             => $urgency,
            'status'              => $status,
            'circle'              => $circle ?: null,
            'notes'               => $text('notes') ?: null,
            'trademark'           => $trademark,
        ] + $dates + $people, fn ($v) => $v !== null);

        // The same rules as the New case form (a past hard deadline is fine here: these are existing cases).
        $form = StoreProjectRequest::create('/', 'POST', $payload);
        $rules = $form->rules();
        $rules['hard_deadline'] = 'nullable|date';
        $rules['project_code'] = 'nullable|string|max:100';
        $validator = Validator::make($payload, $rules, $form->messages());
        if ($validator->fails()) {
            return [null, [], (string) $validator->errors()->first()];
        }

        return [$payload, $inventorIds, null];
    }

    /** Firm users by lowercase name and email: id, false when a name matches several, absent when unknown. */
    private function staffIndex(): array
    {
        $index = [];
        foreach (User::where('status', 'Active')->whereIn('role', User::FIRM_STAFF_ROLES)->get(['id', 'name', 'email']) as $u) {
            $index[strtolower((string) $u->email)] = $u->id;
            $name = strtolower(trim((string) $u->name));
            $index[$name] = array_key_exists($name, $index) ? false : $u->id;
        }
        return $index;
    }

    /** This client's inventors by lowercase name and email. */
    private function inventorIndex(Client $client): array
    {
        $index = [];
        foreach (Inventor::where('client_id', $client->id)->get(['id', 'full_name', 'email']) as $inv) {
            if ($inv->email) $index[strtolower($inv->email)] = $inv->id;
            if ($inv->full_name) $index[strtolower(trim($inv->full_name))] = $inv->id;
        }
        return $index;
    }

    /**
     * Rows that repeat something already in the file or the system, keyed by row index.
     * With a UIN: the first 9 characters (client + number + office) identify the matter. Without one: the same client,
     * office, service and invention title.
     *
     * @return array<int, array{line: int, uin: string, reason: string}>
     */
    private function detectDuplicates(array $rows, Client $client): array
    {
        $found = [];
        $seen = [];
        foreach ($rows as $i => $row) {
            $uin = strtoupper(trim((string) ($row['uin_docket'] ?? '')));
            $title = trim((string) ($row['invention_title'] ?? ''));
            if ($uin === '' && $title === '') continue;
            $line = $i + 2;

            if ($uin !== '') {
                $key = strlen($uin) >= 9 ? substr($uin, 0, 9) : $uin;
                $label = $uin;
                $exists = fn () => Project::withTrashed()->where(function ($q) use ($uin, $key) {
                    $q->where('project_code', $uin)->orWhere('docket_number', $uin)
                        ->orWhere('docket_number', 'like', $key . '%')->orWhere('project_code', 'like', $key . '%');
                })->exists();
                $dbReason = 'already exists in the system (matched on the first 9 characters)';
            } else {
                $office = strtoupper(trim((string) ($row['patent_office_code'] ?? '')));
                $service = strtoupper(trim((string) ($row['service_code'] ?? '')));
                $key = $client->id . '|' . $office . '|' . $service . '|' . strtolower($title);
                $label = $title;
                $exists = fn () => Project::withTrashed()->where('client_id', $client->id)->whereRaw('lower(invention_title) = ?', [strtolower($title)])
                    ->when($office !== '', fn ($q) => $q->where('patent_office_code', $office))->when($service !== '', fn ($q) => $q->where('service_code', $service))->exists();
                $dbReason = 'a case with this title, office and service already exists for this client';
            }
            if (isset($seen[$key])) {
                $found[$i] = ['line' => $line, 'uin' => $label, 'reason' => "same matter as row {$seen[$key]} in this file"];
                continue;
            }
            $seen[$key] = $line;
            if ($exists()) {
                $found[$i] = ['line' => $line, 'uin' => $label, 'reason' => $dbReason];
            }
        }

        return $found;
    }

    /** Case-insensitive match of a value against an allowed list; null when it is not in it. */
    private function pickStrict(string $value, array $allowed): ?string
    {
        foreach ($allowed as $a) {
            if (strcasecmp($a, $value) === 0) return $a;
        }
        return null;
    }

    /** A date as Y-m-d, null when blank, false when it is not a date at all. */
    private function parseDate($value): string|false|null
    {
        $v = trim((string) ($value ?? ''));
        if ($v === '') return null;
        // Excel serial date (numeric)
        if (is_numeric($v) && (float) $v > 25000) {
            return \PhpOffice\PhpSpreadsheet\Shared\Date::excelToDateTimeObject((float) $v)->format('Y-m-d');
        }
        try {
            return Carbon::parse($v)->format('Y-m-d');
        } catch (\Throwable) {
            return false;
        }
    }

    private function parseUploadedFile(\Illuminate\Http\UploadedFile $file, ?string $sheetName = null): array
    {
        $ext = strtolower($file->getClientOriginalExtension());
        if (in_array($ext, ['xlsx', 'xls'])) {
            return $this->parseXlsx($file->getRealPath(), $sheetName);
        }
        return $this->parseCsv($file->getRealPath());
    }

    /** "UIN / Docket (blank = auto)" → uin_docket; "Filing Date (YYYY-MM-DD)" → filing_date; older names map to the current key. */
    private function headerToKey(string $h): string
    {
        $h = strtolower(trim(preg_replace('/\(.*?\)|\*/', '', ltrim($h, "\xEF\xBB\xBF"))));
        $h = trim((string) preg_replace('/[^a-z0-9]+/', '_', $h), '_');
        return self::ALIASES[$h] ?? $h;
    }

    private function parseXlsx(string $path, ?string $sheetName = null): array
    {
        $spreadsheet = \PhpOffice\PhpSpreadsheet\IOFactory::load($path);

        // If caller specified a sheet by name, use it directly.
        if ($sheetName && $spreadsheet->getSheetByName($sheetName)) {
            $sheet = $spreadsheet->getSheetByName($sheetName);
        } else {
            // Auto-pick: prefer "Cases", then the non-system sheet with the most data rows.
            $best = $spreadsheet->getSheetByName('Cases');
            if (!$best || $best->getHighestDataRow() <= 1) {
                $bestCount = 0;
                foreach ($spreadsheet->getAllSheets() as $s) {
                    if (in_array(strtolower($s->getTitle()), self::SYSTEM_SHEETS, true)) continue;
                    $count = $s->getHighestDataRow();
                    if ($count > $bestCount) { $bestCount = $count; $best = $s; }
                }
            }
            $sheet = $best ?? $spreadsheet->getSheet(0);
        }
        $raw = $sheet->toArray(null, true, true, false);
        if (empty($raw)) return [];

        $headers = array_map(fn ($h) => $this->headerToKey((string) ($h ?? '')), $raw[0]);
        $result = [];
        for ($i = 1; $i < count($raw); $i++) {
            $row = array_slice($raw[$i], 0, count($headers));
            while (count($row) < count($headers)) $row[] = null;
            $assoc = array_combine($headers, $row);
            unset($assoc['']);
            $result[] = $assoc;
        }
        return $result;
    }

    /** CSV: a row shorter than the header is padded (not dropped); a completely empty line is skipped. */
    private function parseCsv(string $path): array
    {
        $rows = [];
        $headers = null;
        if (($handle = fopen($path, 'r')) !== false) {
            while (($line = fgetcsv($handle, 0, ',', '"', '')) !== false) {
                if ($line === [null]) continue;   // an empty line
                if ($headers === null) {
                    $headers = array_map(fn ($h) => $this->headerToKey((string) ($h ?? '')), $line);
                    continue;
                }
                $line = array_slice(array_pad($line, count($headers), null), 0, count($headers));
                $assoc = array_combine($headers, $line);
                unset($assoc['']);
                $rows[] = $assoc;
            }
            fclose($handle);
        }
        return $rows;
    }
}
