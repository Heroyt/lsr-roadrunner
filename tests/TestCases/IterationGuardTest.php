<?php

declare(strict_types=1);

namespace TestCases;

use InvalidArgumentException;
use Lsr\Caching\Cache;
use Lsr\Roadrunner\DI\RoadrunnerExtension;
use Lsr\Roadrunner\Lifecycle\IterationGuard;
use Lsr\Roadrunner\Lifecycle\MemoryGuard;
use Lsr\Roadrunner\Lifecycle\ResettableInterface;
use Nette\DI\Compiler;
use Nette\DI\Container;
use Nette\DI\InvalidConfigurationException;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;
use ReflectionProperty;
use RuntimeException;

final class ResetLog
{
    /** @var list<string> */
    public static array $calls = [];
    public static int $constructed = 0;
}

final class CountingResettable implements ResettableInterface
{
    public function __construct() {
        ResetLog::$constructed++;
    }

    public function reset(): void {
        ResetLog::$calls[] = 'interface';
    }
}

final class OtherResettable implements ResettableInterface
{
    public function __construct() {
        ResetLog::$constructed++;
    }

    public function reset(): void {
        ResetLog::$calls[] = 'other';
    }
}

final class FailingResettable implements ResettableInterface
{
    public function reset(): void {
        ResetLog::$calls[] = 'failing';
        throw new RuntimeException('reset exploded');
    }
}

final class DualService implements ResettableInterface
{
    public function reset(): void {
        ResetLog::$calls[] = 'interface-dual';
    }

    public function flush(): void {
        ResetLog::$calls[] = 'flush';
    }
}

final class TaggedService
{
    public function __construct() {
        ResetLog::$constructed++;
    }

    public function flush(): void {
        ResetLog::$calls[] = 'flush';
    }

    public function reset(): void {
        ResetLog::$calls[] = 'tagged-default';
    }
}

final class IterationGuardTest extends TestCase
{
    protected function setUp(): void {
        ResetLog::$calls = [];
        ResetLog::$constructed = 0;
    }

    #[DataProvider('limits')]
    public function test_limit_parsing(int | string $value, ?int $expected): void {
        self::assertSame($expected, MemoryGuard::parseLimit($value));
    }

    /** @return iterable<string, array{int|string, int|null}> */
    public static function limits(): iterable {
        yield 'bytes' => ['1048576', 1048576];
        yield 'kilobytes' => ['512k', 512 * 1024];
        yield 'megabytes' => ['128M', 128 * 1024 ** 2];
        yield 'gigabytes' => ['1G', 1024 ** 3];
        yield 'unlimited' => ['-1', null];
        yield 'zero' => [0, null];
        yield 'int' => [2048, 2048];
    }

    public function test_memory_guard_triggers_only_above_threshold(): void {
        $usage = 0;
        $guard = new MemoryGuard(0.5, '100M', static function () use (&$usage): int {
            return $usage;
        });
        self::assertSame(50 * 1024 ** 2, $guard->threshold);

        $usage = 50 * 1024 ** 2;
        self::assertFalse($guard->isExceeded(), 'usage equal to the threshold is allowed');
        $usage = 50 * 1024 ** 2 + 1;
        self::assertTrue($guard->isExceeded());
        $usage = 10;
        self::assertFalse($guard->isExceeded());
    }

    public function test_memory_guard_is_disabled_without_memory_limit(): void {
        $guard = new MemoryGuard(0.8, '-1', static fn (): int => PHP_INT_MAX);
        self::assertNull($guard->threshold);
        self::assertFalse($guard->isExceeded());
    }

    public function test_memory_guard_rejects_invalid_fraction(): void {
        $this->expectException(InvalidArgumentException::class);
        new MemoryGuard(1.5, '100M');
    }

    public function test_memory_over_threshold_requests_stop_and_logs_numbers(): void {
        $logger = new RecordingLogger();
        $guard = new IterationGuard(null, new MemoryGuard(0.8, '100M', static fn (): int => 90 * 1024 ** 2));

        self::assertTrue($guard->afterIteration($logger));
        self::assertSame(['warning'], array_column($logger->records, 'level'));
        $context = $logger->records[0]['context'];
        self::assertSame(90 * 1024 ** 2, $context['usage']);
        self::assertSame(80 * 1024 ** 2, $context['threshold']);
        self::assertSame(100 * 1024 ** 2, $context['limit']);
        self::assertStringContainsString((string) (90 * 1024 ** 2), $logger->records[0]['message']);
    }

    public function test_memory_below_threshold_keeps_running(): void {
        $logger = new RecordingLogger();
        $guard = new IterationGuard(null, new MemoryGuard(0.8, '100M', static fn (): int => 10 * 1024 ** 2));

        self::assertFalse($guard->afterIteration($logger));
        self::assertSame([], $logger->records);
    }

    public function test_created_resettable_is_reset_and_unused_one_is_never_instantiated(): void {
        $container = $this->compile();
        $logger = new RecordingLogger();
        $container->getService('used');
        self::assertSame(1, ResetLog::$constructed);

        self::assertFalse($this->guard($container)->afterIteration($logger));

        self::assertSame(['interface'], ResetLog::$calls);
        self::assertSame(1, ResetLog::$constructed, 'unused services must not be created by resetting');
        self::assertFalse($container->isCreated('unused'));
        self::assertFalse($container->isCreated('tagged'));
        self::assertSame([], $logger->records);
    }

