<?php
declare(strict_types=1);

namespace Ekesto\CacheInvalidator\Integrations\Forms\Adapters;

use Ekesto\CacheInvalidator\Integrations\Forms\FormAdapterInterface;
use Ekesto\CacheInvalidator\Integrations\Forms\FormIdentifierAliasProviderInterface;
use FluentForm\App\Models\Form;
use FluentForm\App\Models\FormMeta;

/** Detect Fluent Forms changes and the corresponding shortcode and block identifiers. */
final class FluentFormsAdapter implements FormAdapterInterface, FormIdentifierAliasProviderInterface
{
    public const STATE_CONTEXT = 'fluent_forms_state';
    public const TITLE_PREFIX = 'title:';

    private const SHORTCODE = 'fluentform';
    private const BLOCK = 'fluentfom/guten-block';

    private string $titleTable = '';
    private ?string $titleCollation = null;
    /** @var array<string,bool> */
    private array $titleComparisons = [];

    /** Return the adapter key. @return string */
    public function key(): string
    {
        return 'fluent_forms';
    }

    /** Return the adapter label. @return string */
    public function label(): string
    {
        return 'Fluent Forms';
    }

    /** Check that Fluent Forms and its persistence events are available. @return bool */
    public function isAvailable(): bool
    {
        return defined('FLUENTFORM') && class_exists(Form::class) && class_exists(FormMeta::class)
            && method_exists(Form::class, 'getEventDispatcher') && Form::getEventDispatcher() !== null;
    }

    /**
     * Register Fluent Forms lifecycle listeners.
     *
     * @param callable $onFormChanged Forms manager callback.
     * @return void
     */
    public function registerHooks(callable $onFormChanged): void
    {
        (new FluentFormsLifecycle($onFormChanged))->registerHooks();
    }

    /** Return supported shortcodes. @return string[] */
    public function shortcodes(): array
    {
        return [self::SHORTCODE];
    }

    /** Return supported block names. @return string[] */
    public function blockNames(): array
    {
        return [self::BLOCK];
    }

    /** Return the literals used to prefilter potential consumers. @return string[] */
    public function candidateNeedles(): array
    {
        return [self::SHORTCODE, self::BLOCK];
    }

    /**
     * Include titles that selected this form before or after the change.
     *
     * @param string|int $formId Changed form ID.
     * @param array<string,mixed> $context Persisted lifecycle snapshots.
     * @return string[]
     */
    public function expandTargetIdentifiers($formId, array $context = []): array
    {
        $aliases = [];
        foreach ($context[self::STATE_CONTEXT] ?? [] as $state) {
            if (($state['title_owner'] ?? 0) === (int) $formId && ($state['title'] ?? '') !== '') {
                $aliases[] = self::TITLE_PREFIX . $state['title'];
            }
        }

        return array_values(array_unique($aliases));
    }

    /**
     * Compare a shortcode title with a title that owned the form before or after the change.
     *
     * @param string $reference Title identifier from a shortcode.
     * @param string $alias Title identifier captured from the form row.
     * @return bool
     */
    public function matchesTitleIdentifier(string $reference, string $alias): bool
    {
        global $wpdb;

        if (!str_starts_with($reference, self::TITLE_PREFIX) || !str_starts_with($alias, self::TITLE_PREFIX)) {
            return false;
        }
        $table = $wpdb->prefix . 'fluentform_forms';
        if ($this->titleTable !== $table) {
            $this->titleTable = $table;
            $this->titleCollation = null;
            $this->titleComparisons = [];
        }
        $cacheKey = hash('sha256', serialize([$alias, $reference]));
        if (isset($this->titleComparisons[$cacheKey])) {
            return $this->titleComparisons[$cacheKey];
        }

        if ($this->titleCollation === null) {
            // The title column can differ from the connection and WordPress defaults.
            // phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery,WordPress.DB.DirectDatabaseQuery.NoCaching -- Read current column metadata once per table in this adapter's request-local cache.
            $this->titleCollation = (string) $wpdb->get_var($wpdb->prepare(
                'SHOW FULL COLUMNS FROM %i WHERE `Field` = %s',
                $table,
                'title'
            ), 2);
        }
        $collation = $this->titleCollation;
        if (!preg_match('/^[a-z0-9]+(?:_[a-z0-9]+)*$/D', $collation)) {
            return false;
        }
        $charset = explode('_', $collation, 2)[0];
        $prefixLength = strlen(self::TITLE_PREFIX);
        // Use the column collation even after a rename or deletion removes the original row value.
        // phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery,WordPress.DB.DirectDatabaseQuery.NoCaching -- MySQL applies the column's comparison rules; the result is cached on this request-local adapter.
        $matches = (string) $wpdb->get_var($wpdb->prepare(
            'SELECT CONVERT(%s USING %i) COLLATE %i = %s',
            substr($alias, $prefixLength),
            $charset,
            $collation,
            substr($reference, $prefixLength)
        )) === '1';

        if (count($this->titleComparisons) >= 256) {
            $this->titleComparisons = [];
        }
        $this->titleComparisons[$cacheKey] = $matches;
        return $matches;
    }

    /**
     * Extract numeric IDs and title aliases from native Fluent Forms embeds.
     *
     * @param string $text Scanned content or builder text.
     * @return string[]
     */
    public function extractFormIdsFromContent(string $text): array
    {
        $matches = [];
        if (stripos($text, '[' . self::SHORTCODE) !== false
            && preg_match_all('/' . get_shortcode_regex($this->shortcodes()) . '/s', $text, $shortcodes, PREG_SET_ORDER)) {
            foreach ($shortcodes as $shortcode) {
                if (($shortcode[1] ?? '') === '[' && ($shortcode[6] ?? '') === ']') {
                    continue;
                }

                $attributes = shortcode_parse_atts($shortcode[3] ?? '');
                if (!is_array($attributes)) {
                    continue;
                }

                // Fluent Forms uses title only when no nonempty ID takes precedence.
                $rawId = $attributes['id'] ?? '';
                if ($rawId) {
                    $matches[] = self::numericId($rawId);
                } elseif (is_string($attributes['title'] ?? null) && $attributes['title']) {
                    $matches[] = self::TITLE_PREFIX . $attributes['title'];
                }
            }
        }

        if (str_contains($text, 'wp:' . self::BLOCK) && preg_match_all(
            '/<!--\s+wp:fluentfom\/guten-block\s+(\{(?:(?!-->).)*\})\s*\/?-->/s',
            $text,
            $blocks
        )) {
            foreach ($blocks[1] as $json) {
                $attributes = json_decode($json, true);
                $matches[] = self::numericId($attributes['formId'] ?? null);
            }
        }

        return array_values(array_unique(array_filter($matches)));
    }

    /**
     * Normalize a positive form ID without accepting prefixes or negative numbers.
     *
     * @param mixed $value ID from stored markup.
     * @return string
     */
    private static function numericId($value): string
    {
        $value = is_string($value) || is_int($value) ? trim((string) $value) : '';
        return ctype_digit($value) ? ltrim($value, '0') : '';
    }
}
