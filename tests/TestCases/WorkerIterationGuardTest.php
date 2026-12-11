<?php

declare(strict_types=1);

namespace TestCases;

use Lsr\Core\App;
use Lsr\Core\Translations;
use Lsr\Interfaces\RequestFactoryInterface;
use Lsr\Interfaces\RequestInterface;
use Lsr\Interfaces\SessionInterface;
use Lsr\Roadrunner\Lifecycle\IterationGuard;
use Lsr\Roadrunner\Lifecycle\MemoryGuard;
use Lsr\Roadrunner\Lifecycle\ResettableInterface;
use Lsr\Roadrunner\Lifecycle\ServiceResetter;
use Lsr\Roadrunner\Tasks\Serializers\PhpTaskSerializer;
use Lsr\Roadrunner\Workers\HttpWorker;
use Lsr\Roadrunner\Workers\JobsWorker;
use Nette\DI\Container;
use Nyholm\Psr7\Response;
use Nyholm\Psr7\ServerRequest;
use PHPUnit\Framework\TestCase;
use ReflectionClass;
use ReflectionProperty;
use RuntimeException;
use Spiral\RoadRunner\Http\PSR7Worker;
use Spiral\RoadRunner\Jobs\ConsumerInterface;
use Spiral\RoadRunner\Jobs\Task\ReceivedTaskInterface;
use Tracy\Debugger;
use Tracy\ILogger;

final class ResetProbe
{
    public int $resets = 0;
    public int $created = 0;
}

final class JobsWorkerWithConsumer extends JobsWorker
{
    public function __construct(private readonly ConsumerInterface $consumer) {
        parent::__construct(new PhpTaskSerializer());
    }

    protected function createConsumer(): ConsumerInterface {
        return $this->consumer;
    }
}

final class WorkerIterationGuardTest extends TestCase
{
    private ILogger $previousTracyLogger;

    protected function setUp(): void {
        $this->previousTracyLogger = Debugger::getLogger();
        Debugger::setLogger($this->createStub(ILogger::class));
    }

    protected function tearDown(): void {
        Debugger::setLogger($this->previousTracyLogger);
    }

    public function test_http_worker_resets_services_after_every_iteration(): void {
        $probe = new ResetProbe();
        $logger = new RecordingLogger();
        $worker = $this->httpWorker(3, $this->guard($probe, memory: 10), $logger);

        $worker->run();

        self::assertSame(3, $probe->resets);
        self::assertSame([], $logger->records);
    }

    public function test_http_worker_stops_after_the_response_when_memory_is_over_threshold(): void {
        $probe = new ResetProbe();
        $logger = new RecordingLogger();
        $worker = $this->httpWorker(3, $this->guard($probe, memory: 90 * 1024 ** 2), $logger, responses: 1);

        $worker->run();

        self::assertSame(1, $probe->resets);
        self::assertSame(['warning'], array_column($logger->records, 'level'));
    }

    public function test_http_worker_keeps_running_below_memory_threshold(): void {
        $logger = new RecordingLogger();
        $worker = $this->httpWorker(
            3,
            $this->guard(new ResetProbe(), memory: 79 * 1024 ** 2),
            $logger,
        );

        $worker->run();

        self::assertSame([], $logger->records);
    }

    public function test_http_worker_logs_failing_reset_and_stops_after_sending_the_response(): void {
        $probe = new ResetProbe();
        $logger = new RecordingLogger();
        $worker = $this->httpWorker(3, $this->guard($probe, memory: 10, failing: true), $logger, responses: 1);

        $worker->run();

        self::assertSame(1, $probe->resets);
        self::assertSame(['error', 'warning'], array_column($logger->records, 'level'));
        self::assertStringContainsString('reset exploded', $logger->records[0]['message']);
    }

    public function test_workers_without_guard_run_until_the_queue_ends(): void {
        $worker = $this->httpWorker(3, null, new RecordingLogger(), responses: 3);

        $worker->run();
        $this->addToAssertionCount(1);
    }

    public function test_jobs_worker_resets_services_after_every_task(): void {
        $probe = new ResetProbe();
        $logger = new RecordingLogger();
        $worker = $this->jobsWorker(3, $this->guard($probe, memory: 10), $logger);

        $worker->run();

        self::assertSame(3, $probe->resets);
        self::assertNotContains('warning', array_column($logger->records, 'level'));
    }

