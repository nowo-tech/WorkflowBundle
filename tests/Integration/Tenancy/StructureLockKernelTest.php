<?php

declare(strict_types=1);

namespace Nowo\WorkflowBundle\Tests\Integration\Tenancy;

use Closure;
use LogicException;
use Nowo\WorkflowBundle\Entity\WorkflowDefinition;
use Nowo\WorkflowBundle\Entity\WorkflowPlace;
use Nowo\WorkflowBundle\Entity\WorkflowTransition;
use Nowo\WorkflowBundle\Enum\WorkflowTimerUnit;
use Nowo\WorkflowBundle\Exception\WorkflowInvalidShapeException;
use Nowo\WorkflowBundle\Exception\WorkflowStructureLockedException;
use Nowo\WorkflowBundle\Model\WorkflowTenant;
use Nowo\WorkflowBundle\Tests\Integration\Tenancy\Domain\LeaveRequest;
use PHPUnit\Framework\Attributes\Test;
use PHPUnit\Framework\TestCase;
use Symfony\Bundle\FrameworkBundle\Console\Application;
use Symfony\Component\Console\Command\Command;
use Symfony\Component\Console\Tester\CommandTester;
use Symfony\Component\Filesystem\Filesystem;

use function array_keys;
use function sort;
use function sys_get_temp_dir;
use function usort;

/**
 * Since 2.5: the per-workflow structure lock (a global template with "lock the structure of tenant copies"): tenants
 * edit labels, conditions, timer delays and the metadata marked editable only; every other edit is refused by the
 * services (publish, save from the editor) and ignored by the editor's read-only fields. Plus the metadata schema at
 * save and publish.
 */
final class StructureLockKernelTest extends TestCase
{
    use TenancyKernelSupport;

    private ?TenancyTestKernel $kernel = null;

    public static function setUpBeforeClass(): void
    {
        (new Filesystem())->remove(sys_get_temp_dir() . TenancyTestKernel::CACHE_ROOT);
    }

    protected function tearDown(): void
    {
        $this->kernel?->shutdown();
        $this->kernel = null;
    }

    /**
     * @return array<string, Closure(WorkflowDefinition): mixed>
     */
    private function forbiddenEdits(): array
    {
        $place      = static fn (WorkflowDefinition $d, string $name): WorkflowPlace => $d->getPlaces()->filter(static fn (WorkflowPlace $p): bool => $p->getName() === $name)->first() ?: throw new LogicException($name);
        $transition = static fn (WorkflowDefinition $d, string $name): WorkflowTransition => $d->getTransitions()->filter(static fn (WorkflowTransition $t): bool => $t->getName() === $name)->first() ?: throw new LogicException($name);

        return [
            'add a place'                       => static fn (WorkflowDefinition $d): WorkflowDefinition => $d->addPlace(new WorkflowPlace('archived', null, 9)),
            'remove a place'                    => static fn (WorkflowDefinition $d): WorkflowDefinition => $d->removePlace($place($d, 'rejected')),
            'rename a place'                    => static fn (WorkflowDefinition $d): WorkflowPlace => $place($d, 'rejected')->setName('refused'),
            'add a transition'                  => static fn (WorkflowDefinition $d): WorkflowDefinition => $d->addTransition(new WorkflowTransition('reopen', ['rejected'], ['requested'])),
            'remove a transition'               => static fn (WorkflowDefinition $d): WorkflowDefinition => $d->removeTransition($transition($d, 'approve')),
            'rename a transition'               => static fn (WorkflowDefinition $d): WorkflowTransition => $transition($d, 'approve')->setName('accept'),
            'rewire the source'                 => static fn (WorkflowDefinition $d): WorkflowTransition => $transition($d, 'approve')->setFromPlaces(['requested']),
            'rewire the target'                 => static fn (WorkflowDefinition $d): WorkflowTransition => $transition($d, 'approve')->setToPlaces(['rejected']),
            'change the initial place'          => static fn (WorkflowDefinition $d): WorkflowDefinition => $d->setInitialPlace('submitted'),
            'make a transition automatic'       => static fn (WorkflowDefinition $d): WorkflowTransition => $transition($d, 'approve')->setAutomatic(true),
            'make a transition manual'          => static fn (WorkflowDefinition $d): WorkflowTransition => $transition($d, 'auto_approve')->setAutomatic(false),
            'change the timer unit'             => static fn (WorkflowDefinition $d): WorkflowTransition => $transition($d, 'escalate')->setTimer(12, WorkflowTimerUnit::Days),
            'remove a timer'                    => static fn (WorkflowDefinition $d): WorkflowTransition => $transition($d, 'escalate')->setTimer(null),
            'add a timer'                       => static fn (WorkflowDefinition $d): WorkflowTransition => $transition($d, 'approve')->setTimer(1),
            'change the permission'             => static fn (WorkflowDefinition $d): WorkflowTransition => $transition($d, 'approve')->setGuardPermission(null),
            'change locked place metadata'      => static fn (WorkflowDefinition $d): WorkflowPlace => $place($d, 'submitted')->setMetadata(['sla_hours' => 24, 'color' => 'blue']),
            'change locked transition metadata' => static fn (WorkflowDefinition $d): WorkflowTransition => $transition($d, 'submit')->setMetadata(['notify' => false, 'topics' => ['a']]),
        ];
    }

