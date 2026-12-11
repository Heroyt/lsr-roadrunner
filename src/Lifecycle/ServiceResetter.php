<?php

declare(strict_types=1);

namespace Lsr\Roadrunner\Lifecycle;

use Nette\DI\Container;
use Psr\Log\LoggerInterface;
use Throwable;

/**
 * Resets per-request services after a worker iteration.
 *
 * Services are only reset when the container has already created them, so a reset never instantiates a service the
 * iteration did not use. A failing reset does not prevent the remaining ones from running.
 */
final class ServiceResetter
{
    /**
     * @param array<string,non-empty-string> $services DI service name => method to call
     * @param list<ResettableInterface> $always Resettables that are not container services; reset every iteration
     */
    public function __construct(
        private readonly Container $container,
        private readonly array $services = [],
        private readonly array $always = [],
    ) {
    }

    /**
     * @return bool `true` when every reset succeeded
     */
    public function reset(LoggerInterface $logger): bool {
        $success = true;

        foreach ($this->services as $name => $method) {
            try {
                if ( ! $this->container->isCreated((string) $name)) {
                    continue;
                }
                $service = $this->container->getService((string) $name);
                $service->{$method}();
            } catch (Throwable $e) {
                $success = false;
                $this->logFailure($logger, 'service "' . $name . '"', $e);
            }
        }

        foreach ($this->always as $resettable) {
            try {
                $resettable->reset();
            } catch (Throwable $e) {
                $success = false;
                $this->logFailure($logger, $resettable::class, $e);
            }
        }

        return $success;
    }

    private function logFailure(LoggerInterface $logger, string $subject, Throwable $error): void {
        try {
            $logger->error(
                'Reset of ' . $subject . ' failed (' . $error::class . '): ' . $error->getMessage(),
                ['exception' => $error],
            );
        } catch (Throwable) {
            // A failing logger must not hide the failure from the caller, which receives `false`.
        }
    }
}
