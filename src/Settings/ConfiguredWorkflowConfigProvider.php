<?php

declare(strict_types=1);

namespace Nowo\WorkflowBundle\Settings;

/**
 * {@see WorkflowConfigProviderInterface} that overrides nothing: every setting comes from the bundle configuration (and the
 * `%env()%` values in it), the previous behaviour. The default unless the host opts in to
 * `runtime_settings.source: instance_settings` or aliases the port to its own provider.
 *
 * Immutable and stateless: worker-safe.
 */
final readonly class ConfiguredWorkflowConfigProvider implements WorkflowConfigProviderInterface
{
    private WorkflowConfig $config;

    public function __construct()
    {
        $this->config = new WorkflowConfig();
    }

    /**
     * No override.
     */
    public function current(): WorkflowConfig
    {
        return $this->config;
    }
}