    #[Test]
    public function everyStructuralEditOfALockedCopyIsRefused(): void
    {
        $this->kernel = $kernel = self::boot('tenancy-timers');
        $this->seedLockedTemplate($kernel);

        $i = 0;
        foreach ($this->forbiddenEdits() as $label => $edit) {
            $tenant = new WorkflowTenant('org-' . ++$i);
            $draft  = self::versioning($kernel)->cloneTemplate('leave', $tenant);
            self::assertTrue(self::versioning($kernel)->isStructureLocked($draft), $label);
            self::assertTrue(self::versioning($kernel)->isStrictlyLocked($draft), $label);
            $edit($draft);
            self::repository($kernel)->save($draft);
            try {
                self::versioning($kernel)->publish($draft);
                self::fail('Published: ' . $label);
            } catch (WorkflowStructureLockedException $exception) {
                self::assertSame('leave', $exception->workflowSlug, $label);
                self::assertStringContainsString('only labels, conditions, timer delays', $exception->getMessage(), $label);
            }
            self::assertTrue(self::repository($kernel)->find((int) $draft->getId())?->isDraft(), $label);
        }
    }

    #[Test]
    public function labelsConditionsTimerDelaysAndEditableMetadataMayChange(): void
    {
        $this->kernel = $kernel = self::boot('tenancy-timers');
        $this->seedLockedTemplate($kernel);
        $draft = self::versioning($kernel)->cloneTemplate('leave', new WorkflowTenant('org-a'));
        foreach ($draft->getPlaces() as $place) {
            $place->setLabel('Label ' . $place->getName());
            if ($place->getName() === 'submitted') {
                $place->setMetadata(['sla_hours' => 48, 'color' => 'red']);
            }
        }
        foreach ($draft->getTransitions() as $transition) {
            $transition->setLabel('Do ' . $transition->getName())->setLabelKey('leave.' . $transition->getName());
            match ($transition->getName()) {
                'auto_approve' => $transition->setGuardExpression("days <= 5 and type in ['vacation', 'sick']"),
                'escalate'     => $transition->setTimer(36, WorkflowTimerUnit::Hours),
                'submit'       => $transition->setMetadata(['notify' => true, 'topics' => ['a', 'b', 'c']]),
                default        => null,
            };
        }
        self::repository($kernel)->save($draft);

        self::assertTrue(self::versioning($kernel)->publish($draft)->isPublished());
        foreach (self::repository($kernel)->findCurrent('leave', null)?->getPlaces() ?? [] as $place) {
            self::assertNull($place->getLabel(), 'the template is untouched');
        }
    }

    #[Test]
    public function withoutThePerWorkflowLockTheGlobalLockKeepsIts116Meaning(): void
    {
        $this->kernel = $kernel = self::boot('tenancy-timers-locked');
        $this->seedLockedTemplate($kernel, false);
        $draft = self::versioning($kernel)->cloneTemplate('leave', new WorkflowTenant('org-a'));
        self::assertTrue(self::versioning($kernel)->isStructureLocked($draft));
        self::assertFalse(self::versioning($kernel)->isStrictlyLocked($draft));
        foreach ($draft->getTransitions() as $transition) {
            if ($transition->getName() === 'approve') {
                $transition->setAutomatic(true)->setGuardPermission(null);
            }
            if ($transition->getName() === 'escalate') {
                $transition->setTimer(2, WorkflowTimerUnit::Days);
            }
        }
        self::repository($kernel)->save($draft);
        self::assertTrue(self::versioning($kernel)->publish($draft)->isPublished(), 'guards, automatic and timers are not structure');

        $other = self::versioning($kernel)->cloneTemplate('leave', new WorkflowTenant('org-b'));
        $other->addPlace(new WorkflowPlace('archived', null, 9));
        self::repository($kernel)->save($other);
        $this->expectExceptionMessage('its places and transitions must match the global template');
        self::versioning($kernel)->publish($other);
    }

    #[Test]
    public function withoutAnyLockATenantCopyIsFree(): void
    {
        $this->kernel = $kernel = self::boot('tenancy-timers');
        $this->seedLockedTemplate($kernel, false);
        $draft = self::versioning($kernel)->cloneTemplate('leave', new WorkflowTenant('org-a'));
        self::assertFalse(self::versioning($kernel)->isStructureLocked($draft));
        self::assertFalse(self::versioning($kernel)->isStrictlyLocked(self::repository($kernel)->findCurrent('leave', null) ?? throw new LogicException()));
        $draft->addPlace(new WorkflowPlace('archived', null, 9));
        self::repository($kernel)->save($draft);
        self::assertTrue(self::versioning($kernel)->publish($draft)->isPublished());
    }

