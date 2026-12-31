<?php

declare(strict_types=1);

namespace TestCases;

use Lsr\Core\App;
use Lsr\Core\Translations;
use Lsr\Roadrunner\Tasks\Serializers\PhpTaskSerializer;
use Lsr\Roadrunner\Workers\JobsWorker;
use PHPUnit\Framework\TestCase;
use ReflectionProperty;
use RuntimeException;
use Spiral\RoadRunner\Jobs\Task\ReceivedTaskInterface;
use Tracy\Debugger;
use Tracy\ILogger;

final class JobsWorkerLanguageTest extends TestCase
{
    private ILogger $previousTracyLogger;

    protected function setUp(): void {
        $this->previousTracyLogger = Debugger::getLogger();
        Debugger::setLogger($this->createStub(ILogger::class));
    }

    protected function tearDown(): void {
        Debugger::setLogger($this->previousTracyLogger);
    }

    public function test_the_language_a_task_selects_does_not_reach_the_next_task(): void {
        $language = 'cs_CZ';
        $translations = $this->createStub(Translations::class);
        $translations->method('getLang')->willReturnCallback(static function () use (&$language): string {
            return $language;
        });
        $translations->method('setLang')->willReturnCallback(
            static function (string $selected) use (&$language, $translations): Translations {
                $language = $selected;
                return $translations;
            },
        );
        $app = $this->createStub(App::class);
        new ReflectionProperty(App::class, 'translations')->setValue($app, $translations);
        $worker = new JobsWorker(new PhpTaskSerializer());
        $worker->app = $app;
        $worker->setLogger(new RecordingLogger());

        $found = [];
        $task = $this->createStub(ReceivedTaskInterface::class);
        // A task that selects a language for what it renders, and then fails
        $task->method('getName')->willReturnCallback(static function () use (&$found, $translations): string {
            $found[] = $translations->getLang();
            $translations->setLang('de_DE');
            throw new RuntimeException('task failed');
        });
        $task->method('isCompleted')->willReturn(true);

        $worker->handleTask($task);
        $worker->handleTask($task);

        self::assertSame(['cs_CZ', 'cs_CZ'], $found);
        self::assertSame('cs_CZ', $language);
    }
}
