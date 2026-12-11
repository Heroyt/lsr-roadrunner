<?php

declare(strict_types=1);

namespace Lsr\Roadrunner\Lifecycle\Resetters;

use Lsr\Caching\Cache;
use Lsr\Roadrunner\Lifecycle\ResettableInterface;

/**
 * Zeroes the debugging statistics of {@see Cache} (hit and miss counters and the loaded keys log).
 *
 * They only ever grow in a persistent worker. Cached values and the cache storage are not touched.
 */
final class CacheStatisticsResetter implements ResettableInterface
{
    public function reset(): void {
        Cache::$hit = 0;
        Cache::$miss = 0;
        Cache::$loadedKeys = [];
    }
}
