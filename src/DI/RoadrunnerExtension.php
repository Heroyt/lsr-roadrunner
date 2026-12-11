<?php

declare(strict_types=1);

namespace Lsr\Roadrunner\DI;

use Lsr\Caching\Cache;
use Lsr\Logging\Logger;
use Lsr\Roadrunner\ErrorHandlers\Http403ErrorHandler;
use Lsr\Roadrunner\ErrorHandlers\Http404ErrorHandler;
use Lsr\Roadrunner\ErrorHandlers\Http405ErrorHandler;
use Lsr\Roadrunner\ErrorHandlers\Http500ErrorHandler;
use Lsr\Roadrunner\Lifecycle\IterationGuard;
use Lsr\Roadrunner\Lifecycle\MemoryGuard;
use Lsr\Roadrunner\Lifecycle\ResettableInterface;
use Lsr\Roadrunner\Lifecycle\Resetters\CacheStatisticsResetter;
use Lsr\Roadrunner\Lifecycle\Resetters\ModelRepositoryResetter;
use Lsr\Roadrunner\Lifecycle\ServiceResetter;
use Lsr\Roadrunner\Server;
use Lsr\Roadrunner\Tasks\Serializers\PhpTaskSerializer;
use Lsr\Roadrunner\Tasks\Serializers\TaskSerializerInterface;
use Lsr\Roadrunner\Tasks\TaskProducer;
use Lsr\Roadrunner\Workers\HttpWorker;
use Lsr\Roadrunner\Workers\JobsWorker;
use Lsr\Roadrunner\Workers\Worker;
use Nette;
use Nette\DI\CompilerExtension;
use Nette\DI\Container;
use Nette\DI\Definitions\Reference;
use Nette\DI\Definitions\ServiceDefinition;
use Nette\DI\Definitions\Statement;
use Nette\DI\InvalidConfigurationException;
use Nette\PhpGenerator\Literal;
use Nette\Schema\Expect;
use Psr\Log\LoggerInterface;
use Spiral\Goridge\RPC\MultiRPC;
use Spiral\Goridge\RPC\RPC;
use Spiral\RoadRunner\Environment;
use Spiral\RoadRunner\Jobs\Jobs;
use Spiral\RoadRunner\Jobs\Queue;
use stdClass;

/**
 * @property-read object{
 *     workers: array<string,Worker|string>,
 *     logger: string|null,
 *     loggers: object{http: string|null, jobs: string|null},
 *     rpc: object{host: string, port: int},
 *     jobs: object{queue: string, serializer: TaskSerializerInterface|string},
 *     memoryGuard: float|int|false|null,
 *     reset: object{builtin: bool, stopOnFailure: bool}
 *  }&stdClass $config
 */
class RoadrunnerExtension extends CompilerExtension
{
    /** Tag of services that are reset after every iteration; the value is an optional method name. */
    public const string TAG_RESET = 'roadrunner.reset';
    private const string DEFAULT_RESET_METHOD = 'reset';

    public function getConfigSchema(): Nette\Schema\Schema {
        return Expect::structure(
            [
                'logger'  => Expect::string()->pattern('@.+')->nullable(),
                'loggers' => Expect::structure(
                    [
                        'http' => Expect::string()->pattern('@.+')->nullable(),
                        'jobs' => Expect::string()->pattern('@.+')->nullable(),
                    ],
                ),
                'workers' => Expect::arrayOf(
                    Expect::anyOf(Expect::type(Worker::class), Expect::string()),
                    Expect::string(),
                )->default(
                    [
                        Environment\Mode::MODE_HTTP => '@' . $this->prefix('worker.http'),
                        Environment\Mode::MODE_JOBS => '@' . $this->prefix('worker.jobs'),
                    ],
                ),
                'rpc'     => Expect::structure(
                    [
                        'host' => Expect::string('tcp://localhost'),
                        'port' => Expect::int(6001),
                    ],
                ),
                'memoryGuard' => Expect::anyOf(
                    Expect::float()->min(0.0001)->max(1.0),
                    false,
                    null,
                )->default(0.8),
                'reset'   => Expect::structure(
                    [
                        'builtin'       => Expect::bool(true),
                        'stopOnFailure' => Expect::bool(true),
                    ],
                ),
                'jobs'    => Expect::structure(
                    [
                        'queue'      => Expect::string('tasks'),
                        'serializer' => Expect::type(TaskSerializerInterface::class . '|string')->default(
                            '@' . $this->prefix('tasks.serializer'),
                        ),
                    ],
                ),
            ],
        );
    }

