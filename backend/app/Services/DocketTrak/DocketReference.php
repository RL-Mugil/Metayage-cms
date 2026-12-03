<?php

namespace App\Services\DocketTrak;

use Carbon\Carbon;

/** Pure helpers: DocketTrak reference numbers, office names, application numbers and dates. */
class DocketReference
{
    /** Office tokens that differ from the portal's codes. */
    private const TOKEN_OFFICE = ['UK' => 'GB', 'UPC' => 'UP', 'EPO' => 'EP', 'EU' => 'EP', 'PCT' => 'WO', 'WIPO' => 'WO'];

    private const OFFICES = [
        'IN', 'US', 'GB', 'AU', 'SG', 'JP', 'CA', 'CN', 'DE', 'FI', 'ZA', 'KR', 'FR', 'ES', 'HK', 'AE', 'NL', 'IL', 'ID', 'NZ', 'RU', 'EA',
        'LA', 'CH', 'KP', 'KW', 'SA', 'DZ', 'IS', 'KH', 'BR', 'VN', 'WO', 'EP', 'UP', 'IT', 'SE', 'MY', 'TH', 'MX', 'TR', 'EG',
    ];

    private const COUNTRY_OFFICE = [
        'india' => 'IN', 'united states' => 'US', 'usa' => 'US', 'pct' => 'WO', 'wipo' => 'WO', 'epo' => 'EP', 'european patent office' => 'EP',
        'united kingdom' => 'GB', 'uk' => 'GB', 'australia' => 'AU', 'singapore' => 'SG', 'japan' => 'JP', 'canada' => 'CA', 'china' => 'CN',
        'germany' => 'DE', 'finland' => 'FI', 'south africa' => 'ZA', 'korea - south' => 'KR', 'korea south' => 'KR', 'south korea' => 'KR',
        'france' => 'FR', 'spain' => 'ES', 'hong kong' => 'HK', 'uae' => 'AE', 'united arab emirates' => 'AE', 'netherlands' => 'NL', 'israel' => 'IL',
        'indonesia' => 'ID', 'new zealand' => 'NZ', 'russia' => 'RU', 'eapo' => 'EA', 'eurasian patent office' => 'EA', 'laos' => 'LA',
        'switzerland' => 'CH', 'kuwait' => 'KW', 'saudi arabia' => 'SA', 'algeria' => 'DZ', 'vietnam' => 'VN', 'unitary patent' => 'UP', 'up' => 'UP',
    ];

    /** "Algeria" -> DZ; a two-letter code is returned as is; unknown -> ''. */
    public static function officeFromCountry(string $country): string
    {
        $c = trim($country);
        if (strlen($c) === 2 && ctype_upper($c)) {
            return $c;
        }

        return self::COUNTRY_OFFICE[strtolower($c)] ?? '';
    }

    /**
     * @return array{client_code:?string,seq:?string,office:?string,divisional:bool}
     * "940M001 AU", "940M003US", "940M002 AU DIV", "940M003 UPC", "MY940002 CN", "940M001 US NAP", "940M005 INP".
     */
    public static function parse(string $raw): array
    {
        $s = strtoupper(trim((string) preg_replace('/\([^)]*\)/', '', $raw)));
        $s = trim((string) preg_replace('/[\s_]+/', ' ', $s));
        $parts = $s === '' ? [''] : explode(' ', $s);
        $base = $parts[0];
        $tokens = array_slice($parts, 1);
        $client = null;
        $seq = null;
        $embedded = '';
        if (preg_match('/^MY(\d{3})(\d{3})([A-Z]{2,3})?$/', $base, $m)) {
            $seq = $m[2];
            $embedded = $m[3] ?? '';
        } elseif (preg_match('/^([A-Z0-9]{3}[A-Z])(\d{3})([A-Z]{2,6})?$/', $base, $m)) {
            $client = $m[1];
            $seq = $m[2];
            $embedded = $m[3] ?? '';
        }
        $office = null;
        $divisional = str_contains($embedded, 'DIV');
        foreach (array_merge($embedded !== '' ? [$embedded] : [], $tokens) as $tok) {
            if (preg_match('/^(DIV|D\d)$/', $tok)) {
                $divisional = true;
                continue;
            }
            if ($office === null) {
                $office = self::tokenOffice($tok);
            }
        }

        return ['client_code' => $client, 'seq' => $seq, 'office' => $office, 'divisional' => $divisional];
    }

    private static function tokenOffice(string $tok): ?string
    {
        if (isset(self::TOKEN_OFFICE[$tok])) {
            return self::TOKEN_OFFICE[$tok];
        }
        if (in_array($tok, self::OFFICES, true)) {
            return $tok;
        }
        // "INP" (India, provisional) / "USP": an office followed by a one-letter service
        if (strlen($tok) === 3 && in_array(substr($tok, 0, 2), ['IN', 'US'], true)) {
            return substr($tok, 0, 2);
        }

        return null;
    }

    /** Application numbers compared as one string: "3,245,556", "202280073976.4" (check digit), "EP22800839.7", "18/707,147". */
    public static function normalizeApplicationNumber(?string $raw): string
    {
        $s = strtoupper(trim((string) $raw));
        if ($s === '') {
            return '';
        }
        if (preg_match('/^(.*\d)\.\d$/', $s, $m) && strlen(preg_replace('/\D/', '', $m[1])) >= 8) {
            $s = $m[1];
        }
        $s = (string) preg_replace('/[^A-Z0-9]/', '', $s);

        return (string) preg_replace('/^EP(?=\d)/', '', $s);
    }

    /** Excel serial, "MM/DD/YYYY", "YYYY-MM-DD" or a DateTime-like value -> "Y-m-d" (null when it is not a date). */
    public static function date(mixed $value): ?string
    {
        if ($value instanceof \DateTimeInterface) {
            return Carbon::instance($value)->toDateString();
        }
        $v = trim((string) $value);
        if ($v === '') {
            return null;
        }
        if (preg_match('/^\d{5}(\.\d+)?$/', $v) && (float) $v > 20000 && (float) $v < 80000) {
            return Carbon::create(1899, 12, 30, 0, 0, 0)->addDays((int) floor((float) $v))->toDateString();
        }
        if (preg_match('#^(\d{1,2})/(\d{1,2})/(\d{4})$#', $v, $m)) {
            return checkdate((int) $m[1], (int) $m[2], (int) $m[3]) ? sprintf('%04d-%02d-%02d', $m[3], $m[1], $m[2]) : null;
        }
        if (preg_match('/^\d{4}-\d{2}-\d{2}/', $v)) {
            return substr($v, 0, 10);
        }

        return null;
    }
}
