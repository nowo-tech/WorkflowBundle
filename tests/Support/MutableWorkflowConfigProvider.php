<?php

declare(strict_types=1);

namespace Nowo\WorkflowBundle\Tests\Support;

use Nowo\WorkflowBundle\Settings\WorkflowConfig;
use Nowo\WorkflowBundle\Settings\WorkflowConfigProviderInterface;

/**
 * Host-style provider whose value changes while the container stays alive (REQ-RUNTIME-004 worker tests).
 */
final class MutableWorkflowConfigProvider implements WorkflowConfigProviderInterface
{
    public function __construct(
        public WorkflowConfig $config = new WorkflowConfig(),
    ) {
    }

    public function current(): WorkflowConfig
    {
        return $this->config;
    }
}
