<?php

declare(strict_types=1);

namespace Nowo\WorkflowBundle\Settings;

use Nowo\InstanceSettingsBundle\Section\AbstractSettingsSection;
use Nowo\InstanceSettingsBundle\Section\SettingField;
use Symfony\Component\Validator\Constraints\Range;

/**
 * The `workflow` Instance Settings section (REQ-RUNTIME-004): the runtime settings of {@see WorkflowSettings} that may come
 * from the database. Registered only with `runtime_settings.source: instance_settings`. A field left empty keeps the
 * configured value ({@see InstanceSettingsWorkflowConfigProvider}). The constraints match the clamp of {@see WorkflowConfig}.
 */
final class WorkflowRuntimeSettingsSection extends AbstractSettingsSection
{
    /**
     * `workflow`.
     */
    public function getName(): string
    {
        return WorkflowSettings::SECTION;
    }

    /**
     * Title key.
     */
    public function getLabel(): string
    {
        return 'settings.workflow.label';
    }

    /**
     * Translation domain of the bundle.
     */
    public function getTranslationDomain(): string
    {
        return 'NowoWorkflowBundle';
    }

    /**
     * Intro key.
     */
    public function getIntro(): string
    {
        return 'settings.workflow.intro';
    }

    /**
     * UiKit icon.
     */
    public function getIcon(): string
    {
        return 'tabler:list-details';
    }

    /**
     * Fields in form order.
     *
     * @return iterable<SettingField>
     */
    public function getFields(): iterable
    {
        yield SettingField::int(WorkflowSettings::LIST_PAGE_SIZE, null, 'settings.workflow.list_page_size', constraints: [new Range(min: WorkflowConfig::MIN_LIST_PAGE_SIZE, max: WorkflowConfig::MAX_LIST_PAGE_SIZE)]);
    }
}
