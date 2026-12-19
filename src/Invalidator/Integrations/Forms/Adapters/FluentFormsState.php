<?php
declare(strict_types=1);

namespace Ekesto\CacheInvalidator\Integrations\Forms\Adapters;

use FluentForm\App\Models\Form;
use FluentForm\App\Models\FormMeta;
use FluentFormPro\classes\SharePage\FormPrettyUrlService;

/** Read persisted form state independently of Fluent Forms' request-local metadata cache. */
final class FluentFormsState
{
    private const FORM_COLUMNS = [
        'id', 'title', 'status', 'form_fields', 'appearance_settings', 'has_payment', 'type', 'conditions',
    ];

    private const ROUTE_META_KEYS = [
        'formSettings', '_landing_page_settings', '_form_slug', '_pretty_url_enabled',
        'is_conversion_form', 'ffc_form_settings_meta',
    ];

    private const OTHER_META_KEYS = [
        'advancedValidationSettings', 'ffc_form_settings_design', 'ffc_form_settings_generated_css',
        'conv_form_per_step_save', 'conv_form_resume_from_last_step',
    ];

    /**
     * Capture relevant stored values and the route/access inputs needed for a future comparison.
     *
     * @param int $id Fluent Forms row ID.
     * @return array<string,mixed> Empty when the form does not exist. Contains no access key or field values.
     */
    public static function read(int $id): array
    {
        $form = Form::find($id, self::FORM_COLUMNS);
        if (!$form instanceof Form) {
            return [];
        }

        $meta = self::readMeta($id, array_merge(self::ROUTE_META_KEYS, self::OTHER_META_KEYS));
        ksort($meta);

        $title = (string) $form->title;
        $status = (string) $form->status;
        // Match the shortcode's published title lookup, including its choice when titles are duplicated.
        $titleMatch = $title !== '' && $status === 'published'
            ? Form::where('status', 'published')->where('title', $title)->first(['id'])
            : null;

        return [
            'form_fingerprint' => hash('sha256', serialize($form->getAttributes())),
            'metadata_fingerprint' => hash('sha256', serialize($meta)),
            'title' => $title,
            'title_owner' => (int) ($titleMatch->id ?? 0),
        ] + self::routeState($id, $status, $meta);
    }

    /**
     * Recheck a queued form route without reading its editor fields or title aliases.
     *
     * @param int $id Fluent Forms row ID.
     * @return array<string,mixed> Current public route and access inputs.
     */
    public static function readRoute(int $id): array
    {
        if (!class_exists(FormPrettyUrlService::class) || !class_exists(Form::class) || !class_exists(FormMeta::class)) {
            return [];
        }
        $form = Form::find($id, ['id', 'status']);
        if (!$form instanceof Form || $form->status !== 'published') {
            return [];
        }
        return self::routeState($id, (string) $form->status, self::readMeta($id, self::ROUTE_META_KEYS));
    }

    /**
     * Discover published forms with explicitly enabled standalone routes.
     *
     * @param callable():void|null $checkpoint Preparation lease checkpoint.
     * @return iterable<int,array<string,mixed>> Live route state keyed by form ID.
     */
    public static function standaloneRoutes(?callable $checkpoint): iterable
    {
        if (!class_exists(FormPrettyUrlService::class) || !class_exists(Form::class)
            || !class_exists(FormMeta::class) || !get_option('_fluentform_has_pretty_urls')) {
            return;
        }

        $ids = [];
        foreach (FormMeta::where('meta_key', '_pretty_url_enabled')->where('value', 'yes')->get(['form_id']) as $row) {
            $ids[(int) $row->form_id] = true;
        }
        foreach (array_chunk(array_keys($ids), 200) as $batch) {
            if ($checkpoint !== null) {
                $checkpoint();
            }
            $forms = Form::where('status', 'published')->whereIn('id', $batch)->orderBy('id')->get(['id']);
            foreach ($forms as $form) {
                if ($checkpoint !== null) {
                    $checkpoint();
                }
                $id = (int) $form->id;
                yield $id => self::routeState($id, 'published', self::readMeta($id, self::ROUTE_META_KEYS));
            }
        }
    }

    /**
     * Read only the metadata required by the caller directly from Fluent Forms storage.
     *
     * @param int $id Fluent Forms row ID.
     * @param string[] $keys Metadata keys.
     * @return array<string,string>
     */
    private static function readMeta(int $id, array $keys): array
    {
        $meta = [];
        foreach (FormMeta::where('form_id', $id)->whereIn('meta_key', $keys)->orderBy('id')->get(['meta_key', 'value']) as $row) {
            $meta[(string) $row->meta_key] ??= (string) $row->value;
        }
        return $meta;
    }

