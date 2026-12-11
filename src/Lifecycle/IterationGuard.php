<?php

declare(strict_types=1);

namespace Lsr\Roadrunner\Lifecycle;

use Psr\Log\LoggerInterface;
use Throwable;

/**
 * Housekeeping a worker performs after each iteration: resets per-request services and checks the memory guard.
 *
 * Every step is shielded; the response of the finished iteration has already been sent and must never be affected.
 */
final class IterationGuard
{
    public function __construct(
        private readonly ?ServiceResetter $resetter = null,
        private readonly ?MemoryGuard $memoryGuard = null,
        private readonly bool $stopOnResetFailure = true,
    ) {
    }

    /**
     * @return bool `true` when the worker should finish the loop so RoadRunner starts a fresh one
     */
    public function afterIteration(LoggerInterface $logger): bool {
        $stop = false;

        try {
            if ($this->resetter !== null && ! $this->resetter->reset($logger) && $this->stopOnResetFailure) {
                $this->warn($logger, 'Stopping the worker, because a reset failed and its state is unknown.');
                $stop = true;
            }
        } catch (Throwable $e) {
            $this->warn($logger, 'Stopping the worker, because resetting failed: ' . $e->getMessage());
            $stop = true;
        }

        try {
            if ($this->memoryGuard?->isExceeded()) {
                $usage = $this->memoryGuard->getUsage();
                $this->warn(
                    $logger,
                    sprintf(
                        'Stopping the worker, memory usage %d B exceeds %d B (%.0f%% of memory_limit %d B).',
                        $usage,
                        $this->memoryGuard->threshold,
                        $this->memoryGuard->fraction * 100,
                        $this->memoryGuard->limit,
                    ),
                    [
                        'usage'     => $usage,
                        'threshold' => $this->memoryGuard->threshold,
                        'limit'     => $this->memoryGuard->limit,
                        'fraction'  => $this->memoryGuard->fraction,
                    ],
                );
                $stop = true;
            }
        } catch (Throwable) {
            // A failing measurement must not stop the worker.
        }

        return $stop;
    }

    /**
     * @param array<string,mixed> $context
     */
    private function warn(LoggerInterface $logger, string $message, array $context = []): void {
        try {
            $logger->warning($message, $context);
        } catch (Throwable) {
            // Logging must not affect the worker.
        }
    }
}