    #[Test]
    public function aCopyStaysLockedByTheTemplateVersionItCameFrom(): void
    {
        $this->kernel = $kernel = self::boot('tenancy-timers');
        $template     = $this->seedLockedTemplate($kernel);
        $draft        = self::versioning($kernel)->cloneTemplate('leave', new WorkflowTenant('org-a'));

        // The platform publishes a new, unlocked template version: the copy still follows the version it came from.
        $next = self::versioning($kernel)->createDraftOf($template);
        $next->setStructureLocked(false);
        self::repository($kernel)->save($next);
        self::versioning($kernel)->publish($next);
        self::assertTrue(self::versioning($kernel)->isStrictlyLocked($draft));
    }

    #[Test]
    public function publishingChecksTheMetadataSchema(): void
    {
        $this->kernel = $kernel = self::boot('tenancy-timers');
        $template     = $this->seedLockedTemplate($kernel, false, publish: false);
        foreach ($template->getPlaces() as $place) {
            if ($place->getName() === 'submitted') {
                $place->setMetadata(['sla_hours' => 0, 'unknown' => 'x']);
            }
        }
        self::repository($kernel)->save($template);
        try {
            self::versioning($kernel)->publish($template);
            self::fail('Invalid metadata published.');
        } catch (WorkflowInvalidShapeException $exception) {
            self::assertSame(['Place "submitted": Unknown metadata key "unknown".', 'Place "submitted": "sla_hours" must be between 1 and ∞.'], $exception->violations);
        }

        // nowo:workflow:lint lists it too.
        $lint = new CommandTester((new Application($kernel))->find('nowo:workflow:lint'));
        self::assertSame(Command::FAILURE, $lint->execute([]));
        self::assertStringContainsString('Unknown metadata key "unknown"', $lint->getDisplay());
    }

    #[Test]
    public function theEditorEnforcesTheLockServerSide(): void
    {
        $this->kernel = $kernel = self::boot('tenancy-timers');
        $this->seedLockedTemplate($kernel);
        $draft = self::versioning($kernel)->cloneTemplate('leave', new WorkflowTenant('org-a'));
        $id    = (int) $draft->getId();

        $page = (string) self::send($kernel, self::ui('org-a', '/definitions/' . $id . '/edit/transitions'), 'admin-org-a')->getContent();
        self::assertStringContainsString('workflow-structure-locked', $page);
        self::assertStringNotContainsString('data-collection-add', $page);
        self::assertStringNotContainsString('[structureLocked]', (string) self::send($kernel, self::ui('org-a', '/definitions/' . $id . '/edit/general'), 'admin-org-a')->getContent(), 'only global templates lock copies');

        // The browser sends every field changed: only labels, the condition, the delay and editable metadata stick.
        // The editor lists the transitions by name (the mapping's order-by), as stored.
        $ordered = $draft->getTransitions()->toArray();
        usort($ordered, static fn (WorkflowTransition $a, WorkflowTransition $b): int => $a->getName() <=> $b->getName());
        $transitions = [];
        foreach ($ordered as $index => $transition) {
            $transitions[$index] = [
                'name'            => 'hacked_' . $index,
                'label'           => 'Do ' . $transition->getName(),
                'fromPlaces'      => ['approved'],
                'toPlaces'        => ['rejected'],
                'guardPermission' => 'hacked',
                'guardExpression' => $transition->getName() === 'auto_approve' ? 'days <= 4' : '',
                'automatic'       => '1',
                'timerDelay'      => $transition->getName() === 'escalate' ? '30' : '',
                'timerUnit'       => 'days',
                'metadata'        => ['topics' => "x\ny", 'notify' => '1'],
            ];
        }
        $saved = self::send($kernel, self::ui('org-a', '/definitions/' . $id . '/edit/transitions'), 'admin-org-a', 'POST', ['workflow_definition_form' => ['transitions' => $transitions, '_token' => self::csrf($kernel, 'workflow_definition_form')]]);
        self::assertSame(302, $saved->getStatusCode(), (string) $saved->getContent());

        $reloaded = self::repository($kernel)->find($id) ?? throw new LogicException();
        $byName   = [];
        foreach ($reloaded->getTransitions() as $transition) {
            $byName[$transition->getName()] = $transition;
        }
        self::assertSame(['approve', 'auto_approve', 'escalate', 'submit'], $this->sortedKeys($byName));
        self::assertSame('Do approve', $byName['approve']->getLabel());
        self::assertSame('leave.approve', $byName['approve']->getGuardPermission());
        self::assertFalse($byName['approve']->isAutomatic());
        self::assertSame('days <= 4', $byName['auto_approve']->getGuardExpression());
        self::assertSame([30, WorkflowTimerUnit::Hours], [$byName['escalate']->getTimerDelay(), $byName['escalate']->getTimerUnit()]);
        self::assertSame(['notify' => true, 'topics' => ['x', 'y']], $byName['submit']->getMetadata());
        self::assertTrue(self::versioning($kernel)->publish($reloaded)->isPublished());

        // A copy that diverged another way (host code) cannot be saved from the editor either: 422, nothing stored.
        $other = self::versioning($kernel)->cloneTemplate('leave', new WorkflowTenant('org-b'));
        $other->addPlace(new WorkflowPlace('archived', null, 9));
        self::repository($kernel)->save($other);
        $otherId = (int) $other->getId();
        $refused = self::send($kernel, self::ui('org-b', '/definitions/' . $otherId . '/edit/places'), 'admin-org-b', 'POST', ['workflow_definition_form' => [
            'places' => [['label' => 'New label']],
            '_token' => self::csrf($kernel, 'workflow_definition_form'),
        ]]);
        self::assertSame(422, $refused->getStatusCode());
        self::assertStringContainsString('cannot be changed here', (string) $refused->getContent());
    }

