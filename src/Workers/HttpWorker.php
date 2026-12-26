<?php

declare(strict_types=1);

namespace Lsr\Roadrunner\Workers;

use LogicException;
use Lsr\Core\App;
use Lsr\Core\Http\Lifecycle\RequestLifecycleHookInterface;
use Lsr\Core\Http\Lifecycle\RequestLifecycleScopeInterface;
use Lsr\Core\PreviousRequestState;
use Lsr\Core\Requests\Exceptions\RouteNotFoundException;
use Lsr\Core\Requests\Request;
use Lsr\Core\Routing\Exceptions\AccessDeniedException;
use Lsr\Core\Routing\Exceptions\MethodNotAllowedException;
use Lsr\Exceptions\DispatchBreakException;
use Lsr\Interfaces\RequestFactoryInterface;
use Lsr\Interfaces\RequestInterface;
use Lsr\Logging\Logger;
use Lsr\Orm\ModelRepository;
use Lsr\Roadrunner\ErrorHandlers\HttpErrorHandler;
use Lsr\Roadrunner\Lifecycle\IterationGuard;
use Lsr\Roadrunner\Lifecycle\WorkerLifecycleHookInterface;
use Nyholm\Psr7\Factory\Psr17Factory;
use Nyholm\Psr7\Response;
use Psr\Http\Message\ResponseInterface;
use Psr\Http\Message\ServerRequestInterface;
use Psr\Log\LoggerInterface;
use Spiral\RoadRunner\Http\PSR7Worker;
use Spiral\RoadRunner\Worker as RrWorker;
use Throwable;
use Tracy\Debugger;
use Tracy\Helpers;
use Tracy\ILogger;

class HttpWorker implements Worker
{
    public App $app {
        get {
            if ( ! isset($this->app)) {
                $this->app = App::getInstance();
            }
            return $this->app;
        }
        set(App $value) => $this->app = $value;
    }

    private LoggerInterface $logger {
        get {
            if ( ! isset($this->logger)) {
                $this->logger = new Logger(LOG_DIR, 'worker');
            }
            return $this->logger;
        }
        set(LoggerInterface $value) => $this->logger = $value;
    }
    private RrWorker $worker;
    private PSR7Worker $psr7;
    private ?RequestLifecycleHookInterface $requestLifecycleHook = null;
    private ?WorkerLifecycleHookInterface $workerLifecycleHook = null;
    private ?IterationGuard $iterationGuard = null;
    private bool $stopRequested = false;
    private ?ResponseInterface $response = null;

    private RequestFactoryInterface $requestFactory {
        get {
            if ( ! isset($this->requestFactory)) {
                $service = $this->app::getServiceByType(RequestFactoryInterface::class);
                if ($service === null) {
                    throw new LogicException(
                        'RequestFactory service is not set. Please ensure it is registered in the application.',
                    );
                }
                $this->requestFactory = $service;
            }
            return $this->requestFactory;
        }
        set(RequestFactoryInterface $value) => $this->requestFactory = $value;
    }

    public function __construct(
        private readonly HttpErrorHandler $error500Handler,
        private readonly HttpErrorHandler $error403Handler,
        private readonly HttpErrorHandler $error404Handler,
        private readonly HttpErrorHandler $error405Handler,
    ) {
        $this->worker = RrWorker::create();

        $factory = new Psr17Factory();
        $this->psr7 = new PSR7Worker($this->worker, $factory, $factory, $factory);
    }

    public function setLogger(LoggerInterface $logger): static {
        $this->logger = $logger;
        return $this;
    }

    public function setRequestLifecycleHook(RequestLifecycleHookInterface $hook): static {
        $this->requestLifecycleHook = $hook;
        return $this;
    }

    public function setWorkerLifecycleHook(WorkerLifecycleHookInterface $hook): static {
        $this->workerLifecycleHook = $hook;
        return $this;
    }

    /**
     * Resets per-request services and applies the memory guard after every iteration.
     */
    public function setIterationGuard(?IterationGuard $guard): static {
        $this->iterationGuard = $guard;
        return $this;
    }

    public function run(): void {
        $request = null;
        $this->stopRequested = false;
        // Read before the first request, which replaces $_SERVER.
        $processProxy = $_SERVER['HTTP_PROXY'] ?? null;

        try {
            while ( ! $this->stopRequested) {
                $this->response = null;
                $iterationStarted = false;
                if (isset($request)) {
                    unset($request);
                }

                try {
                    try {
                        $request = $this->waitRequest($processProxy);
                        if ($request === null) {
                            break;
                        }
                        $iterationStarted = true;
                        $request = $this->requestFactory->fromPsrRequest($request);
                    } catch (Throwable $e) {
                        // Although the PSR-17 specification clearly states that there can be
                        // no exceptions when creating a request, however, some implementations
                        // may violate this rule. Therefore, it is recommended to process the
                        // incoming request for errors.
                        //
                        // Send "Bad Request" response.
                        $this->respond(new Response(400, body: $e->getMessage()));
                        continue;
                    }

                    if ( ! ($request instanceof RequestInterface)) {
                        throw new LogicException(
                            'Roadrunner HTTP worker requires a RequestInterface instance from RequestFactory, '
                            . get_class($request) . ' given.',
                        );
                    }

                    $this->handleRequest($request);
                } catch (Throwable $e) {
                    $this->handleError($e);
                } finally {
                    if ($iterationStarted) {
                        $this->afterIteration();
                    }
                }
            }
        } finally {
            $this->workerStopped();
        }
    }

