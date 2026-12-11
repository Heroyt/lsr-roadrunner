<?php

declare(strict_types=1);

namespace Lsr\Roadrunner\Lifecycle;

/**
 * A service that holds state of one request (or one job).
 *
 * The workers call {@see self::reset()} after every iteration, once the response has been sent (or the task
 * acknowledged), but only on services the iteration actually created. Services that cannot implement this
 * interface can be tagged with `roadrunner.reset` instead.
 */
interface ResettableInterface
{
    /**
     * Drop all state that belongs to the finished iteration.
     *
     * An exception is logged and, by default, stops the worker so RoadRunner replaces it.
     */
    public function reset(): void;
}