    /**
     * Describe the pretty route and guest restrictions without retaining access keys.
     *
     * @param int $id Fluent Forms row ID.
     * @param string $status Stored publication status.
     * @param array<string,string> $meta Route metadata.
     * @return array<string,mixed>
     */
    private static function routeState(int $id, string $status, array $meta): array
    {
        $landing = json_decode($meta['_landing_page_settings'] ?? '', true);
        $conversational = json_decode($meta['ffc_form_settings_meta'] ?? '', true);
        $isConversational = ($meta['is_conversion_form'] ?? '') === 'yes';
        $settings = json_decode($meta['formSettings'] ?? '', true);
        $login = $settings['restrictions']['requireLogin'] ?? [];
        $schedule = $settings['restrictions']['scheduleForm'] ?? [];
        $entryLimit = $settings['restrictions']['limitNumberOfEntries'] ?? [];

        $slug = $meta['_form_slug'] ?? '';
        $prettyEnabled = ($meta['_pretty_url_enabled'] ?? '') === 'yes';
        $url = $slug !== '' && $prettyEnabled && class_exists(FormPrettyUrlService::class)
            && method_exists(FormPrettyUrlService::class, 'getFormPrettyUrl')
            ? (string) FormPrettyUrlService::getFormPrettyUrl($id)
            : '';
        $rewriteRules = $url !== '' ? get_option('rewrite_rules', []) : [];
        $rewriteRegistered = false;
        $rewriteOwned = false;
        if ($url !== '' && get_option('_fluentform_has_pretty_urls') && is_array($rewriteRules)
            && method_exists(FormPrettyUrlService::class, 'getRuleRegex')
            && method_exists(FormPrettyUrlService::class, 'getRewriteTag')) {
            $expectedQuery = 'index.php?' . FormPrettyUrlService::getRewriteTag() . '=$matches[1]';
            $rewriteRegistered = ($rewriteRules[FormPrettyUrlService::getRuleRegex()] ?? '') === $expectedQuery;
            $rewriteOwned = $rewriteRegistered && self::matchesEffectiveRewrite($url, $slug, $rewriteRules, $expectedQuery);
        }

        return [
            'status' => $status,
            'pretty_slug' => $slug,
            'pretty_enabled' => $prettyEnabled,
            'pretty_url' => $url,
            'pretty_owner' => $url !== '' && method_exists(FormPrettyUrlService::class, 'getFormBySlug')
                ? (int) (FormPrettyUrlService::getFormBySlug($slug)->id ?? 0)
                : 0,
            'pretty_rewrite_registered' => $rewriteRegistered,
            'pretty_rewrite_owned' => $rewriteOwned,
            'is_conversational' => $isConversational,
            'access_key_required' => (string) ($isConversational ? ($conversational['share_key'] ?? '') : ($landing['share_url_salt'] ?? '')) !== '',
            'require_login' => filter_var($login['enabled'] ?? false, FILTER_VALIDATE_BOOLEAN),
            'schedule' => is_array($schedule) ? array_intersect_key($schedule, array_flip(['enabled', 'start', 'end', 'selectedDays'])) : [],
            'entry_limit' => is_array($entryLimit) ? array_intersect_key($entryLimit, array_flip(['enabled', 'numberOfEntries', 'period'])) : [],
        ];
    }

    /**
     * Check the first rule WordPress would accept for this query-free frontend permalink.
     *
     * @param string $url Native pretty URL.
     * @param string $slug Stored form slug.
     * @param array<string,string> $rules Persisted rewrite rules in their effective order.
     * @param string $expectedQuery The native Fluent Forms rewrite target.
     * @return bool
     */
    private static function matchesEffectiveRewrite(string $url, string $slug, array $rules, string $expectedQuery): bool
    {
        global $wp_rewrite;

        $path = trim((string) wp_parse_url($url, PHP_URL_PATH), '/');
        $homePath = trim((string) wp_parse_url(home_url('/'), PHP_URL_PATH), '/');
        if ($homePath !== '') {
            if (!str_starts_with($path, $homePath . '/')) {
                return false;
            }
            $path = substr($path, strlen($homePath) + 1);
        }
        if ($path === '') {
            return false;
        }

        foreach ($rules as $pattern => $query) {
            if (!is_string($query) || (!preg_match("#^{$pattern}#", $path, $matches)
                && !preg_match("#^{$pattern}#", urldecode($path), $matches))) {
                continue;
            }

            // WordPress can skip a verbose page rule and continue to the next match.
            if (!empty($wp_rewrite->use_verbose_page_rules)
                && preg_match('/pagename=\$matches\[([0-9]+)\]/', $query, $pageMatch)) {
                $page = get_page_by_path($matches[(int) $pageMatch[1]] ?? '');
                if (!$page) {
                    continue;
                }
                $status = get_post_status_object($page->post_status);
                if ($status && !$status->public && !$status->protected && !$status->private && $status->exclude_from_search) {
                    continue;
                }
            }

            return $query === $expectedQuery && sanitize_title($matches[1] ?? '') === $slug;
        }

        return false;
    }
}
