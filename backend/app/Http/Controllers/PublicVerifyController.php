<?php

namespace App\Http\Controllers;

use App\Services\DocumentVerifier;
use App\Services\IssuedFileRegistry;
use App\Services\Letterhead;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;

/**
 * The public page behind the link printed on every signed report and payslip. No login, and it only ever
 * says: genuine or not, the kind of document, the company and when it was signed (see DocumentVerifier).
 * The file check receives just a SHA-256 computed in the visitor's browser, never the file.
 */
class PublicVerifyController extends Controller
{
    public function __construct(private readonly DocumentVerifier $verifier, private readonly IssuedFileRegistry $files) {}

    public function show(string $code)
    {
        $letterhead = app(Letterhead::class)->get();

        return response()->view('verify', [
            'result' => $this->verifier->check($code),
            'code' => strtoupper(substr(preg_replace('/[^A-Za-z0-9]/', '', $code), 0, 32)),
            'company' => $letterhead['company_name'], 'web' => $letterhead['web'], 'logo' => $letterhead['logo_data_uri'],
        ])->withHeaders(['Cache-Control' => 'no-store', 'X-Robots-Tag' => 'noindex, nofollow', 'Referrer-Policy' => 'no-referrer']);
    }

    /** Is this file (by SHA-256) exactly a copy we issued for this document? */
    public function file(Request $request, string $code): JsonResponse
    {
        $request->validate(['sha256' => ['required', 'regex:/^[A-Fa-f0-9]{64}$/']]);
        $signature = $this->verifier->find($code);
        // Same answer whether the code is unknown or the file is simply not ours.
        $match = $signature !== null && $this->verifier->check($code)['valid'] && $this->files->matches($signature, (string) $request->input('sha256'));

        return response()->json(['match' => $match])->withHeaders(['Cache-Control' => 'no-store']);
    }
}
