<?php

namespace App\Services;

use App\Models\InternalDocumentSignature;
use App\Models\Payslip;
use App\Models\ReportExport;
use App\Services\Payroll\PayslipSigner;
use App\Services\Reports\ReportSigner;

/**
 * Checks a signed document by its verification code and returns ONLY what a stranger may see: whether it is
 * intact, what kind of document it is, and when it was signed. Used by the public verify page, so nothing
 * about people, amounts, filters or row counts can leak through it by accident.
 *
 * "Valid" means the record we hold (report snapshot, payslip figures, statement) still matches the fingerprint
 * and HMAC signature made when it was signed. Whether a particular file is one we issued is a separate check
 * (IssuedFileRegistry).
 */
class DocumentVerifier
{
    public function __construct(
        private readonly InternalDocumentSignatureService $signatures,
        private readonly ReportSigner $reports,
        private readonly PayslipSigner $payslips,
    ) {}

    public const KINDS = [
        ReportSigner::DOCUMENT_TYPE => 'Report',
        PayslipSigner::DOCUMENT_TYPE => 'Payslip',
        PayslipSigner::STATEMENT_TYPE => 'Payslip statement',
    ];

    public function find(string $code): ?InternalDocumentSignature
    {
        $code = strtoupper(trim($code));
        if (! preg_match('/^[A-Z0-9]{8,32}$/', $code)) {
            return null;
        }

        return InternalDocumentSignature::whereIn('document_type', array_keys(self::KINDS))->where('verification_code', $code)->first();
    }

    /** @return array{valid: bool, kind: string, signed_at: string}|null */
    public function check(string $code): ?array
    {
        $signature = $this->find($code);
        if (! $signature) {
            return null;
        }

        return [
            'valid' => $this->intact($signature),
            'kind' => self::KINDS[$signature->document_type],
            'signed_at' => $signature->signed_at?->timezone('Asia/Kolkata')->format('d M Y, h:i A').' IST',
        ];
    }

    private function intact(InternalDocumentSignature $signature): bool
    {
        if ($signature->document_type === ReportSigner::DOCUMENT_TYPE) {
            $export = ReportExport::find($signature->document_id);

            return $export !== null && $this->signatures->verify($signature, $this->reports->fingerprint($export, (array) $export->snapshot));
        }
        if ($signature->document_type === PayslipSigner::DOCUMENT_TYPE) {
            $slip = Payslip::with('components', 'run:id,period')->find($signature->document_id);

            return $slip !== null && $this->payslips->verify($signature, $this->payslips->fingerprint($slip));
        }

        // Payslip statement: its own snapshot, and every payslip in it must still be validly signed with the same code.
        $export = ReportExport::find($signature->document_id);
        $snapshot = (array) ($export?->snapshot ?? []);
        $valid = $export !== null && $this->payslips->verify($signature, $this->signatures->fingerprint(PayslipSigner::STATEMENT_TYPE, $export->id, $snapshot));
        foreach ($snapshot['slips'] ?? [] as $row) {
            $slip = Payslip::with('components', 'run:id,period')->find($row['id']);
            $valid = $valid && $slip && $this->payslips->isSigned($slip) && $this->payslips->signatureFor($slip)?->verification_code === $row['code'];
        }

        return $valid;
    }
}
