<?php

namespace App\Support;

/**
 * Plain-language meaning of a service code, for people who are not IP professionals.
 *
 * A docket / UIN such as 269M139INPRV or 940M002NZRNF620 is {client}{seq}{office}{service}[counter];
 * clients should see *what the service is and why it is being done*, not the code. Each entry is
 *   label : what the service is called, in everyday words
 *   what  : one sentence on what it actually is
 *   why   : one sentence on why it matters to the client
 * Wording is deliberately general (no statutory periods or fees) so it stays true across offices.
 * Codes with no entry here fall back to the label in config/project_import_codes.php.
 */
class ServiceExplainer
{
    /** @var array<string, array{label: string, what: string, why: string}> */
    public const MAP = [
        // Search, drafting and filing
        'PAS' => ['label' => 'Prior art (novelty) search', 'what' => 'A search of existing patents and publications to see whether your idea is new.',
            'why' => 'It shows how likely the invention is to be patented before you spend on drafting and filing.'],
        'PRS' => ['label' => 'Patentability search', 'what' => 'A search of existing patents and publications to see whether your idea can be patented.',
            'why' => 'It shows how likely the invention is to be patented before you spend on drafting and filing.'],
        'PTS' => ['label' => 'Patentability search', 'what' => 'A search of existing patents and publications to see whether your idea can be patented.',
            'why' => 'It shows how likely the invention is to be patented before you spend on drafting and filing.'],
        'FTO' => ['label' => 'Freedom-to-operate search', 'what' => 'A check of whether making or selling your product could infringe someone else\'s patent.',
            'why' => 'It helps you avoid legal risk before you launch.'],
        'PRV' => ['label' => 'Provisional patent application', 'what' => 'A first, simpler filing that records your invention and fixes your filing date.',
            'why' => 'It puts your invention on record early and gives you time to finish and file the complete application.'],
        'PRD' => ['label' => 'Provisional patent application (US)', 'what' => 'A first, simpler US filing that records your invention and fixes your filing date.',
            'why' => 'It puts your invention on record early and gives you time to finish and file the complete application.'],
        'CPT' => ['label' => 'Complete patent application', 'what' => 'The full application, with detailed description and claims, filed after the provisional.',
            'why' => 'This is the filing the patent office examines. It has to be filed within the time allowed from the provisional to keep your date.'],
        'CPD' => ['label' => 'Complete patent application (direct)', 'what' => 'A full application filed straight away, without a provisional first.',
            'why' => 'It starts the examination process and fixes your filing date in one step.'],
        'NPV' => ['label' => 'Full (non-provisional) patent application', 'what' => 'The complete patent application, with full description and claims, filed with the patent office.',
            'why' => 'It is the application the office examines and the one that can lead to a granted patent.'],
        'FIL' => ['label' => 'Patent filing', 'what' => 'Filing your patent application with the patent office.',
            'why' => 'It officially starts your application and fixes your filing date.'],
        'PCT' => ['label' => 'International (PCT) patent application', 'what' => 'One international application that covers many countries for a limited time.',
            'why' => 'It keeps your options open in many countries while you decide where to pursue protection.'],
        'NPE' => ['label' => 'Entering a country from your international application', 'what' => 'Taking your international (PCT) application into a specific country and asking for examination.',
            'why' => 'Protection only exists country by country, so each country you want must be entered within its time limit.'],
        'NPA' => ['label' => 'Entering a country from your international application', 'what' => 'Taking your international (PCT) application into a specific country.',
            'why' => 'Protection only exists country by country, so each country you want must be entered within its time limit.'],
        'CVP' => ['label' => 'Convention (foreign) application', 'what' => 'Filing in another country while claiming the date of your first filing.',
            'why' => 'It lets the foreign filing count from your original date, as long as it is filed within the priority period.'],
        'DIV' => ['label' => 'Divisional application', 'what' => 'A separate application split out of an existing one.',
            'why' => 'It lets you protect additional inventions described in the original, or keep pursuing parts that were objected to.'],
        'CTN' => ['label' => 'Continuation application', 'what' => 'A new application that builds on an earlier one.',
            'why' => 'It lets you keep pursuing protection for the same invention with different claims.'],
        'PCA' => ['label' => 'Continuation-in-part application', 'what' => 'A new application that builds on an earlier one and adds new material.',
            'why' => 'It lets you cover improvements made after the original filing.'],
        'PAM' => ['label' => 'Preliminary amendment', 'what' => 'Changes to the application filed before examination starts.',
            'why' => 'It improves the application up front so examination goes more smoothly.'],
        'AMD' => ['label' => 'Amendment to the application', 'what' => 'Changes to the description or claims of your application.',
            'why' => 'It improves or narrows the application so it can move forward.'],
        'DFT' => ['label' => 'Patent drafting', 'what' => 'Writing the description, claims and drawings of your patent application.',
            'why' => 'A well-drafted application is the foundation of strong protection.'],
        'IDS' => ['label' => 'Information disclosure statement (US)', 'what' => 'A list of earlier documents you know about, given to the US patent office.',
            'why' => 'Giving it is a legal duty in the US, and it protects the patent later.'],
        'PBL' => ['label' => 'Publication of your application', 'what' => 'The patent office publishes your application, normally some time after filing; early publication can be requested.',
            'why' => 'Publication is a required step, and asking for it early can speed up examination.'],
        // Examination and objections
        'EXR' => ['label' => 'Request for examination', 'what' => 'A formal request asking the patent office to start examining your application.',
            'why' => 'The office does not examine until it is asked, so without it the application does not move forward.'],
        'FER' => ['label' => 'Reply to the patent office\'s first examination report', 'what' => 'The examiner lists objections to your application, and we prepare a written reply.',
            'why' => 'A reply is required by a legal deadline. If it is missed, the application can be treated as abandoned.'],
        'SER' => ['label' => 'Reply to a further examination report', 'what' => 'The examiner has raised more objections, and we prepare a written reply.',
            'why' => 'A reply is required by a legal deadline to keep the application alive.'],
        'TER' => ['label' => 'Reply to a further examination report', 'what' => 'The examiner has raised more objections, and we prepare a written reply.',
            'why' => 'A reply is required by a legal deadline to keep the application alive.'],
        'OBJ' => ['label' => 'Reply to objections', 'what' => 'The patent office has raised objections, and we prepare a written reply.',
            'why' => 'The application cannot move forward until the objections are answered.'],
        'OAR' => ['label' => 'Reply to a US office action', 'what' => 'The US examiner has raised issues with your application, and we prepare a reply.',
            'why' => 'A timely reply is needed to keep the application alive.'],
        'NFO' => ['label' => 'Reply to a non-final US office action', 'what' => 'The US examiner has raised issues with your application, and we prepare a reply.',
            'why' => 'A timely reply is needed to keep the application alive.'],
        'FOA' => ['label' => 'Reply to a final US office action', 'what' => 'The US examiner has issued a final rejection or objection, and we prepare a reply.',
            'why' => 'A timely reply is needed to avoid abandonment and keep your options open.'],
        'RRT' => ['label' => 'Reply to a US restriction requirement', 'what' => 'The US examiner asks you to choose one invention group to pursue first.',
            'why' => 'Your choice decides what is examined now; the rest can be pursued separately.'],
        'QOA' => ['label' => 'Reply to a US Quayle action', 'what' => 'The US examiner has found the invention allowable but needs small formal fixes.',
            'why' => 'Fixing these formal points lets the patent proceed to grant.'],
        'RCE' => ['label' => 'Request for continued examination (US)', 'what' => 'A request to keep the US examination going after a final rejection, with new arguments or changes.',
            'why' => 'It avoids abandonment and lets us keep pursuing your claims.'],
        'HRG' => ['label' => 'Hearing with the patent office', 'what' => 'A hearing in which we argue your application in front of the patent office.',
            'why' => 'It is used when objections remain after our written reply, and it is a chance to resolve them.'],
        'NOA' => ['label' => 'Issue fee after allowance (US)', 'what' => 'The US office has allowed your application and asks for the fee to issue the patent.',
            'why' => 'Paying on time is the last step before the patent is granted.'],
        // Grant and upkeep
        'GRT' => ['label' => 'Grant / registration formalities', 'what' => 'The final steps to receive your granted patent or registration certificate.',
            'why' => 'It completes the process so the right is officially yours.'],
        'REN' => ['label' => 'Renewal (annual fee)', 'what' => 'A yearly fee paid to keep your patent or registration in force.',
            'why' => 'If a renewal is missed, the right can lapse and be lost.'],
        'RNF' => ['label' => 'Renewal (annual fee)', 'what' => 'A yearly fee paid to keep your patent or registration in force.',
            'why' => 'If a renewal is missed, the right can lapse and be lost.'],
        'MFE' => ['label' => 'Maintenance fee (US)', 'what' => 'A periodic fee paid to keep a US patent in force.',
            'why' => 'If it is missed, the patent can expire early.'],
        'REI' => ['label' => 'Restoring a lapsed patent', 'what' => 'A request to bring back a patent that lapsed, usually from an unpaid fee.',
            'why' => 'It restores your rights if the lapse can still be corrected.'],
        'PGO' => ['label' => 'Opposition to a patent', 'what' => 'A formal challenge to (or defence of) a patent in the period around grant.',
            'why' => 'It protects your rights, or removes a competitor\'s patent that blocks you.'],
        // Designs and trademarks
        'DSN' => ['label' => 'Design registration', 'what' => 'Protection for how a product looks: its shape, pattern or ornamentation.',
            'why' => 'It stops others from copying the appearance of your product.'],
        'DSF' => ['label' => 'Design registration', 'what' => 'Protection for how a product looks: its shape, pattern or ornamentation.',
            'why' => 'It stops others from copying the appearance of your product.'],
        'TMF' => ['label' => 'Trademark filing', 'what' => 'An application to register your brand name or logo.',
            'why' => 'Registration gives you exclusive rights to the mark for your goods or services.'],
        'TMS' => ['label' => 'Trademark search', 'what' => 'A check of existing marks to see whether yours is available.',
            'why' => 'It reduces the risk of a conflict or refusal after you file.'],
        'TME' => ['label' => 'Reply to a trademark examination report', 'what' => 'The trademark office has raised objections, and we prepare a reply.',
            'why' => 'The mark cannot be registered until the objections are answered.'],
        'TMH' => ['label' => 'Trademark hearing', 'what' => 'A hearing before the trademark registry on your application.',
            'why' => 'It is a chance to resolve objections that remain after our written reply.'],
        'TMO' => ['label' => 'Trademark opposition', 'what' => 'A formal challenge to (or defence of) a trademark application.',
            'why' => 'It protects your brand or stops a conflicting mark from being registered.'],
    ];

