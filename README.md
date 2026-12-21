# LSR RoadRunner

`lsr/roadrunner` connects the LSR application runtime to RoadRunner HTTP and jobs workers. It provides Nette DI wiring, HTTP error handlers, task production and payload serialization under the `Lsr\Roadrunner\` namespace.

## Requirements

- PHP `>=8.4` with `fileinfo`, `gettext`, `simplexml`, `ctype`, `mbstring` and `pdo_sqlite`.
- LSR Core `^0.7.4`, Routing `^0.3 || ^0.4 || ^0.5`, Interfaces `^0.3.5`, ORM `^0.3 || ^0.4`, and the Logging, Request, DB, Serializer and Cache `^0.3` packages. Since **0.1.22** the worker restores redirect state through Core 0.7.4's `PreviousRequestState::restoreFromSession()`; applications on older Core stay on 0.1.21. Core 0.7 admission arrived in 0.1.18; Core 0.6 / ORM 0.4 admission in 0.1.17.
- Nette DI `^3.2.4` (native lazy logger services), Latte `^3.0`, Nette PHP Generator `^4.1` and phpdotenv `^5.6`.
- RoadRunner worker `^3.6`, HTTP `^4.1` and jobs `^4.6` PHP packages. Since **0.1.19** this package no longer requires a server version marker (`spiral/roadrunner` or `roadrunner/roadrunner`); the installed RoadRunner libraries declare it. The ranges accept both the `spiral/*` packages and their renamed `roadrunner/*` successors, which replace the old names and keep the `Spiral\RoadRunner` namespaces. An application selects its server line through its own constraints, for example `spiral/roadrunner:^2025.1` or `roadrunner/roadrunner:^3.0`.
- The RoadRunner v3 PHP libraries currently cannot be installed together: `roadrunner/http` 4.2+ needs `roadrunner/api-dto` 2.x, while the only tagged v3 jobs release (4.9.0) still requires `spiral/roadrunner ^3.0`, which Composer blocks through a security advisory. Until a fixed jobs release exists, Composer keeps the 2025-era HTTP and jobs libraries. HTTP and in-memory jobs were verified against RoadRunner 2025.1.15 and 3.0.0 servers with both library generations.
- A PSR-3 logger contract from `psr/log` `^1.0 || ^2.0 || ^3.0`; the default implementation remains `lsr/logging`.
- A running RoadRunner server with the appropriate plugins, RPC endpoint and job pipeline configured outside this library. The application must bootstrap LSR Core, including its services, runtime paths, session and translations.

## Installation

```shell
composer require lsr/roadrunner
```

## Runtime integration

Register the extension in the application's Nette DI configuration:

```neon
extensions:
    roadrunner: Lsr\Roadrunner\DI\RoadrunnerExtension

roadrunner:
    rpc:
        host: tcp://localhost
        port: 6001
    jobs:
        queue: tasks
```

The RPC address and `tasks` queue must match the application's RoadRunner configuration. These settings connect PHP to an existing server; they do not create a RoadRunner configuration or provision a broker.

Configure RoadRunner to launch the application's PHP worker bootstrap. After initializing Core and its DI container, that bootstrap resolves `Lsr\Roadrunner\Server` and calls `run()`. The server reads RoadRunner's environment mode and selects the configured HTTP or jobs worker; invoking it as an ordinary CLI command without the RoadRunner environment is not a substitute for starting the server.

The default worker map is defined in [RoadrunnerExtension](src/DI/RoadrunnerExtension.php). Custom workers implement [`Lsr\Roadrunner\Workers\Worker`](src/Workers/Worker.php) and can replace entries through the `workers` configuration map.

The [HTTP worker](src/Workers/HttpWorker.php) converts incoming PSR requests using the application's `Lsr\Interfaces\RequestFactoryInterface`. The factory must return an LSR `RequestInterface`; the worker then sets that request on `App` and runs the application. The worker is long-lived, so application services must not assume that a new PHP process is created for every request. ORM instance caches are cleared between handled requests/tasks, but that does not reset arbitrary application state.

The worker shares one session instance across its requests and calls its `init()` at the start of every request, even when the session is already initialized: state the instance held from before (set up by the DI container before the first request, or touched outside a request) never stands in for the session of the request's cookie. Session implementations must resume the cookie's session in `init()` and discard previously loaded data, as [`SessionInterface::init()`](https://github.com/Heroyt/lsr-interfaces/blob/master/src/Interfaces/SessionInterface.php) describes.

### Answering before the session starts

A request that must not create a session (a health probe polled every few seconds) can be answered by a subclass of the HTTP worker. Override `handleRequest()`, call the protected `respond(ResponseInterface)` and return without calling the parent:

```php
final class AppHttpWorker extends HttpWorker
{
    public function handleRequest(RequestInterface $request): void {
        if ($request->getUri()->getPath() === '/health') {
            $this->respond(new Response(200, body: 'ok'));
            return;
        }
        parent::handleRequest($request);
    }
}
```

Such a request skips the session, the application run, the request lifecycle hook and the translation update. The iteration guard and the worker lifecycle hook still run after it. Respond at most once per request. Register the subclass in the `workers` configuration map to replace the default HTTP worker.

## Per-request state and memory

A worker is a long-lived PHP process, so a service that keeps state of one request (a debug-bar collector, a request registry, a buffer) leaks it into every later request. Two mechanisms keep this under control; both run after every HTTP request and every job, once the response has been sent or the task acknowledged.

### Resettable services

Implement [`Lsr\Roadrunner\Lifecycle\ResettableInterface`](src/Lifecycle/ResettableInterface.php) and the worker calls `reset()` after each iteration:

```php
final class RequestRegistry implements Lsr\Roadrunner\Lifecycle\ResettableInterface
{
    private array $entries = [];

    public function reset(): void {
        $this->entries = [];
    }
}
```

The extension finds such services by type at compile time. A service that cannot implement the interface (a third-party class) is tagged `roadrunner.reset` instead; the tag value is the method to call and defaults to `reset`:

```neon
services:
    tracyPanel:
        create: App\Debug\Panel
        tags:
            roadrunner.reset: flush   # calls ->flush(); `true` calls ->reset()
```

A tag method wins over the interface method. A tag naming a method the service type does not have fails the container compilation.

- Only services the container has **already created** are reset (`Nette\DI\Container::isCreated()`); a service the request did not use is never instantiated by the reset.
- Resets run after the `WorkerLifecycleHookInterface::afterIteration()` hook, so instrumentation still sees the state of the finished iteration.
- A reset that throws is logged at `error` level with the worker logger, the remaining resets still run, and the response that was already sent is not affected. Because the state of the worker is then unknown, the worker leaves its loop and exits (logged at `warning`), and RoadRunner starts a replacement. Set `reset.stopOnFailure: false` to log and continue instead.
- Built-in resets (`reset.builtin: true`): the debugging statistics of `Lsr\Caching\Cache` (`$hit`, `$miss`, `$loadedKeys`, which only ever grow in a worker) and the ORM identity map (`ModelRepository::clearInstances()`, which the workers already run before each iteration). Cached values, the cache storage, routes and model configuration are never touched. No built-in reset exists for `lsr/db`: connections and their query state are meant to persist, and idle connections are handled by the connection's `autoReconnect` option.

### Memory guard

After each iteration the worker compares `memory_get_usage(true)` with a fraction of PHP's `memory_limit`. When it is above, the worker finishes the current response, logs a `warning` with the usage, threshold and limit in bytes, leaves its loop and exits so RoadRunner starts a fresh worker.

```neon
roadrunner:
    memoryGuard: 0.8     # default; a fraction in (0, 1]; null or false disables
    reset:
        builtin: true    # default
        stopOnFailure: true  # default
```

The guard is disabled when `memory_limit` is `-1` (or `0`). It is a safety net, not a replacement for fixing leaks. Combine it with RoadRunner's own limits in `.rr.yaml`, which also cover leaks in native memory and workers that hang:

```yaml
http:
  pool:
    num_workers: 4
    max_jobs: 1000            # recycle a worker after N requests
    supervisor:
      max_worker_memory: 128  # MB; RoadRunner replaces a bigger worker
      exec_ttl: 60s           # kill a request that runs too long
      ttl: 1h                 # recycle workers regardless of load
```

Mind that `max_worker_memory` is RSS in megabytes while `memory_limit` is the PHP heap; keep `memoryGuard` * `memory_limit` below it. The same options apply to the `jobs.pool`.

Workers created by hand (without the extension) get the same behaviour by calling `setIterationGuard(new IterationGuard(new ServiceResetter($container, ['serviceName' => 'reset']), new MemoryGuard(0.8)))`.

## Logging

**Available since `lsr/roadrunner 0.1.16`.** Check the installed version before using logger setters and the configuration below.

Both built-in workers accept any `Psr\Log\LoggerInterface` through `setLogger(LoggerInterface $logger): static`. Existing constructors are unchanged, including subclasses with their own constructor dependencies:

```php
$httpWorker = new Lsr\Roadrunner\Workers\HttpWorker(
    $error500Handler,
    $error403Handler,
    $error404Handler,
    $error405Handler,
);
$jobsWorker = new Lsr\Roadrunner\Workers\JobsWorker($serializer);

// $logger is an application-owned PSR-3 logger; both workers keep the same instance.
$httpWorker->setLogger($logger);
$jobsWorker->setLogger($logger);
```

Without injection, HTTP and jobs workers lazily create their own `Lsr\Logging\Logger` using runtime `LOG_DIR` and the names `worker` and `worker-jobs`, respectively. Their dated file outputs remain separate. Constructing a worker or compiling the DI container does not initialize these default loggers or require `LOG_DIR`; define it before the first default log write.

The DI extension accepts native Nette service references. For example, to explicitly reuse the application's existing `@logger` for HTTP and use a separately registered PSR logger for jobs:

```neon
roadrunner:
    logger: @logger
    loggers:
        http: null
        jobs: @jobsLogger
```

The application defines `@logger` and `@jobsLogger`; either may be any PSR-3 implementation. Selection is **purpose override, then common `logger`, then the dedicated default**. An omitted or `null` purpose override inherits the common setting rather than disabling logging. With all settings omitted or `null`, the extension never selects the unrelated global `@logger`.

The selected shared services are exposed as `<extension>.logger.http` and `<extension>.logger.jobs` (`roadrunner.logger.http` and `roadrunner.logger.jobs` above). These definitions are not autowired by type, so they do not compete with the application's logger. Both references return the same original instance when configured to select the same service; otherwise their defaults are independent and lazy. No common `<extension>.logger` service is added.

The extension explicitly calls `setLogger()` after application service replacements have been applied, rather than adding constructor arguments. Built-in workers and their subclasses retain this wiring when replacing `worker.http`/`worker.jobs` or selecting a subclass service through `workers.http`/`workers.jobs`. Unrelated custom `Worker` implementations remain valid and manage their own logging; they are not required to implement `setLogger()`.

Each reported exception still emits exactly an `error` summary (`Thrown Exception (<code>): <message>`) followed by a `debug` stack trace, both with empty context. PSR loggers do not need the LSR-specific `exception()` helper. Tracy reporting and HTTP stderr reporting remain separate and unchanged, as do acknowledgement, negative acknowledgement and flush policies. Logging remains synchronous: logger failures can propagate through normal error reporting and prevent subsequent debug/Tracy/stderr output. The existing HTTP post-response cleanup safeguard still catches reporting failures rather than sending a second response. Use a logger with its own failure policy if different behavior is required.

## Background tasks

The task name is the DI service name of its dispatcher, not an arbitrary event label:

1. Implement [`TaskDispatcherInterface`](src/Tasks/TaskDispatcherInterface.php). `getDiName()` returns the registered service name; `process()` accepts the received RoadRunner task and an optional `TaskPayloadInterface` payload.
2. Register that dispatcher in the same application container used by jobs workers.
3. Inject [`TaskProducer`](src/Tasks/TaskProducer.php) and call `push(DispatcherClass::class, $payload)` for immediate dispatch. Use `plan()` followed by `dispatch()` to dispatch a batch. Optional RoadRunner job options can be passed to `push()` or `plan()`.
4. The [jobs worker](src/Workers/JobsWorker.php) resolves the dispatcher by service name and deserializes a nonempty payload. Successful processing is acknowledged if the dispatcher has not already completed the task; failures are negatively acknowledged and logged.

This package does not define the application's retry or dead-letter policy. Configure those policies in the chosen RoadRunner pipeline and make tasks safe to execute more than once.

### Payload safety and serializer configuration

The default [`PhpTaskSerializer`](src/Tasks/Serializers/PhpTaskSerializer.php) uses PHP `unserialize()` with classes allowed. Only trusted producers may submit payloads to queues consumed by this serializer. Do not expose such queues to untrusted input.

Producer and consumer must use compatible serializers and have the same payload classes available. The extension's `jobs.serializer` setting selects the producer serializer, while the jobs worker receives `TaskSerializerInterface` by autowiring. When overriding serialization, configure both sides consistently rather than changing only the producer option. Additional implementations are in [src/Tasks/Serializers](src/Tasks/Serializers).

Request, worker, task-consumption and task-dispatch lifecycle hooks are available for instrumentation; their contracts are in [src/Lifecycle](src/Lifecycle).

## Development

GitHub Actions runs CS, PHPStan and PHPUnit on PHP 8.4 and 8.5. Run the same checks locally:

```shell
composer install --prefer-dist --no-interaction --no-progress
composer cs
vendor/bin/phpstan analyse --no-progress
vendor/bin/phpunit --no-coverage
```

`composer cs` checks coding style without changing files. Run `composer cs:fix` (or `composer cbf`) to apply PHP CS Fixer rules from [.php-cs-fixer.php](.php-cs-fixer.php).

The development manifest requires PHPUnit `^13`; use a current PHP patch release that satisfies its platform requirements. The lifecycle tests use in-process doubles and do not require a running RoadRunner server, Redis or MySQL. CI runs without a coverage driver.

## AI coding assistance

See [LSR Skills](https://github.com/Heroyt/lsr-skills) for AI agent skills for working with the LSR framework.

## License

Licensed under the [MIT License](LICENSE).
