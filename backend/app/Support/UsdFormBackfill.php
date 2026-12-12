<?php

namespace App\Support;

use App\Models\PatentInvoiceIn;
use App\Models\User;

/**
 * Rows imported from the USD sheets before the form fields had columns kept "Entered by / Circle / Client manager / Payment terms"
 * as text inside Remarks and "Service codes: A, B, C" inside Additional information. This moves what it can recognise into the
 * real columns and removes the matched text. A name that matches no one is left where it was. Safe to run again.
 */
class UsdFormBackfill
{
    /** @return int rows changed */
    public static function run(): int
    {
        $staff = User::whereIn('role', User::FIRM_STAFF_ROLES)->get(['id', 'name']);
        $changed = 0;
        PatentInvoiceIn::where('source', 'usd_import')->where(function ($q) {
            $q->where('remarks', 'like', '%Entered by:%')->orWhere('remarks', 'like', '%Circle:%')->orWhere('remarks', 'like', '%Client manager:%')
                ->orWhere('remarks', 'like', '%Payment terms:%')->orWhere('additional_information', 'like', 'Service codes:%');
        })->orderBy('id')->chunkById(200, function ($rows) use ($staff, &$changed) {
            foreach ($rows as $row) {
                $set = [];
                $kept = [];
                foreach (explode(' | ', (string) $row->remarks) as $part) {
                    if (! preg_match('/^(Entered by|Circle|Client manager|Payment terms):\s*(.+)$/i', trim($part), $m)) {
                        $kept[] = $part;

                        continue;
                    }
                    $value = trim($m[2]);
                    switch (strtolower($m[1])) {
                        case 'entered by':
                            $id = self::person($staff, $value);
                            $id ? $set['entered_by_id'] = $id : $kept[] = $part;
                            break;
                        case 'client manager':
                            $id = self::person($staff, $value);
                            $id ? $set['client_manager_id'] = $id : $kept[] = $part;
                            break;
                        case 'circle':
                            $set['circle'] = self::circle($value);
                            break;
                        default:
                            $set['payment_terms'] = mb_substr($value, 0, 120);
                    }
                }
                if ($set !== []) {
                    $set['remarks'] = implode(' | ', $kept) ?: null;
                }
                if (preg_match('/^Service codes:\s*([^|]+?)(?:\s*\|\s*(.*))?$/', (string) $row->additional_information, $m)) {
                    $codes = array_values(array_filter(array_map('trim', explode(',', $m[1]))));
                    $set['service_code_2'] = $codes[1] ?? null;
                    $set['service_code_3'] = $codes[2] ?? null;
                    $set['additional_information'] = ($m[2] ?? '') !== '' ? $m[2] : null;
                }
                if ($set !== []) {
                    PatentInvoiceIn::whereKey($row->id)->update($set);
                    $changed++;
                }
            }
        });

        return $changed;
    }

    /** "A" or "B" stay; anything else is "Others". */
    public static function circle(?string $value): ?string
    {
        $v = strtoupper(trim((string) $value));

        return $v === '' ? null : (in_array($v, ['A', 'B'], true) ? $v : 'O');
    }

    /** A staff member by full name (any case), else by a first name or fragment that fits exactly one person. */
    public static function person($staff, ?string $name): ?int
    {
        $n = mb_strtolower(trim((string) $name));
        if ($n === '') {
            return null;
        }
        $exact = $staff->first(fn ($u) => mb_strtolower($u->name) === $n);
        if ($exact) {
            return $exact->id;
        }
        $near = $staff->filter(fn ($u) => str_starts_with(mb_strtolower($u->name), $n.' ') || str_contains(' '.mb_strtolower($u->name).' ', ' '.$n.' '));

        return $near->count() === 1 ? $near->first()->id : null;
    }
}