    /**
     * Every code's meaning plus the office names, for the frontend lookup (resources/js/lib/service-explainer.ts).
     * Codes that only exist in the config fallback are included too, so a list never shows a bare code.
     *
     * @return array{services: array<string, array{label: string, what: string, why: ?string}>, offices: array<string, string>}
     */
    public static function forFrontend(): array
    {
        $services = [];
        foreach (array_unique(array_merge(array_keys(self::MAP), array_keys((array) config('project_import_codes.services', [])))) as $code) {
            $e = self::for((string) $code);
            if ($e && preg_match('/^[A-Z0-9]{3}$/', $e['code'])) {
                $services[$e['code']] = ['label' => $e['label'], 'what' => $e['what'], 'why' => $e['why']];
            }
        }
        $offices = [];
        foreach ((array) config('project_import_codes.offices', []) as $code => $name) {
            if (preg_match('/^[A-Z]{2}$/', (string) $code)) {
                $offices[$code] = ucwords(strtolower(preg_replace('/\s*\(\d+\)$/', '', (string) $name)));
            }
        }

        return ['services' => $services, 'offices' => $offices];
    }

    /** Pattern of a docket / UIN: client code, 3-digit sequence, 2-letter office, 3-character service. */
    private const DOCKET = '/^([A-Z0-9]{3}[A-Z])(\d{3})([A-Z]{2})([A-Z0-9]{3})/i';

