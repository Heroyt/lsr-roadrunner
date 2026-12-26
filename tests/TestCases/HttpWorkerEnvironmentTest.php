<?php

declare(strict_types=1);

namespace TestCases;

use Lsr\Interfaces\RequestFactoryInterface;
use Lsr\Interfaces\RequestInterface;
use Lsr\Roadrunner\Workers\HttpWorker;
use Nyholm\Psr7\Response;
use Nyholm\Psr7\ServerRequest;
use PHPUnit\Framework\Attributes\TestWith;
use PHPUnit\Framework\TestCase;
use Psr\Http\Message\ServerRequestInterface;
use ReflectionProperty;
use Spiral\RoadRunner\Http\PSR7Worker;

/**
 * The worker keeps the settings of the process environment in $_SERVER across requests.
 */
final class HttpWorkerEnvironmentTest extends TestCase
{
    /** @var array<mixed> */
    private array $server;

    protected function setUp(): void {
        $this->server = $_SERVER;
    }

    protected function tearDown(): void {
        $_SERVER = $this->server;
    }

    #[TestWith([null])]
    #[TestWith(['http://proxy.internal:3128'])]
    public function test_the_process_environment_stays_the_same_across_requests(?string $value): void {
        unset($_SERVER['HTTP_PROXY']);
        if ($value !== null) {
            $_SERVER['HTTP_PROXY'] = $value;
        }

        self::assertSame([$value, $value], $this->serve(2));
        self::assertSame($value, $_SERVER['HTTP_PROXY'] ?? null);
    }

    /**
     * Runs a worker for a number of requests, each of which comes with a $_SERVER of its own.
     *
     * @return list<mixed> The setting as each handled request sees it
     */
    private function serve(int $requests): array {
        $psr7 = $this->createStub(PSR7Worker::class);
        $psr7->method('waitRequest')->willReturnCallback(static function () use (&$requests): ?ServerRequestInterface {
            $_SERVER['HTTP_PROXY'] = 'replaced';
            return $requests-- > 0 ? new ServerRequest('GET', 'http://localhost/') : null;
        });

        $requestFactory = $this->createStub(RequestFactoryInterface::class);
        $requestFactory->method('fromPsrRequest')->willReturn($this->createStub(RequestInterface::class));

        $worker = new class extends HttpWorker {
            /** @var list<mixed> */
            public array $seen = [];

            public function __construct() {
            }

            public function handleRequest(RequestInterface $request): void {
                $this->seen[] = $_SERVER['HTTP_PROXY'] ?? null;
                $this->respond(new Response(204));
            }
        };
        new ReflectionProperty(HttpWorker::class, 'psr7')->setValue($worker, $psr7);
        new ReflectionProperty(HttpWorker::class, 'requestFactory')->setValue($worker, $requestFactory);

        $worker->run();

        return $worker->seen;
    }
}
