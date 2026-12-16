<?php

declare(strict_types=1);

namespace Nowo\WorkflowBundle\Model;

use InvalidArgumentException;
use Nowo\WorkflowBundle\Event\WorkflowTransitionAppliedEvent;

use function preg_match;
use function sprintf;
use function strlen;

/**
 * Opaque identifier of the actor (user, API client, system job) applying a transition (since 1.15).
 *
 * Given to the transition permission checker and carried by {@see WorkflowTransitionAppliedEvent};
 * the bundle never stores it.
 *
 * Since 2.5 a system actor (a service of the host or the bundle's timer runner, never a person) is built with
 * {@see self::system()}: its {@see $system} flag is true and its id is `system:<name>`. Only code can create one; an
 * actor provider that returns a user identifier `system:…` still yields a user actor (`system` false), so guards,
 * the permission checker and audit listeners tell the two apart by the flag, never by the id.
 */
final readonly class WorkflowActorRef
{
    public const MAX_LENGTH = 255;

    /** Prefix of the id of a system actor (since 2.5). */
    public const SYSTEM_PREFIX = 'system:';

    /** Name of a system actor: lower-case letters, digits, `_`, `.` and `-`, 1 to 64 characters (since 2.5). */
    public const SYSTEM_NAME_PATTERN = '/^[a-z0-9][a-z0-9_.-]{0,63}$/D';

    public string $id;

    /**
     * @param bool $system since 2.5: a system actor (use {@see self::system()})
     *
     * @throws InvalidArgumentException when the id is empty, longer than 255 bytes or holds a control character
     */
    public function __construct(string $id, public bool $system = false)
    {
        if ($id === '' || strlen($id) > self::MAX_LENGTH || preg_match('/[\x00-\x1F\x7F]/', $id) === 1) {
            throw new InvalidArgumentException(sprintf('A workflow actor reference must be 1 to %d bytes without control characters.', self::MAX_LENGTH));
        }
        $this->id = $id;
    }

    /**
     * A system actor named $name (id `system:<name>`, {@see $system} true), since 2.5.
     *
     * @throws InvalidArgumentException when the name does not match {@see self::SYSTEM_NAME_PATTERN}
     */
    public static function system(string $name): self
    {
        if (preg_match(self::SYSTEM_NAME_PATTERN, $name) !== 1) {
            throw new InvalidArgumentException('A system actor name is 1 to 64 lower-case letters, digits, "_", "." or "-".');
        }

        return new self(self::SYSTEM_PREFIX . $name, true);
    }
}
