<?php
declare(strict_types=1);

namespace Ekesto\CacheInvalidator\Integrations\Forms;

use Ekesto\CacheInvalidator\Integrations\Forms\Adapters\FluentFormsAdapter;

/**
 * Helpers for matching target form IDs in scanned content.
 */
final class FormsReferenceMatcher
{
    /**
     * Normalize one scanned text payload before adapter extraction.
     *
     * Normalization is representation-focused only and must remain lightweight,
     * idempotent, and deterministic so adapters can stay storage-agnostic.
     *
     * @param string $text Raw scanned text.
     * @return string
     */
    public static function normalizeScannedText(string $text): string
    {
        return FormsScanTextNormalizer::normalize($text);
    }

    /**
     * Determine whether text contains the target form ID.
     *
     * @param FormAdapterInterface $adapter Adapter instance.
     * @param string               $text Text to inspect.
     * @param string               $targetFormId Target form ID.
     * @return bool
     */
    public static function containsTargetFormId(FormAdapterInterface $adapter, string $text, string $targetFormId): bool
    {
        return self::containsTargetFormIds($adapter, $text, [$targetFormId]);
    }

    /**
     * Determine whether text contains any target form ID.
     *
     * @param FormAdapterInterface $adapter Adapter instance.
     * @param string               $text Text to inspect.
     * @param string[]             $targetFormIds Target form IDs.
     * @return bool
     */
    public static function containsTargetFormIds(FormAdapterInterface $adapter, string $text, array $targetFormIds): bool
    {
        return self::findMatchingFormId($adapter, $text, $targetFormIds) !== null;
    }

    /**
     * Returns the matched form ID token from content, or null when no match.
     *
     * @param FormAdapterInterface $adapter Adapter instance.
     * @param string               $text Text to inspect.
     * @param string[]             $targetFormIds Target form IDs.
     * @return string|null
     */
    public static function findMatchingFormId(FormAdapterInterface $adapter, string $text, array $targetFormIds): ?string
    {
        if ($text === '') {
            return null;
        }

        $fluentForms = $adapter instanceof FluentFormsAdapter;
        $normalizedTargets = self::normalizeFormIds($targetFormIds, $fluentForms);
        if (empty($normalizedTargets)) {
            return null;
        }

        $targetLookup = array_fill_keys($normalizedTargets, true);
        $normalizedText = self::normalizeScannedText($text);
        // Native block JSON can contain escaped quotes in attributes unrelated to the form.
        $ids = $fluentForms && $normalizedText !== $text
            ? array_merge($adapter->extractFormIdsFromContent($text), $adapter->extractFormIdsFromContent($normalizedText))
            : $adapter->extractFormIdsFromContent($normalizedText);

        foreach ($ids as $id) {
            $normalized = self::normalizeIdentifier((string) $id, $fluentForms);
            if ($normalized !== '' && isset($targetLookup[$normalized])) {
                return $normalized;
            }
        }

        if ($adapter instanceof FluentFormsAdapter) {
            $titleTargets = array_filter($normalizedTargets, static fn(string $target): bool =>
                str_starts_with($target, FluentFormsAdapter::TITLE_PREFIX)
            );
            if ($titleTargets === []) {
                return null;
            }
            foreach ($ids as $id) {
                if (!str_starts_with($id, FluentFormsAdapter::TITLE_PREFIX)) {
                    continue;
                }
                foreach ($titleTargets as $target) {
                    if ($adapter->matchesTitleIdentifier($id, $target)) {
                        return $id;
                    }
                }
            }
        }

        return null;
    }

    /**
     * Normalize form ID for string-based comparison.
     *
     * @param string $id Raw form ID.
     * @return string
     */
    public static function normalizeFormId(string $id): string
    {
        return trim($id);
    }

    /**
     * Preserve the spaces in native Fluent Forms title attributes.
     *
     * @param string $identifier Raw adapter identifier.
     * @param bool $fluentForms Whether this identifier comes from Fluent Forms.
     * @return string
     */
    public static function normalizeIdentifier(string $identifier, bool $fluentForms): string
    {
        return $fluentForms && str_starts_with($identifier, FluentFormsAdapter::TITLE_PREFIX)
            ? $identifier
            : self::normalizeFormId($identifier);
    }

    /**
     * Normalize list of form IDs for string-based comparison.
     *
     * @param string[] $ids Raw form IDs.
     * @param bool $fluentForms Whether these identifiers come from Fluent Forms.
     * @return string[]
     */
    private static function normalizeFormIds(array $ids, bool $fluentForms): array
    {
        return array_values(array_unique(array_filter(array_map(
            static fn($id): string => self::normalizeIdentifier((string) $id, $fluentForms),
            $ids
        ))));
    }
}