    #[Test]
    public function aGlobalTemplateLocksItsCopiesFromTheEditor(): void
    {
        $this->kernel = $kernel = self::boot('tenancy-timers');
        $template     = $this->seedLockedTemplate($kernel, false, publish: false);
        $id           = (int) $template->getId();

        $page = (string) self::send($kernel, self::ui('global', '/definitions/' . $id . '/edit/general'), 'root')->getContent();
        self::assertStringContainsString('[structureLocked]', $page);
        $saved = self::send($kernel, self::ui('global', '/definitions/' . $id . '/edit/general'), 'root', 'POST', ['workflow_definition_form' => [
            'name'            => 'Leave approval', 'initialPlace' => 'requested', 'type' => 'state_machine', 'subjectClass' => LeaveRequest::class,
            'markingProperty' => 'status', 'enabled' => '1', 'priority' => '0', 'structureLocked' => '1', '_token' => self::csrf($kernel, 'workflow_definition_form'),
        ]]);
        self::assertSame(302, $saved->getStatusCode(), (string) $saved->getContent());
        self::assertTrue(self::repository($kernel)->find($id)?->isStructureLocked());

        // Timer and metadata fields of the editor (timers enabled, a schema configured).
        $transitions = (string) self::send($kernel, self::ui('global', '/definitions/' . $id . '/edit/transitions'), 'root')->getContent();
        self::assertStringContainsString('[timerDelay]', $transitions);
        self::assertStringContainsString('[timerUnit]', $transitions);
        self::assertStringContainsString('[metadata][topics]', $transitions);
        $places = (string) self::send($kernel, self::ui('global', '/definitions/' . $id . '/edit/places'), 'root')->getContent();
        self::assertStringContainsString('[metadata][sla_hours]', $places);
    }

    /**
     * @param array<string, mixed> $map
     *
     * @return list<string>
     */
    private function sortedKeys(array $map): array
    {
        $keys = array_keys($map);
        sort($keys);

        return $keys;
    }

    /**
     * The global "leave" template with a per-workflow lock (by default), timers and metadata.
     */
    private function seedLockedTemplate(TenancyTestKernel $kernel, bool $locked = true, bool $publish = true): WorkflowDefinition
    {
        $definition = new WorkflowDefinition('Leave approval', 'leave', 'requested', LeaveRequest::class);
        if (!$publish) {
            $definition->startAsDraft(null);
        }
        $definition->setStructureLocked($locked);
        foreach (['requested', 'submitted', 'escalated', 'approved', 'rejected'] as $index => $name) {
            $place = new WorkflowPlace($name, null, $index);
            if ($name === 'submitted') {
                $place->setMetadata(['sla_hours' => 24, 'color' => 'red']);
            }
            $definition->addPlace($place);
        }
        $definition->addTransition((new WorkflowTransition('submit', ['requested'], ['submitted']))->setMetadata(['notify' => true, 'topics' => ['a']]));
        $definition->addTransition((new WorkflowTransition('approve', ['submitted'], ['approved']))->setGuardPermission('leave.approve'));
        $definition->addTransition((new WorkflowTransition('auto_approve', ['submitted'], ['approved']))->setAutomatic(true)->setGuardExpression('days <= 2'));
        $definition->addTransition((new WorkflowTransition('escalate', ['submitted'], ['escalated']))->setTimer(12, WorkflowTimerUnit::Hours));
        self::repository($kernel)->save($definition);

        return $definition;
    }
}
