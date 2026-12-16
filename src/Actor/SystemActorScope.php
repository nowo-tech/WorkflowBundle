<?php

declare(strict_types=1);

namespace Nowo\WorkflowBundle\Actor;

use InvalidArgumentException;
use Nowo\WorkflowBundle\Contract\WorkflowSystemActorInterface;
use Nowo\WorkflowBundle\Model\WorkflowActorRef;
use Symfony\Contracts\Service\ResetInterface;

use function array_pop;
use function count;

/**
 * The bundle's {@see WorkflowSystemActorInterface} (since 2.5): a stack of the system actors of the operations running
 * now. Every entry is removed when its operation ends (`finally`), and `kernel.reset` empties it: nothing outlives a
 * call in a worker.
 *
 * @internal hosts use the interface
 */
final class SystemActorScope implements WorkflowSystemActorInterface, ResetInterface
{
    /** @var list<WorkflowActorRef> */
    // @igor-ignore - Actors of the operations running now; popped in finally, emptied on kernel.reset.
    private array $stack = [];

    public function runAs(WorkflowActorRef $actor, callable $operation): mixed
    {
        if (!$actor->system) {
            throw new InvalidArgumentException('Only a system actor (WorkflowActorRef::system()) can be run as.');
        }
        $depth         = count($this->stack);
        $this->stack[] = $actor;
        try {
            return $operation();
        } finally {
            while (count($this->stack) > $depth) {
                array_pop($this->stack);
            }
        }
    }

    public function current(): ?WorkflowActorRef
    {
        return $this->stack === [] ? null : $this->stack[count($this->stack) - 1];
    }

    public function reset(): void
    {
        $this->stack = [];
    }
}
