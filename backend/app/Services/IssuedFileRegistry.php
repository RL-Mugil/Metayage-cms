<?php

namespace App\Services;

use App\Models\InternalDocumentSignature;
use App\Models\IssuedDocumentFile;
use Symfony\Component\HttpFoundation\Response;
use Symfony\Component\HttpFoundation\StreamedResponse;

/**
 * Remembers the SHA-256 of every signed file we issue, so the public verify page can answer "is this file
 * exactly one of ours?". Only the fingerprint is kept, never the file.
 */
class IssuedFileRegistry
{
    /** Newest fingerprints kept per signed document (each download of a PDF/Excel differs in its timestamps). */
    public const KEEP = 50;

    public function record(?InternalDocumentSignature $signature, string $format, string $bytes): void
    {
        if (! $signature || $bytes === '') {
            return;
        }
        IssuedDocumentFile::firstOrCreate(['internal_document_signature_id' => $signature->id, 'sha256' => hash('sha256', $bytes)], ['format' => $format]);
        $stale = IssuedDocumentFile::where('internal_document_signature_id', $signature->id)->orderByDesc('id')->skip(self::KEEP)->take(1000)->pluck('id');
        if ($stale->isNotEmpty()) {
            IssuedDocumentFile::whereIn('id', $stale)->delete();
        }
    }

    /**
     * Fingerprint the bytes a download response carries, and return the response to send (a streamed CSV is
     * captured and replayed as a streamed response with the same headers).
     */
    public function capture(Response $response, ?InternalDocumentSignature $signature, string $format): Response
    {
        if (! $signature) {
            return $response;
        }
        if ($response instanceof StreamedResponse) {
            $callback = $response->getCallback();
            ob_start();
            $callback();
            $bytes = (string) ob_get_clean();
            $this->record($signature, $format, $bytes);
            // Still a streamed download (same headers), now replaying the captured bytes.
            $replay = new StreamedResponse(function () use ($bytes) {
                echo $bytes;
            }, $response->getStatusCode());
            $replay->headers->replace($response->headers->all());

            return $replay;
        }
        $content = $response->getContent();
        if (is_string($content)) {
            $this->record($signature, $format, $content);
        }

        return $response;
    }

    /** Is this SHA-256 one of the files issued for the signature? */
    public function matches(InternalDocumentSignature $signature, string $sha256): bool
    {
        return IssuedDocumentFile::where('internal_document_signature_id', $signature->id)->where('sha256', strtolower($sha256))->exists();
    }
}
