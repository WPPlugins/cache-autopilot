<?php
declare(strict_types=1);

namespace Ekesto\CacheWarmup;

/**
 * Plugin-wide constants that are NOT settings-domain.
 *
 * Identity and operational constants live here.
 * Settings-specific constants (option keys, defaults, REST namespace, UI handles) stay in Settings.
 */
final class Config
{
    /** Plugin action links filter for this plugin row. */
    public const PLUGIN_ACTION_LINKS_FILTER = 'plugin_action_links_ekesto-cache-warmup/ekesto-cache-warmup.php';
}