    public function loadConfiguration(): void {
        $builder = $this->getContainerBuilder();

        foreach (['http' => 'worker', 'jobs' => 'worker-jobs'] as $purpose => $fileName) {
            $logger = $builder->addDefinition($this->prefix('logger.' . $purpose))
                ->setAutowired(false);
            $reference = $this->config->loggers->$purpose ?? $this->config->logger;
            if ($reference !== null) {
                $logger->setType(LoggerInterface::class)
                    ->setFactory(new Reference(substr($reference, 1)));
            } else {
                $logger->setFactory(Logger::class, [new Literal('\LOG_DIR'), $fileName]);
                $logger->lazy = true;
            }
        }

        // Http error handlers
        $builder->addDefinition($this->prefix('httpErrorHandler.500'))
            ->setType(Http500ErrorHandler::class)
            ->setTags(['lsr' => true, 'roadrunner' => true, 'http' => true]);
        $builder->addDefinition($this->prefix('httpErrorHandler.404'))
            ->setType(Http404ErrorHandler::class)
            ->setTags(['lsr' => true, 'roadrunner' => true, 'http' => true]);
        $builder->addDefinition($this->prefix('httpErrorHandler.405'))
            ->setType(Http405ErrorHandler::class)
            ->setTags(['lsr' => true, 'roadrunner' => true, 'http' => true]);
        $builder->addDefinition($this->prefix('httpErrorHandler.403'))
            ->setType(Http403ErrorHandler::class)
            ->setTags(['lsr' => true, 'roadrunner' => true, 'http' => true]);

        // Workers
        $builder->addDefinition($this->prefix('worker.http'))
            ->setType(HttpWorker::class)
            ->setFactory(
                HttpWorker::class,
                [
                    '@' . $this->prefix('httpErrorHandler.500'),
                    '@' . $this->prefix('httpErrorHandler.403'),
                    '@' . $this->prefix('httpErrorHandler.404'),
                    '@' . $this->prefix('httpErrorHandler.405'),
                ],
            )
            ->setTags(['lsr' => true, 'roadrunner' => true, 'http' => true]);
        $builder->addDefinition($this->prefix('worker.jobs'))
            ->setType(JobsWorker::class)
            ->setTags(['lsr' => true, 'roadrunner' => true, 'jobs' => true]);


        // Per-iteration housekeeping; the reset services are filled in beforeCompile()
        $builder->addDefinition($this->prefix('reset.services'))
            ->setType(ServiceResetter::class)
            ->setFactory(ServiceResetter::class, ['@' . Container::class])
            ->setAutowired(false)
            ->setTags(['lsr' => true, 'roadrunner' => true]);
        $builder->addDefinition($this->prefix('iterationGuard'))
            ->setType(IterationGuard::class)
            ->setFactory(
                IterationGuard::class,
                [
                    '@' . $this->prefix('reset.services'),
                    $this->config->memoryGuard === null || $this->config->memoryGuard === false
                        ? null
                        : new Statement(MemoryGuard::class, [(float) $this->config->memoryGuard]),
                    $this->config->reset->stopOnFailure,
                ],
            )
            ->setAutowired(false)
            ->setTags(['lsr' => true, 'roadrunner' => true]);

        // Main server
        $builder->addDefinition($this->prefix('server'))
            ->setType(Server::class)
            ->setFactory(
                Server::class,
                [
                    $this->config->workers,
                ],
            )
            ->setTags(['lsr' => true, 'roadrunner' => true]);

        // RPC
        $rpcConnection = $this->config->rpc->host . ':' . $this->config->rpc->port;
        $builder->addDefinition($this->prefix('rpc'))
            ->setType(RPC::class)
            ->setFactory(
                [RPC::class, 'create'],
                [$rpcConnection],
            )
            ->setTags(['lsr' => true, 'roadrunner' => true, 'rpc' => true]);
        $builder->addDefinition($this->prefix('asyncRpc'))
            ->setType(MultiRPC::class)
            ->setFactory(
                [MultiRPC::class, 'create'],
                [$rpcConnection],
            )
            ->setTags(['lsr' => true, 'roadrunner' => true]);

        // Jobs
        $builder->addDefinition($this->prefix('jobs'))
            ->setType(Jobs::class)
            ->setFactory(
                Jobs::class,
                [
                    '@' . $this->prefix('rpc'),
                ],
            )
            ->setTags(['lsr' => true, 'roadrunner' => true, 'jobs' => true]);
        $builder->addDefinition($this->prefix('queue'))
            ->setType(Queue::class)
            ->setFactory(
                ['@' . $this->prefix('jobs'), 'connect'],
                [
                    $this->config->jobs->queue,
                ],
            )
            ->setTags(['lsr' => true, 'roadrunner' => true, 'jobs' => true]);
        $builder->addDefinition($this->prefix('tasks.serializer'))
            ->setType(TaskSerializerInterface::class)
            ->setFactory(PhpTaskSerializer::class)
            ->setTags(['lsr' => true, 'roadrunner' => true, 'jobs' => true]);
        $builder->addDefinition($this->prefix('tasks.producer'))
            ->setType(TaskProducer::class)
            ->setFactory(
                TaskProducer::class,
                [
                    '@' . $this->prefix('queue'),
                    $this->config->jobs->serializer,
                ],
            )
            ->setTags(['lsr' => true, 'roadrunner' => true, 'jobs' => true]);
    }