    public function test_tagged_service_uses_custom_method_or_default(): void {
        $container = $this->compile();
        $container->getService('tagged');
        $container->getService('taggedDefault');

        $this->guard($container)->afterIteration(new RecordingLogger());

        self::assertEqualsCanonicalizing(['flush', 'tagged-default'], ResetLog::$calls);
    }

    public function test_tag_method_wins_over_interface(): void {
        $container = $this->compile();
        $container->getService('overridden');

        $this->guard($container)->afterIteration(new RecordingLogger());

        self::assertSame(['flush'], ResetLog::$calls);
    }

    public function test_tag_with_unknown_method_fails_compilation(): void {
        $this->expectException(InvalidConfigurationException::class);
        $this->expectExceptionMessage('has no method nope()');
        $this->compile(services: ['bad' => ['create' => TaggedService::class, 'tags' => ['roadrunner.reset' => 'nope']]]);
    }

    public function test_failing_reset_is_logged_stops_worker_and_does_not_skip_others(): void {
        $container = $this->compile(services: ['failing' => FailingResettable::class]);
        $container->getService('failing');
        $container->getService('used');
        $logger = new RecordingLogger();

        self::assertTrue($this->guard($container)->afterIteration($logger));

        self::assertEqualsCanonicalizing(['failing', 'interface'], ResetLog::$calls);
        self::assertSame('error', $logger->records[0]['level']);
        self::assertStringContainsString('reset exploded', $logger->records[0]['message']);
        self::assertStringContainsString('failing', $logger->records[0]['message']);
        self::assertContains('warning', array_column($logger->records, 'level'));
    }

    public function test_failing_reset_does_not_stop_worker_when_configured(): void {
        $container = $this->compile(['reset' => ['stopOnFailure' => false]], ['failing' => FailingResettable::class]);
        $container->getService('failing');
        $logger = new RecordingLogger();

        self::assertFalse($this->guard($container)->afterIteration($logger));
        self::assertSame('error', $logger->records[0]['level']);
    }

    public function test_failing_logger_does_not_throw_and_still_stops(): void {
        $container = $this->compile(services: ['failing' => FailingResettable::class]);
        $container->getService('failing');
        $logger = new RecordingLogger();
        $logger->failure = new RuntimeException('log storage down');

        self::assertTrue($this->guard($container)->afterIteration($logger));
    }

    public function test_builtin_cache_statistics_reset_can_be_disabled(): void {
        Cache::$hit = 3;
        Cache::$miss = 2;
        Cache::$loadedKeys = ['k' => [1, 1]];

        $this->guard($this->compile(['reset' => ['builtin' => false]]))->afterIteration(new RecordingLogger());
        self::assertSame(3, Cache::$hit);

        $this->guard($this->compile())->afterIteration(new RecordingLogger());
        self::assertSame(0, Cache::$hit);
        self::assertSame(0, Cache::$miss);
        self::assertSame([], Cache::$loadedKeys);
    }

    public function test_memory_guard_configuration(): void {
        self::assertSame(0.8, $this->memoryGuardOf($this->compile())?->fraction);
        self::assertSame(0.5, $this->memoryGuardOf($this->compile(['memoryGuard' => 0.5]))?->fraction);
        self::assertNull($this->memoryGuardOf($this->compile(['memoryGuard' => false])));
        self::assertNull($this->memoryGuardOf($this->compile(['memoryGuard' => null])));
    }

    private function guard(Container $container): IterationGuard {
        $guard = $container->getService('rr.iterationGuard');
        self::assertInstanceOf(IterationGuard::class, $guard);
        return $guard;
    }

    private function memoryGuardOf(Container $container): ?MemoryGuard {
        $property = new ReflectionProperty(IterationGuard::class, 'memoryGuard');
        $value = $property->getValue($this->guard($container));
        self::assertTrue($value === null || $value instanceof MemoryGuard);
        return $value;
    }

    /**
     * @param array<string,mixed> $config
     * @param array<string,mixed> $services
     */
    private function compile(array $config = [], array $services = []): Container {
        $class = 'IterationGuardContainer' . str_replace('.', '', uniqid('', true));
        $compiler = new Compiler();
        $compiler->setClassName($class);
        $compiler->addExtension('rr', new RoadrunnerExtension());
        $compiler->addConfig([
            'rr' => $config,
            'services' => $services + [
                'used' => CountingResettable::class,
                'unused' => OtherResettable::class,
                'tagged' => ['create' => TaggedService::class, 'tags' => ['roadrunner.reset' => 'flush']],
                'taggedDefault' => ['create' => TaggedService::class, 'tags' => ['roadrunner.reset' => true], 'autowired' => false],
                'overridden' => ['create' => DualService::class, 'tags' => ['roadrunner.reset' => 'flush']],
            ],
        ]);
        eval($compiler->compile());
        $container = new $class();
        self::assertInstanceOf(Container::class, $container);
        return $container;
    }
}