    /**
     * What the service is, for a code (e.g. "PRV") and optionally the office code (e.g. "IN").
     *
     * @return array{code: string, label: string, what: string, why: ?string, office: ?string}|null
     */
    public static function for(?string $code, ?string $office = null): ?array
    {
        $code = strtoupper(trim((string) $code));
        if ($code === '' || $code === '—' || $code === '-') {
            return null;
        }
        $entry = self::MAP[$code] ?? null;
        $fallback = config('project_import_codes.services.'.$code);
        $offices = config('project_import_codes.offices', []);
        $office = $office ? strtoupper(trim($office)) : null;

        return [
            'code' => $code,
            'label' => $entry['label'] ?? (is_string($fallback) && $fallback !== '' ? $fallback : $code),
            'what' => $entry['what'] ?? (is_string($fallback) && $fallback !== '' ? $fallback.'.' : 'A service on your matter.'),
            'why' => $entry['why'] ?? null,
            'office' => $office ? (is_string($offices[$office] ?? null) ? ucwords(strtolower(preg_replace('/\s*\(\d+\)$/', '', $offices[$office]))) : $office) : null,
        ];
    }

    /**
     * The same, read from a docket or UIN such as "940M002NZRNF620". Null when it does not look like one.
     *
     * @return array{code: string, label: string, what: string, why: ?string, office: ?string}|null
     */
    public static function fromDocket(?string $docket): ?array
    {
        if ($docket && preg_match(self::DOCKET, trim($docket), $m)) {
            return self::for($m[4], $m[3]);
        }

        return null;
    }
}
