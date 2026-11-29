<?php
declare(strict_types=1);

namespace Ekesto\CacheWarmup;

/** Stops full-run planning after the worker loses its lease. */
final class PreparationLeaseLost extends \RuntimeException
{
}
