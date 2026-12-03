<?php

namespace App\Services\DocketTrak;

/** Combines the records of every uploaded file into one record per reference number and country. */
class DocketTrakMerger
{
    private const FIELDS = ['client', 'title', 'application_number', 'patent_number', 'pto_status', 'pto_status_date', 'priority_date', 'attorney', 'circle', 'comments'];

    /**
     * @param array<int,array<string,mixed>> $records records from all files
     * @return array{records:array<int,array<string,mixed>>,conflicts:array<int,string>}
     */
    public function merge(array $records): array
    {
        $merged = [];
        $conflicts = [];
        foreach ($records as $r) {
            $key = $this->key($r);
            if (! isset($merged[$key])) {
                $merged[$key] = ['reference' => $r['reference'], 'country' => $r['country'], 'files' => [], 'events' => []];
                foreach (self::FIELDS as $f) {
                    $merged[$key][$f] = '';
                }
            }
            $m = &$merged[$key];
            if (($r['file'] ?? '') !== '' && ! in_array($r['file'], $m['files'], true)) {
                $m['files'][] = $r['file'];
            }
            foreach (self::FIELDS as $f) {
                $v = trim((string) ($r[$f] ?? ''));
                if ($v === '') {
                    continue;
                }
                if ($m[$f] === '') {
                    $m[$f] = $v;
                } elseif (strcasecmp($m[$f], $v) !== 0 && ! in_array($f, ['title', 'circle'], true)) {
                    $conflicts[] = "{$r['reference']} ({$r['country']}): {$f} differs between files: '{$m[$f]}' and '{$v}'.";
                }
            }
            foreach ($r['events'] ?? [] as $e) {
                $m['events'][strtolower($e['name']).'|'.$e['date']] = $e;
            }
            unset($m);
        }
        foreach ($merged as &$m) {
            $m['events'] = array_values($m['events']);
            usort($m['events'], fn ($a, $b) => [$a['date'], $a['name']] <=> [$b['date'], $b['name']]);
        }

        return ['records' => array_values($merged), 'conflicts' => array_values(array_unique($conflicts))];
    }

    private function key(array $r): string
    {
        return strtoupper(trim((string) preg_replace('/\s+/', ' ', $r['reference']))).'|'.strtoupper(trim((string) $r['country']));
    }
}
