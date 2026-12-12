<?php

namespace App\Http\Controllers;

use App\Models\PatentInvoiceIn;
use App\Services\FinanceFigures;
use App\Services\UsdInvoiceImporter;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Storage;
use Illuminate\Support\Str;
use Illuminate\Validation\ValidationException;
use PhpOffice\PhpSpreadsheet\Spreadsheet;
use PhpOffice\PhpSpreadsheet\Writer\Xlsx;
use Symfony\Component\HttpFoundation\StreamedResponse;

/**
 * Financial Suite → USD Accounts: load the InvoiceTrak USD sheets (preview first, nothing written), and export the USD register
 * in the same column layout as the Form sheet so an export can be loaded again. Super admin, partner and finance only.
 */
class UsdInvoiceImportController extends Controller
{
    private const ROLES = ['super_admin', 'partner', 'finance'];

    private const DISK = 'local';

    public function __construct(private readonly UsdInvoiceImporter $importer) {}

    public function preview(Request $request): JsonResponse
    {
        $this->allow($request);
        $request->validate(['file' => 'required|file|max:20480|mimes:csv,txt,xlsx']);
        $file = $request->file('file');
        $token = (string) Str::uuid();
        $ext = strtolower($file->getClientOriginalExtension() ?: 'csv');
        $path = $file->storeAs('usd-imports', $token.'.'.$ext, self::DISK);
        try {
            $report = $this->importer->run(Storage::disk(self::DISK)->path($path), $ext, true);
        } catch (\RuntimeException $e) {
            Storage::disk(self::DISK)->delete($path);
            throw ValidationException::withMessages(['file' => $e->getMessage()]);
        }
        Cache::put("usd-import:{$token}", ['user' => $request->user()->id, 'path' => $path, 'ext' => $ext, 'name' => $file->getClientOriginalName()], now()->addMinutes(30));

        return response()->json(['token' => $token, 'file' => $file->getClientOriginalName(), 'report' => $report]);
    }

    public function import(Request $request): JsonResponse
    {
        $this->allow($request);
        $token = $request->validate(['token' => 'required|uuid'])['token'];
        $batch = Cache::pull("usd-import:{$token}");
        if (! $batch || (int) $batch['user'] !== (int) $request->user()->id) {
            throw ValidationException::withMessages(['token' => 'This preview has expired. Upload the file again.']);
        }
        $report = $this->importer->run(Storage::disk(self::DISK)->path($batch['path']), $batch['ext'], false, $request->user(), $batch['name'], $request->ip(), $request->userAgent());
        Storage::disk(self::DISK)->delete($batch['path']);

        return response()->json(['file' => $batch['name'], 'report' => $report]);
    }

    /** The Form sheet's header row and one example line. */
    public function template(Request $request): StreamedResponse
    {
        $this->allow($request);
        $example = array_fill_keys(UsdInvoiceImporter::FORM_COLUMNS, '');
        $example = array_merge($example, ['Sent/Pending' => 'Sent', 'Invoice No' => '616Y001EP70E', 'ClientCode' => '616Y', 'Invention No' => '001', 'Invoice Date' => '21-Jan-2026',
            'Patent office (WIPO Code)' => 'EP', 'Main services code' => '70E', 'POFee' => '100', 'Servicefee (Value in $)' => '900', 'Expenses' => '0', 'Payment terms' => 'Due on sight']);

        return $this->csv('usd-invoice-form-template.csv', UsdInvoiceImporter::FORM_COLUMNS, [array_values($example)]);
    }

    /** The USD register (invoices, all statuses) in the Form layout plus status, balance and rate columns. Honours the register filters. */
    public function export(Request $request)
    {
        $this->allow($request);
        $f = $request->validate(['format' => 'nullable|in:csv,xlsx', 'search' => 'nullable|string', 'status' => 'nullable|string', 'client_id' => 'nullable|integer', 'from' => 'nullable|date', 'to' => 'nullable|date']);
        $q = PatentInvoiceIn::query()->where('type', 'invoice')->whereNotNull('currency')->where('currency', '!=', 'INR')->with(['client:id,client_code', 'enteredBy:id,name', 'clientManager:id,name'])
            ->orderBy('invoice_date')->orderBy('id');
        FinanceFigures::applyRegisterFilters($q, $f);
        $header = array_merge(UsdInvoiceImporter::FORM_COLUMNS, ['Status', 'Payment status', 'Balance due', 'Exchange rate', 'Rate date', 'INR equivalent']);
        $rows = [];
        $n = 0;
        foreach ($q->lazyById(500) as $r) {
            $n++;
            $status = $r->status === 'Cancelled' ? 'cancel' : ($r->status === 'Sent' ? 'Sent' : 'hold');
            $rows[] = [$n, $status, '', $r->invoice_uin, $r->created_at?->format('n/j/Y H:i:s'), $r->client?->client_code ?? $r->client_code_prefix, $r->enteredBy?->name, $r->invention_number, $r->invoice_date?->format('j-M-Y'),
                $r->client_reference, $r->patent_office_code, $r->first_inventor_name, $r->invention_title, $r->patent_office_application_number, $r->service_code, $r->service_code_2, $r->service_code_3,
                $r->additional_information, $r->state_of_supply, $r->client_name, $r->patent_office_fees, $r->service_fees, $r->other_expenses, $r->remarks, $r->circle, $r->clientManager?->name,
                $r->payment_terms ?: ($r->due_date && $r->invoice_date && $r->due_date->gt($r->invoice_date) ? $r->invoice_date->diffInDays($r->due_date).' days' : 'Due on sight'), $r->discount_amount,
                $r->currency === 'USD' ? '' : $r->currency, $r->status, $r->payment_status, $r->balance_due, $r->exchange_rate, $r->rate_date?->toDateString(), $r->total_bcy];
        }
        $name = 'usd-invoices-'.now()->format('Ymd');
        if (($f['format'] ?? 'csv') === 'xlsx') {
            return response()->streamDownload(function () use ($header, $rows) {
                $book = new Spreadsheet();
                $book->getActiveSheet()->fromArray(array_merge([$header], $rows), null, 'A1', true);
                (new Xlsx($book))->save('php://output');
            }, $name.'.xlsx', ['Content-Type' => 'application/vnd.openxmlformats-officedocument.spreadsheetml.sheet']);
        }

        return $this->csv($name.'.csv', $header, $rows);
    }

    private function csv(string $name, array $header, array $rows): StreamedResponse
    {
        return response()->streamDownload(function () use ($header, $rows) {
            $out = fopen('php://output', 'wb');
            fwrite($out, "\xEF\xBB\xBF");
            fputcsv($out, $header, ',', '"', '');
            foreach ($rows as $row) {
                fputcsv($out, array_map(fn ($v) => is_string($v) && preg_match('/^[=+\-@]/', $v) ? "'".$v : $v, $row), ',', '"', '');
            }
            fclose($out);
        }, $name, ['Content-Type' => 'text/csv; charset=UTF-8']);
    }

    private function allow(Request $request): void
    {
        abort_unless(in_array($request->user()->role, self::ROLES, true), 403, 'Only super admin, partner or finance can import or export USD invoices.');
    }
}