    public function test_jobs_worker_stops_when_memory_is_over_threshold(): void {
        $probe = new ResetProbe();
        $logger = new RecordingLogger();
        $worker = $this->jobsWorker(3, $this->guard($probe, memory: 90 * 1024 ** 2), $logger, consumed: 1);

        $worker->run();

        self::assertSame(1, $probe->resets);
        self::assertCount(1, array_filter($logger->records, static fn (array $record): bool => $record['level'] === 'warning'));
    }

    public function test_jobs_worker_stops_after_failing_reset(): void {
        $probe = new ResetProbe();
        $logger = new RecordingLogger();
        $worker = $this->jobsWorker(3, $this->guard($probe, memory: 10, failing: true), $logger, consumed: 1);

        $worker->run();

        self::assertSame(1, $probe->resets);
        self::assertStringContainsString(
            'reset exploded',
            implode("\n", array_column($logger->records, 'message')),
        );
        self::assertContains('warning', array_column($logger->records, 'level'));
    }

    /**
     * @param int<0, max> $memory Reported memory usage in bytes; the limit is 100 MiB at 80 %
     */
    private function guard(ResetProbe $probe, int $memory, bool $failing = false): IterationGuard {
        $service = new class ($probe, $failing) implements ResettableInterface {
            public function __construct(private readonly ResetProbe $probe, private readonly bool $failing) {
            }

            public function reset(): void {
                $this->probe->resets++;
                if ($this->failing) {
                    throw new RuntimeException('reset exploded');
                }
            }
        };

        $container = new Container();
        $container->addService('probeService', $service);

        return new IterationGuard(
            new ServiceResetter($container, ['probeService' => 'reset']),
            new MemoryGuard(0.8, '100M', static fn (): int => $memory),
        );
    }

    private function httpWorker(
        int $requests,
        ?IterationGuard $guard,
        RecordingLogger $logger,
        ?int $responses = null,
    ): HttpWorker {
        $request = $this->createStub(RequestInterface::class);
        $session = $this->createStub(SessionInterface::class);
        $session->method('isInitialized')->willReturn(true);
        $session->method('getCookieHeader')->willReturn('session=test');
        $translations = $this->createStub(Translations::class);
        $translations->method('getLang')->willReturn('en');
        $app = $this->createStub(App::class);
        $app->method('getRequest')->willReturn($request);
        $app->method('run')->willReturn(new Response(204));
        (new ReflectionProperty(App::class, 'session'))->setValue($app, $session);
        (new ReflectionProperty(App::class, 'translations'))->setValue($app, $translations);

        $factory = $this->createStub(RequestFactoryInterface::class);
        $factory->method('fromPsrRequest')->willReturn($request);

        $psr7 = $this->createMock(PSR7Worker::class);
        $queue = array_fill(0, $requests, new ServerRequest('GET', '/'));
        $queue[] = null;
        $psr7->expects($responses === null ? self::atLeastOnce() : self::exactly($responses))->method('respond');
        $psr7->method('waitRequest')->willReturnCallback(static function () use (&$queue) {
            return array_shift($queue);
        });

        $worker = (new ReflectionClass(HttpWorker::class))->newInstanceWithoutConstructor();
        $worker->app = $app;
        $worker->setLogger($logger);
        $worker->setIterationGuard($guard);
        (new ReflectionProperty(HttpWorker::class, 'psr7'))->setValue($worker, $psr7);
        (new ReflectionProperty(HttpWorker::class, 'requestFactory'))->setValue($worker, $factory);

        return $worker;
    }

    private function jobsWorker(
        int $tasks,
        IterationGuard $guard,
        RecordingLogger $logger,
        ?int $consumed = null,
    ): JobsWorker {
        $served = 0;
        $consumer = $this->createMock(ConsumerInterface::class);
        $consumer->expects($consumed === null ? self::atLeastOnce() : self::exactly($consumed))
            ->method('waitTask')
            ->willReturnCallback(function () use (&$served, $tasks): ?ReceivedTaskInterface {
                if ($served++ >= $tasks) {
                    return null;
                }
                $task = $this->createStub(ReceivedTaskInterface::class);
                // An unknown task is nacked and logged; the guard must run regardless of the outcome.
                $task->method('getName')->willThrowException(new RuntimeException('unknown task'));
                $task->method('isCompleted')->willReturn(false);
                return $task;
            });

        $app = $this->createStub(App::class);
        (new ReflectionProperty(App::class, 'translations'))->setValue(
            $app,
            $this->createStub(Translations::class),
        );
        $worker = new JobsWorkerWithConsumer($consumer);
        $worker->app = $app;
        $worker->setLogger($logger);
        $worker->setIterationGuard($guard);

        return $worker;
    }
}
