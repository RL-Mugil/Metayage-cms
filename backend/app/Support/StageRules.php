<?php

namespace App\Support;

/**
 * What a workflow stage means, read from the stage's own settings (gate_criteria) so renaming or adding a stage does not
 * change behaviour. A stage without the setting keeps the behaviour the portal always had, decided by its name.
 */
final class StageRules
{
    public const DOCUMENT_CATEGORIES = ['Draft Document', 'Forms'];

    /** Stage names that always needed a draft document before the setting existed. */
    private const DRAFT_STAGES = ['Claims Drafted', 'Draft Completed', 'Claims Amended / Arguments Drafted', 'Arguments Prepared'];

    /**
     * The document category a person must upload when a case reaches this stage, or null.
     * gate['requires_document']: 'Draft Document' | 'Forms' | 'none' (explicitly nothing) | absent (decide by name).
     */
    public static function documentCategory(string $stageName, ?array $gate): ?string
    {
        $set = $gate['requires_document'] ?? null;
        if ($set === 'none') {
            return null;
        }
        if (in_array($set, self::DOCUMENT_CATEGORIES, true)) {
            return $set;
        }
        if (in_array($stageName, self::DRAFT_STAGES, true)) {
            return 'Draft Document';
        }

        return str_contains($stageName, 'Forms') ? 'Forms' : null;
    }
}
