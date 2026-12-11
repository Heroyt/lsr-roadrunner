<?php

declare(strict_types=1);

namespace Lsr\Roadrunner\Lifecycle\Resetters;

use Lsr\Orm\ModelRepository;
use Lsr\Roadrunner\Lifecycle\ResettableInterface;

/**
 * Releases the ORM identity map of the finished iteration.
 *
 * The workers already clear it before every iteration; clearing it afterwards frees the models while the worker
 * idles. Model configuration (primary keys, column types, factories) is kept.
 */
final class ModelRepositoryResetter implements ResettableInterface
{
    public function reset(): void {
        ModelRepository::clearInstances();
    }
}
