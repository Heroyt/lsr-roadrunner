<?php

declare(strict_types=1);

namespace TestCases;

use Lsr\Core\App;
use Lsr\Core\PreviousRequestState;
use Lsr\Core\Requests\Request;
use Lsr\Core\Translations;
use Lsr\Interfaces\RequestInterface;
use Lsr\Roadrunner\Workers\HttpWorker;
use Nyholm\Psr7\Response;
use Nyholm\Psr7\ServerRequest;
use PHPUnit\Framework\TestCase;
use Psr\Http\Message\ResponseInterface;
use ReflectionClass;
use ReflectionProperty;
use Spiral\RoadRunner\Http\PSR7Worker;

/**
 * Several requests served by one long-lived worker that shares one session instance across them.
 */
final class HttpWorkerSessionTest extends TestCase
{
    private const string ALICE = 'alice-session';
    private const string BOB = 'bob-session';

    private ?RequestInterface $current = null;
    private CookieSession $session;
    private HttpWorker $worker;
    /** @var list<string> Signed-in user each response was rendered for */
    private array $responses = [];

    protected function setUp(): void {
        $this->session = new CookieSession(fn (): array => $this->current?->getCookieParams() ?? []);
        $this->session->store = [
            self::ALICE => ['usr' => 'alice'],
            self::BOB   => ['usr' => 'bob'],
        ];

        $translations = $this->createStub(Translations::class);
        $translations->method('getLang')->willReturn('en');

        $app = $this->createStub(App::class);
        $app->method('setRequest')->willReturnCallback(function (RequestInterface $request): void {
            $this->current = $request;
        });
        $app->method('getRequest')->willReturnCallback(fn (): ?RequestInterface => $this->current);
        $app->method('run')->willReturnCallback(function (): ResponseInterface {
            $user = $this->session->get('usr');
            return new Response(200, body: is_string($user) ? $user : 'guest');
        });
        new ReflectionProperty(App::class, 'session')->setValue($app, $this->session);
        new ReflectionProperty(App::class, 'translations')->setValue($app, $translations);

        $psr7 = $this->createStub(PSR7Worker::class);
        $psr7->method('respond')->willReturnCallback(function (ResponseInterface $response): void {
            $this->responses[] = (string) $response->getBody();
        });

        $this->worker = new ReflectionClass(HttpWorker::class)->newInstanceWithoutConstructor();
        $this->worker->app = $app;
        new ReflectionProperty(HttpWorker::class, 'psr7')->setValue($this->worker, $psr7);
    }

    public function test_first_request_of_a_fresh_worker_resumes_its_cookie_session(): void {
        // The container ran the session's init() setup when the worker created it, before any request.
        $this->session->init();

        $this->worker->handleRequest($this->request(self::ALICE));

        self::assertSame(['alice'], $this->responses);
    }

    public function test_sessionless_request_between_signed_in_requests_keeps_the_user(): void {
        $this->worker->handleRequest($this->request(self::ALICE));

        // A sessionless request (a health probe, a preview) reads the session without init() or close().
        $this->current = $this->request(null);
        $this->session->get('lang');

        $this->worker->handleRequest($this->request(self::ALICE));

        self::assertSame(['alice', 'alice'], $this->responses);
        self::assertSame('alice', $this->session->store[self::ALICE]['usr'] ?? null);
    }

    public function test_session_touched_after_a_request_does_not_leak_into_the_next_users_request(): void {
        $this->worker->handleRequest($this->request(self::ALICE));

        // Code running after the response (an async handler, a worker hook) reads the session again.
        $this->session->get('usr');

        $this->worker->handleRequest($this->request(self::BOB));

        self::assertSame(['alice', 'bob'], $this->responses);
    }

    public function test_redirect_state_reaches_only_the_next_request(): void {
        // A form submit redirected alice with a validation error.
        $this->session->store[self::ALICE]['flash'] = [
            PreviousRequestState::FLASH_KEY => ['errors' => ['validation error'], 'notices' => []],
        ];

        $afterRedirect = $this->request(self::ALICE);
        $this->worker->handleRequest($afterRedirect);
        $nextPage = $this->request(self::ALICE);
        $this->worker->handleRequest($nextPage);

        self::assertSame(['validation error'], $afterRedirect->getErrors());
        self::assertSame([], $nextPage->getErrors());
    }

    private function request(?string $sessionId): Request {
        return new Request(
            new ServerRequest('GET', '/')->withCookieParams(
                $sessionId === null ? [] : [CookieSession::COOKIE => $sessionId],
            ),
        );
    }
}
