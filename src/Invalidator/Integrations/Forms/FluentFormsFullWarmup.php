<?php
declare(strict_types=1);

namespace Ekesto\CacheInvalidator\Integrations\Forms;

use FluentFormPro\classes\SharePage\FormPrettyUrlService;

/** Register Fluent Forms discovery for the duration of one full warmup filter invocation. */
final class FluentFormsFullWarmup
{
    /**
     * Run the candidate filter and capture form ownership separately from its public URL list.
     *
     * @param string $hook Supplemental URL filter argument retained for caller compatibility.
     * @param string[] $seed Configured URL strings.
     * @param array<string,int> $owners Routes contributed by this invocation.
     * @param callable():void|null $checkpoint Preparation lease checkpoint.
     * @return mixed Filter result.
     */
    public static function apply(string $hook, array $seed, array &$owners, ?callable $checkpoint): mixed
    {
        if (!class_exists(FormPrettyUrlService::class)) {
            return apply_filters('ekesto_cw_full_warmup_additional_urls', $seed);
        }

        $append = static function ($urls) use (&$owners, $checkpoint) {
            if (!is_array($urls)) {
                return $urls;
            }

            foreach (FluentFormsStandalone::fullWarmupRoutes($checkpoint) as $url => $formId) {
                $owners[$url] = $formId;
                $urls[] = $url;
            }

            return $urls;
        };
        add_filter('ekesto_cw_full_warmup_additional_urls', $append);
        try {
            return apply_filters('ekesto_cw_full_warmup_additional_urls', $seed);
        } finally {
            remove_filter('ekesto_cw_full_warmup_additional_urls', $append);
        }
    }
}
