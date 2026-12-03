<?php

namespace App\Services\DocketTrak;

/**
 * Reads what a DocketTrak event name and a PTO status text mean. Classified once and shown in the preview,
 * so nothing is guessed: an event the rules do not recognise is reported as "unmapped" and never applied.
 *
 *   internal_target : "... desired", the firm's own earlier target, kept as a note only
 *   deadline        : "... Actual", "due", "Form 27 due", "To file ...": a legal due date
 *   annuity         : "5th Annuity due", "4th Maintenance fee", "5th Year Renewal due"
 *   rule_window     : US maintenance fee window / due / grace dates (the portal computes these by rule)
 *   occurrence      : something that happened (Notice of Allowance, Intent to Grant, Power of Attorney ...)
 *   unmapped        : not recognised
 */
class DocketTrakEvents
{
    /** @return array{kind:string,class:string,annuity_no:?int,title:string,maintenance:?int} */
    public static function classify(string $name): array
    {
        $n = trim((string) preg_replace('/\s+/', ' ', $name));
        $l = strtolower($n);
        $title = trim((string) preg_replace('/\s*[-–]?\s*\b(actual|desired)\b\s*$/i', '', $n));
        $out = ['kind' => 'unmapped', 'class' => self::eventClass($l), 'annuity_no' => null, 'title' => $title !== '' ? $title : $n, 'maintenance' => null];

        if (preg_match('/\b(\d+(?:\s*1\/2)?)\s*year maintenance fee (window open|due|grace period)/i', $n, $m)) {
            $out['kind'] = 'rule_window';
            $out['maintenance'] = (int) $m[1];

            return $out;
        }
        if (preg_match('/\bdesired\b/i', $n)) {
            $out['kind'] = 'internal_target';

            return $out;
        }
        if (preg_match('/\b(\d+)(?:st|nd|rd|th)?\s*(?:year\s*)?(annuity|annuities|maintenance fee|maintance fee|mf\b|renewal)/i', $n, $m)
            && ! preg_match('/\band\b|,|\bto\b/i', $n)) {
            $out['kind'] = 'annuity';
            $out['class'] = 'annuity';
            $out['annuity_no'] = (int) $m[1];

            return $out;
        }
        if (preg_match('/annuit|renewal|maintenance fee|maintance fee/i', $n)) {
            $out['class'] = 'annuity';

            return $out; // a combined entry ("2nd annuity and 3rd annuity fee"): history, not a due date
        }
        if (preg_match('/\bform 27\b/i', $n)) {
            $out['kind'] = preg_match('/\bdue\b/i', $n) ? 'deadline' : 'rule_window';
            $out['class'] = 'form27';

            return $out;
        }
        if (preg_match('/^(intent to grant|notice of allowance|unitary effect|power of attorney)$/i', $n)) {
            $out['kind'] = 'occurrence';

            return $out;
        }
        if (preg_match('/\bactual\b|\bdue\b|\bdeadline\b|^to (file|pay|submit|prepare)\b/i', $n)) {
            $out['kind'] = 'deadline';
        }

        return $out;
    }

    /** Groups events so a DocketTrak date can be compared with a portal deadline of the same kind. */
    public static function eventClass(string $lower): string
    {
        return match (true) {
            (bool) preg_match('/form 27/', $lower) => 'form27',
            (bool) preg_match('/request(ing)?( for)? (substantive )?examination|substantive examination request|examination fee/', $lower) => 'request_examination',
            (bool) preg_match('/grant fee|issue fee/', $lower) => 'grant_fee',
            (bool) preg_match('/divisional/', $lower) => 'divisional',
            (bool) preg_match('/translation/', $lower) => 'translation',
            (bool) preg_match('/examination report|office action|communication pursuant|article 94|rule 161|response to|final response|non.?final/', $lower) => 'office_action',
            default => 'other',
        };
    }

    /** "6th annuity fee paid", "1st-6th annuities paid", "RNF paid upto 20th Year", "3rd MF paid" -> the year paid through. */
    public static function paidThrough(string $status): ?int
    {
        $s = strtolower($status);
        $best = null;
        if (preg_match_all('/paid\s*up\s*to\s*(\d+)(?:st|nd|rd|th)?\s*year/', $s, $m)) {
            $best = max($best ?? 0, ...array_map('intval', $m[1]));
        }
        if (preg_match_all('/(\d+)(?:st|nd|rd|th)?\s*(?:-|to)\s*(\d+)(?:st|nd|rd|th)?\s*annuit\w*\s*paid/', $s, $m)) {
            $best = max($best ?? 0, ...array_map('intval', $m[2]));
        }
        if (preg_match_all('/(\d+)(?:st|nd|rd|th)\s*(?:annuity|annuities|annuity fee|maintenance fee|mf|renewal(?: fee)?)\s*(?:fee\s*)?paid/', $s, $m)) {
            $best = max($best ?? 0, ...array_map('intval', $m[1]));
        }

        return $best ?: null;
    }

    /** What the PTO status says about the case itself. */
    public static function statusFlags(string $status, string $patentNumber = ''): array
    {
        $s = strtolower($status);
        $notHandling = (bool) preg_match('/not handling|not interested|will take care|client will take|don\'t want|not want to pursue/', $s);
        $abandoned = (bool) preg_match('/abandon|lapsed|closed/', $s);
        $granted = ($patentNumber !== '' || (bool) preg_match('/\bgranted\b|patented|\bregistered\b/', $s)) && ! $notHandling && ! $abandoned;

        return ['granted' => $granted, 'close' => $notHandling || $abandoned, 'examined' => (bool) preg_match('/examination|office action|search report/', $s)];
    }
}
