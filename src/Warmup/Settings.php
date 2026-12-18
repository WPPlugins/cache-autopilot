<?php
declare(strict_types=1);

namespace Ekesto\CacheWarmup;

/**
 * Settings domain constants.
 */
final class Settings
{
    public const OPTION = 'ekesto_cache_warmup';
    public const SITEMAP_OPTION = 'ekesto_cache_warmup_sitemap';
    public const MEMBERSHIP_OPTION = 'ekesto_ecw_sitemap_membership';
    public const SITEMAP_REFRESH_LOCK = 'ekesto_cache_warmup_sitemap_refresh_lock';

    public const OPTION_GROUP = 'ekesto_cache_warmup_group';
    public const PAGE_SLUG = 'cache-autopilot-warmup';
    public const REST_NAMESPACE = 'ekesto-cache-warmup/v1';
    public const REST_ENABLED_ROUTE = '/enabled';

    public const DEFAULT_ENABLED = true;
    public const DEFAULT_SITEMAPS = '';
    public const DEFAULT_PAGES_PER_BATCH = 15;
    public const DEFAULT_RETENTION_DAYS = 30;
    public const DEFAULT_USER_AGENT = 'ECW';
    public const DEFAULT_THROTTLE_SECONDS = 0;
    public const DEFAULT_MAX_BATCH_SECONDS = 45;
    public const DEFAULT_DYNAMIC_BATCH_MAX_URLS = 1000;
    public const MAX_DYNAMIC_BATCH_MAX_URLS = 5000;
    public const DEFAULT_STALE_RUN_MINUTES = 15;
    public const DEFAULT_MAX_URLS_PER_RUN = 5000;
    public const DEFAULT_PACING_MODE = 'auto';
    public const DEFAULT_TARGETED_BROTLI_WARMUP_ENABLED = true;
}