    public function beforeCompile(): void {
        $builder = $this->getContainerBuilder();
        $this->configureResetter();
        foreach (['http' => HttpWorker::class, 'jobs' => JobsWorker::class] as $purpose => $type) {
            $names = [$this->prefix('worker.' . $purpose)];
            $configuredWorker = $this->config->workers[$purpose] ?? null;
            if (is_string($configuredWorker) && str_starts_with($configuredWorker, '@')) {
                $names[] = substr($configuredWorker, 1);
            }

            foreach (array_unique($names) as $name) {
                $worker = $builder->getDefinition($name);
                if (
                    $worker instanceof ServiceDefinition
                    && is_a($worker->getType() ?? '', $type, true)
                ) {
                    // Inject after application replacements without changing their constructors.
                    $worker->addSetup('setLogger', [new Reference($this->prefix('logger.' . $purpose))]);
                    $worker->addSetup('setIterationGuard', [new Reference($this->prefix('iterationGuard'))]);
                }
            }
        }
    }

    /**
     * Collects the services reset after each iteration: every service implementing {@see ResettableInterface}
     * and every service tagged {@see self::TAG_RESET}. An explicit tag method wins over the interface.
     */
    private function configureResetter(): void {
        $builder = $this->getContainerBuilder();

        /** @var array<string,non-empty-string> $services */
        $services = [];
        foreach (array_keys($builder->findByType(ResettableInterface::class)) as $name) {
            $services[(string) $name] = self::DEFAULT_RESET_METHOD;
        }

        foreach ($builder->findByTag(self::TAG_RESET) as $name => $value) {
            $method = is_string($value) && $value !== '' ? $value : self::DEFAULT_RESET_METHOD;
            $type = $builder->getDefinition((string) $name)->getType();
            if ($type !== null && ! method_exists($type, $method)) {
                throw new InvalidConfigurationException(
                    sprintf(
                        "Service '%s' is tagged '%s', but %s has no method %s().",
                        $name,
                        self::TAG_RESET,
                        $type,
                        $method,
                    ),
                );
            }
            $services[(string) $name] = $method;
        }

        $always = [];
        if ($this->config->reset->builtin) {
            if (
                class_exists(Cache::class)
                && property_exists(Cache::class, 'loadedKeys')
                && property_exists(Cache::class, 'hit')
                && property_exists(Cache::class, 'miss')
            ) {
                $always[] = new Statement(CacheStatisticsResetter::class);
            }
            $always[] = new Statement(ModelRepositoryResetter::class);
        }

        $definition = $builder->getDefinition($this->prefix('reset.services'));
        assert($definition instanceof ServiceDefinition);
        $definition->setFactory(ServiceResetter::class, ['@' . Container::class, $services, $always]);
    }

}
