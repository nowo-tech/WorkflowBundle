<?php

declare(strict_types=1);

namespace Nowo\WorkflowBundle\Tenancy;

use Nowo\WorkflowBundle\Entity\WorkflowDefinition;
use Nowo\WorkflowBundle\Exception\WorkflowStructureLockedException;
use Nowo\WorkflowBundle\Metadata\WorkflowMetadataSchema;
use Nowo\WorkflowBundle\Repository\WorkflowDefinitionRepository;

/**
 * `tenancy.lock_clone_structure` (since 1.16): a tenant definition of a slug that has a global template (a clone, or a
 * tenant definition published before the template existed) keeps the template's structure, see
 * {@see WorkflowDefinition::structure()} (initial place, place names, transitions with their `from` / `to` places;
 * labels, guards, conditions and the automatic flag are not part of it).
 *
 * Checked when a draft is published, reinstated or cloned published ({@see assertAllowed()}) and every time a tenant
 * version is resolved ({@see violates()}, audit OD M3): a version that diverged (published before the lock was turned
 * on, or before the template existed) is not used for new subjects. Stateless.
 *
 * Since 2.5 a global template can lock its own tenant copies ({@see WorkflowDefinition::isStructureLocked()}), with or
 * without the global option. That per-workflow lock is strict ({@see WorkflowDefinition::strictStructure()}): on top of
 * the structure it keeps each transition's kind (automatic, timer and its unit), its permission guard and the metadata
 * keys the schema does not mark `editable_when_locked`; tenants edit labels, conditions and timer delays only.
 *
 * @internal
 */
final readonly class CloneStructureLock
{
    public function __construct(
        private WorkflowDefinitionRepository $repository,
        private bool $enabled = false,
        private WorkflowMetadataSchema $schema = new WorkflowMetadataSchema(),
    ) {
    }

    public function enabled(): bool
    {
        return $this->enabled;
    }

    public function isLocked(WorkflowDefinition $definition): bool
    {
        if ($definition->getTenantKey() === '') {
            return false;
        }
        if ($this->isStrict($definition)) {
            return true;
        }
        if (!$this->enabled) {
            return false;
        }

        return $definition->isTemplateClone() || $this->repository->existsInScope($definition->getSlug(), null);
    }

    /**
     * Whether the global template of this tenant definition locks its copies (since 2.5): the template version it was
     * cloned from, or the current one, has {@see WorkflowDefinition::isStructureLocked()}.
     */
    public function isStrict(WorkflowDefinition $definition): bool
    {
        if ($definition->getTenantKey() === '') {
            return false;
        }
        $current = $this->repository->findCurrent($definition->getSlug(), null);
        if ($current?->isStructureLocked() === true) {
            return true;
        }
        $version = $definition->getTemplateVersion();
        $source  = $version !== null && $version !== $current?->getVersion() ? $this->repository->findVersion($definition->getSlug(), null, $version) : null;

        return $source?->isStructureLocked() === true;
    }

    /**
     * The template version a locked definition is compared with: the one it was cloned from, else the current one.
     */
    public function reference(WorkflowDefinition $definition): ?WorkflowDefinition
    {
        $slug    = $definition->getSlug();
        $version = $definition->getTemplateVersion();

        return ($version !== null ? $this->repository->findVersion($slug, null, $version) : null) ?? $this->repository->findCurrent($slug, null);
    }

    /**
     * @throws WorkflowStructureLockedException
     */
    public function assertAllowed(WorkflowDefinition $definition): void
    {
        if (!$this->isLocked($definition)) {
            return;
        }
        $template = $this->reference($definition);
        if (!$template instanceof WorkflowDefinition) {
            throw new WorkflowStructureLockedException($definition->getSlug(), 'its global template is gone');
        }
        $strict = $this->isStrict($definition);
        if ($this->shape($template, $strict) !== $this->shape($definition, $strict)) {
            throw new WorkflowStructureLockedException($definition->getSlug(), $strict ? 'only labels, conditions, timer delays and the editable metadata may differ from the global template' : 'its places and transitions must match the global template');
        }
    }

    /**
     * Whether a stored tenant version breaks the lock (runtime check): locked, a template to compare with, and another
     * structure. Without any template there is nothing the tenant version could fall back to: not a violation here.
     */
    public function violates(WorkflowDefinition $definition): bool
    {
        if (!$this->isLocked($definition)) {
            return false;
        }
        $template = $this->reference($definition);

        if (!$template instanceof WorkflowDefinition) {
            return false;
        }
        $strict = $this->isStrict($definition);

        return $this->shape($template, $strict) !== $this->shape($definition, $strict);
    }

    /**
     * What a lock compares: the strict structure for a per-workflow lock, else the 1.16 structure.
     *
     * @return array<string, mixed>
     */
    private function shape(WorkflowDefinition $definition, bool $strict): array
    {
        if ($strict) {
            return $definition->strictStructure($this->schema->lockedKeys(WorkflowMetadataSchema::SCOPE_PLACE), $this->schema->lockedKeys(WorkflowMetadataSchema::SCOPE_TRANSITION));
        }

        return $definition->structure();
    }
}
