<?php

declare(strict_types=1);

namespace Lsr\Roadrunner\Lifecycle;

use Closure;
use InvalidArgumentException;

/**
 * Detects a worker that has grown close to PHP's `memory_limit`.
 */
final class MemoryGuard
{
    /** @var int|null Limit in bytes, `null` when PHP has no limit */
    public readonly ?int $limit;
    /** @var int|null Usage in bytes above which the worker should stop */
    public readonly ?int $threshold;
    /** @var Closure():int */
    private readonly Closure $usage;

    /**
     * @param float $fraction Fraction of the memory limit (`0 < $fraction <= 1`)
     * @param int|string|null $limit Memory limit in PHP ini notation (`256M`); `null` reads `memory_limit`
     * @param (callable():int)|null $usage Memory usage in bytes; `null` uses `memory_get_usage(true)`
     */
    public function __construct(
        public readonly float $fraction = 0.8,
        int | string | null $limit = null,
        ?callable $usage = null,
    ) {
        if ($fraction <= 0.0 || $fraction > 1.0) {
            throw new InvalidArgumentException('Memory guard fraction must be greater than 0 and at most 1.');
        }

        $this->limit = self::parseLimit($limit ?? (string) ini_get('memory_limit'));
        $this->threshold = $this->limit === null ? null : (int) floor($this->limit * $fraction);
        $this->usage = $usage !== null ? $usage(...) : static fn (): int => memory_get_usage(true);
    }

    /**
     * Whether the current usage is above the threshold. Always `false` without a memory limit.
     */
    public function isExceeded(): bool {
        return $this->threshold !== null && $this->getUsage() > $this->threshold;
    }

    public function getUsage(): int {
        return ($this->usage)();
    }

    /**
     * Parses a PHP ini size (`128M`, `1G`, `512k`, bytes). Returns `null` for "no limit" (`-1` or `0`).
     */
    public static function parseLimit(int | string $value): ?int {
        if (is_string($value)) {
            $value = trim($value);
            if ($value === '' || ! preg_match('/^(-?\d+)\s*([kmg]?)b?$/i', $value, $matches)) {
                return null;
            }
            $number = (int) $matches[1];
            $number *= match (strtolower($matches[2])) {
                'k' => 1024,
                'm' => 1024 ** 2,
                'g' => 1024 ** 3,
                default => 1,
            };
        } else {
            $number = $value;
        }

        return $number > 0 ? $number : null;
    }
}
