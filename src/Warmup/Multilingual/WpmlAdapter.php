<?php
declare(strict_types=1);

namespace Ekesto\CacheWarmup\Multilingual;

use Ekesto\CacheWarmup\Multilingual\Adapters\WpmlAdapter as CoreWpmlAdapter;

/**
 * Backward-compatible shim for the WPML adapter moved under Multilingual\Adapters.
 *
 * @deprecated Use Ekesto\CacheWarmup\Multilingual\Adapters\WpmlAdapter.
 */
class WpmlAdapter extends CoreWpmlAdapter {}
