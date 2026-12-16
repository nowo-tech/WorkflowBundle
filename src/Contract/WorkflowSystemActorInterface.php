<?php

declare(strict_types=1);

namespace Nowo\WorkflowBundle\Contract;

use InvalidArgumentException;
use Nowo\WorkflowBundle\Event\WorkflowTransitionAppliedEvent;
use Nowo\WorkflowBundle\Model\WorkflowActorRef;

/**
 * Port (since 2.5): apply transitions as a system actor, a service of the host that is not a person (a mailer, an
 * import, a scheduled job). While the operation runs, the bundle's current actor is that system actor instead of the
 * actor provider's: the permission checker gets it ({@see WorkflowActorRef::$system} true), conditions read
 * `system_actor == true`, and {@see WorkflowTransitionAppliedEvent} carries its id and
 * `systemActor` true. The timer runner uses it for timed transitions.
 *
 * Nesting is allowed (the innermost actor wins); the previous actor is always restored, also when the operation
 * throws. Nothing is kept after the call (FrankenPHP worker mode, kernel reset false).
 */
interface WorkflowSystemActorInterface
{
    /**
     * Runs $operation with $actor as the current actor and returns its result.
     *
     * @template T
     *
     * @param callable(): T $operation
     *
     * @throws InvalidArgumentException when $actor is not a system actor ({@see WorkflowActorRef::system()})
     *
     * @return T
     */
    public function runAs(WorkflowActorRef $actor, callable $operation): mixed;

    /**
     * The system actor of the operation running now, or null outside one.
     */
    public function current(): ?WorkflowActorRef;
}