    /**
     * Waits for the next request and keeps the settings of the process environment in $_SERVER across requests.
     */
    private function waitRequest(mixed $processProxy): ?ServerRequestInterface {
        try {
            return $this->psr7->waitRequest();
        } finally {
            if ($processProxy === null) {
                unset($_SERVER['HTTP_PROXY']);
            } else {
                $_SERVER['HTTP_PROXY'] = $processProxy;
            }
        }
    }

    public function handleRequest(RequestInterface $request): void {
        $this->response = null;
        $scope = $this->beginLifecycle($request);
        $failure = null;

        // Clear static cache
        ModelRepository::clearInstances();

        $this->app->setRequest($request);
        assert($request === $this->app->getRequest(), 'Request set does not match');

        $session = $this->app->session;

        try {
            // The session instance serves every request of this worker. State it already holds belongs to no request
            // of this iteration: it was started before the first request (the DI setup), or by code that ran outside
            // a request or after the previous one closed it. Resume the session of this request's cookie instead.
            $session->init();
            // The worker sets the request on App itself, which skips App::getRequest()'s restore.
            PreviousRequestState::restoreFromSession($session, $request);

            $this->respond(
                $this->app->run()
                    ->withAddedHeader('Content-Language', $this->app->translations->getLang())
                    ->withAddedHeader('Set-Cookie', $session->getCookieHeader()),
            );
        } catch (DispatchBreakException $e) {
            // Dispatch break exception is a special case allowing to create a response from anywhere.
            $this->respond(
                $e->getResponse()
                    ->withAddedHeader('Set-Cookie', $session->getCookieHeader()),
            );
        } catch (Throwable $e) {
            $this->recordLifecycleException($scope, $e);
            try {
                $this->handleError($e);
            } catch (Throwable $handlerException) {
                $this->recordLifecycleException($scope, $handlerException);
                $failure = $handlerException;
            }
        } finally {
            try {
                $session->close();
            } catch (Throwable $exception) {
                $this->recordLifecycleException($scope, $exception);
                $this->reportAfterResponseError($exception);
            }

            try {
                $this->app->translations->updateTranslations();
            } catch (Throwable $exception) {
                $this->recordLifecycleException($scope, $exception);
                $this->reportAfterResponseError($exception);
            }

            try {
                $scope?->complete($this->response);
            } catch (Throwable) {
                // Lifecycle hooks must never affect request handling.
            }
        }

        if ($failure !== null) {
            throw $failure;
        }
    }

    private function beginLifecycle(RequestInterface $request): ?RequestLifecycleScopeInterface {
        try {
            return $this->requestLifecycleHook?->begin($request);
        } catch (Throwable) {
            return null;
        }
    }

    private function recordLifecycleException(
        ?RequestLifecycleScopeInterface $scope,
        Throwable $exception,
    ): void {
        try {
            $scope?->recordException($exception);
        } catch (Throwable) {
            // Lifecycle hooks must never affect request handling.
        }
    }

    private function afterIteration(): void {
        try {
            $this->workerLifecycleHook?->afterIteration();
        } catch (Throwable) {
            // Lifecycle hooks must never affect worker execution.
        }

        try {
            if ($this->iterationGuard?->afterIteration($this->logger)) {
                // The response has been sent; leave the loop so RoadRunner replaces this worker.
                $this->stopRequested = true;
            }
        } catch (Throwable) {
            $this->stopRequested = true;
        }
    }

    private function workerStopped(): void {
        try {
            $this->workerLifecycleHook?->workerStopped();
        } catch (Throwable) {
            // Lifecycle hooks must never affect worker execution.
        }
    }

    /**
     * Sends the response of the current request.
     *
     * Call it from a {@see handleRequest()} override to answer a request before the session starts (a health probe
     * polled every few seconds must not create and store a session each time), then return without calling the
     * parent. The request then skips the session, the application run, the request lifecycle hook and the translation
     * update; the worker's iteration guard and worker lifecycle hook still run once the override returns. Respond at
     * most once per request.
     */
    protected function respond(ResponseInterface $response): void {
        $this->psr7->respond($response);
        $this->response = $response;
    }

    public function handleError(Throwable $error): void {
        $request = $this->app->getRequest();
        assert($request instanceof Request);

        if ($error instanceof RouteNotFoundException) {
            $this->respond($this->error404Handler->showError($request, $error));
            return;
        }
        if ($error instanceof AccessDeniedException) {
            $this->respond($this->error403Handler->showError($request, $error));
            return;
        }
        if ($error instanceof MethodNotAllowedException) {
            $this->respond($this->error405Handler->showError($request, $error));
            return;
        }

        $this->reportError($error);

        if ( ! $this->app->isProduction()) {
            ob_start(); // double buffer prevents sending HTTP headers in some PHP
            ob_start();
            Debugger::getBlueScreen()->render($error);
            /** @var string $blueScreen */
            $blueScreen = ob_get_clean();
            ob_end_clean();

            $this->respond(
                new Response(
                    500,
                    [
                        'Content-Type' => 'text/html',
                    ],
                    $blueScreen,
                ),
            );
            return;
        }

        $this->respond($this->error500Handler->showError($request, $error));
    }
    private function reportError(Throwable $error): void {
        $this->logger->error('Thrown Exception (' . $error->getCode() . '): ' . $error->getMessage());
        $this->logger->debug($error->getTraceAsString());
        Helpers::improveException($error);
        Debugger::log($error, ILogger::EXCEPTION);
        file_put_contents('php://stderr', (string) $error);
    }

    private function reportAfterResponseError(Throwable $error): void {
        try {
            $this->reportError($error);
        } catch (Throwable) {
            // Error reporting must not cause a second response after the request completed.
        }
    }
}
