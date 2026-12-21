<?php

declare(strict_types=1);

namespace TestCases;

use Lsr\Core\App;
use Lsr\Interfaces\RequestInterface;
use Lsr\Interfaces\SessionInterface;
use Lsr\Roadrunner\Workers\HttpWorker;
use Nyholm\Psr7\Response;
use PHPUnit\Framework\TestCase;
use ReflectionProperty;
use Spiral\RoadRunner\Http\PSR7Worker;

final class HttpWorkerEarlyResponseTest extends TestCase
{
    public function test_override_answers_before_the_session_starts(): void {
        $request = $this->createStub(RequestInterface::class);
        $request->method('getMethod')->willReturn('GET');

        $session = $this->createMock(SessionInterface::class);
        $session->expects(self::never())->method('init');
        $session->expects(self::never())->method('isInitialized');
        $session->expects(self::never())->method('close');

        $app = $this->createMock(App::class);
        $app->expects(self::never())->method('run');
        $app->expects(self::never())->method('setRequest');
        (new ReflectionProperty(App::class, 'session'))->setValue($app, $session);

        $health = new Response(200, body: 'ok');
        $psr7 = $this->createMock(PSR7Worker::class);
        $psr7->expects(self::once())->method('respond')->with($health);

        $worker = new class extends HttpWorker {
            public Response $health;

            public function __construct() {
            }

            public function handleRequest(RequestInterface $request): void {
                $this->respond($this->health);
            }
        };
        $worker->health = $health;
        $worker->app = $app;
        (new ReflectionProperty(HttpWorker::class, 'psr7'))->setValue($worker, $psr7);

        $worker->handleRequest($request);
    }
}
