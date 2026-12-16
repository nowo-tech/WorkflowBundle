<?php

declare(strict_types=1);

namespace Nowo\WorkflowBundle\Tests\Unit\Form;

use Nowo\WorkflowBundle\Entity\WorkflowMatchRule;
use Nowo\WorkflowBundle\Entity\WorkflowPlace;
use Nowo\WorkflowBundle\Entity\WorkflowTransition;
use Nowo\WorkflowBundle\Enum\WorkflowTimerUnit;
use Nowo\WorkflowBundle\Form\PlaceMultiSelectType;
use Nowo\WorkflowBundle\Form\WorkflowMatchRuleType;
use Nowo\WorkflowBundle\Form\WorkflowMetadataType;
use Nowo\WorkflowBundle\Form\WorkflowPlaceType;
use Nowo\WorkflowBundle\Form\WorkflowTransitionType;
use Nowo\WorkflowBundle\Metadata\WorkflowMetadataSchema;
use Nowo\WorkflowBundle\Tests\Support\FormKitTestSupport;
use ReflectionMethod;
use Symfony\Component\Form\Extension\Core\Type\TextType;
use Symfony\Component\Form\Extension\Validator\ValidatorExtension;
use Symfony\Component\Form\Test\TypeTestCase;
use Symfony\Component\Validator\Validation;

use function json_encode;

final class WorkflowFormTypesTest extends TypeTestCase
{
    /**
     * @return list<object>
     */
    protected function getTypes(): array
    {
        return [
            FormKitTestSupport::withMerger(new WorkflowPlaceType()),
            FormKitTestSupport::withMerger(new WorkflowMatchRuleType()),
            FormKitTestSupport::withMerger(new WorkflowTransitionType()),
            FormKitTestSupport::withMerger(new PlaceMultiSelectType()),
            FormKitTestSupport::withMerger(new WorkflowMetadataType()),
        ];
    }

    protected function getExtensions(): array
    {
        return [new ValidatorExtension(Validation::createValidator())];
    }

    /**
     * 1.16 (audit OD L2): label key and domain are identifiers; the domain is one of tenancy.label_domains.
     */
    public function testLabelTranslationFieldsAreIdentifiersAndTheDomainIsAllowListed(): void
    {
        $cases = [
            [['labelKey' => 'workflow.leave.approved', 'labelDomain' => 'workflows'], true],
            [['labelKey' => 'workflow.leave.approved', 'labelDomain' => ''], true],
            [['labelKey' => 'bad key<script>', 'labelDomain' => 'messages'], false],
            [['labelKey' => 'ok', 'labelDomain' => 'security'], false],
            [['labelKey' => 'ok', 'labelDomain' => 'bad domain'], false],
        ];
        foreach ($cases as [$fields, $valid]) {
            $form = $this->factory->create(WorkflowPlaceType::class, new WorkflowPlace('initial'));
            $form->submit(['name' => 'draft', 'label' => 'Draft', 'sortOrder' => 0] + $fields);
            self::assertSame($valid, $form->isValid(), (string) json_encode($fields));
        }

        $form = $this->factory->create(WorkflowTransitionType::class, new WorkflowTransition('t', [], []), ['label_domains' => ['security']]);
        $form->submit(['name' => 't', 'labelKey' => 'ok', 'labelDomain' => 'security']);
        self::assertTrue($form->get('labelDomain')->isValid(), 'a host allow-list');
    }

    public function testWorkflowPlaceTypeSubmit(): void
    {
        $place = new WorkflowPlace('initial');
        $form  = $this->factory->create(WorkflowPlaceType::class, $place);
        $form->submit([
            'name'      => 'draft',
            'label'     => 'Draft',
            'sortOrder' => 1,
        ]);

        self::assertTrue($form->isSynchronized());
        /** @var WorkflowPlace $place */
        $place = $form->getData();
        self::assertSame('draft', $place->getName());
    }

    public function testWorkflowMatchRuleTypeSubmit(): void
    {
        $rule = new WorkflowMatchRule('tenant', 'acme');
        $form = $this->factory->create(WorkflowMatchRuleType::class, $rule);
        $form->submit([
            'parameterKey'   => 'tenant',
            'parameterValue' => 'acme',
            'sortOrder'      => 0,
        ]);

        self::assertTrue($form->isSynchronized());
        /** @var WorkflowMatchRule $rule */
        $rule = $form->getData();
        self::assertSame('tenant', $rule->getParameterKey());
    }

    public function testWorkflowTransitionTypeSubmit(): void
    {
        $transition = new WorkflowTransition('approve', ['draft'], ['approved']);
        $form       = $this->factory->create(WorkflowTransitionType::class, $transition, [
            'place_choices' => ['draft' => 'draft', 'approved' => 'approved'],
        ]);
        $form->submit([
            'name'       => 'approve',
            'label'      => 'Approve',
            'fromPlaces' => ['draft'],
            'toPlaces'   => ['approved'],
        ]);

        self::assertTrue($form->isSynchronized());
        /** @var WorkflowTransition $transition */
        $transition = $form->getData();
        self::assertSame('approve', $transition->getName());
    }

    public function testWorkflowTransitionTypeCreatesEmptyData(): void
    {
        $form = $this->factory->create(WorkflowTransitionType::class, null, [
            'place_choices' => ['draft' => 'draft'],
        ]);
        $form->submit([
            'name'       => 'approve',
            'label'      => 'Approve',
            'fromPlaces' => ['draft'],
            'toPlaces'   => ['approved'],
        ]);

        self::assertTrue($form->isSynchronized());
        self::assertInstanceOf(WorkflowTransition::class, $form->getData());
    }

    public function testWorkflowTransitionTypeReconfiguresPlaceFieldsWhenDataChanges(): void
    {
        $transition = new WorkflowTransition('approve', ['draft'], ['approved']);
        $form       = $this->factory->create(WorkflowTransitionType::class, $transition, [
            'place_choices' => ['draft' => 'draft', 'approved' => 'approved'],
        ]);

        $form->setData(new WorkflowTransition('reject', ['approved'], ['draft']));

        self::assertTrue($form->has('fromPlaces'));
        self::assertTrue($form->has('toPlaces'));
    }

    public function testWorkflowTransitionTypeRemovesExistingPlaceFieldBeforeReAdding(): void
    {
        $form = $this->factory->createNamedBuilder('transition')->getForm();
        $form->add('fromPlaces', TextType::class);

        $method = new ReflectionMethod(WorkflowTransitionType::class, 'configurePlaceField');
        $method->invoke(FormKitTestSupport::withMerger(new WorkflowTransitionType()), $form, 'fromPlaces', 'form.field.from_places', ['draft' => 'draft'], ['draft']);

        self::assertTrue($form->has('fromPlaces'));
    }

    public function testPlaceFieldsResolveThroughTheFormKitProfile(): void
    {
        $form = $this->factory->create(WorkflowTransitionType::class, new WorkflowTransition('approve', ['draft'], ['approved']), [
            'place_choices' => ['draft' => 'draft', 'approved' => 'approved'],
        ]);

        foreach (['fromPlaces' => 'form.field.from_places', 'toPlaces' => 'form.field.to_places'] as $field => $label) {
            $config = $form->get($field)->getConfig();
            self::assertInstanceOf(PlaceMultiSelectType::class, $config->getType()->getInnerType());
            self::assertSame($label, $config->getOption('label'));
            self::assertSame('NowoWorkflowBundle', $config->getOption('translation_domain'));
            self::assertNull($config->getOption('help'));
            self::assertSame(PlaceMultiSelectType::widgetClass(), $config->getOption('attr')['class']);
            self::assertArrayNotHasKey('placeholder', $config->getOption('attr'));
        }
    }

    /**
     * Since 2.5: timer fields, typed metadata and the structure lock in the place / transition forms.
     */
    public function testTimerAndMetadataFields(): void
    {
        $schema = WorkflowMetadataSchema::fromConfig([
            'places'      => ['sla_hours' => ['type' => 'int', 'min' => 1, 'editable_when_locked' => true], 'urgent' => ['type' => 'bool'], 'ratio' => ['type' => 'float']],
            'transitions' => ['topics' => ['type' => 'list', 'max_items' => 2], 'codes' => ['type' => 'list', 'item_type' => 'int'], 'color' => ['type' => 'string', 'label' => 'Colour']],
        ]);

        $transition = new WorkflowTransition('remind', ['a'], ['b']);
        $form       = $this->factory->create(WorkflowTransitionType::class, $transition, ['timers' => true, 'metadata_schema' => $schema, 'place_choices' => ['a', 'b']]);
        self::assertSame('Colour', $form->get('metadata')->get('color')->getConfig()->getOption('label'));
        $form->submit(['name' => 'remind', 'timerDelay' => '3', 'timerUnit' => 'hours', 'metadata' => ['topics' => "x\n\n y \n", 'codes' => "1\n2\nfoo", 'color' => '']]);
        self::assertFalse($form->isValid(), 'a non-number in an int list');
        self::assertSame([3, WorkflowTimerUnit::Hours], [$transition->getTimerDelay(), $transition->getTimerUnit()]);

        $transition = new WorkflowTransition('remind', ['a'], ['b']);
        $transition->setMetadata(['topics' => ['old']]);
        $form = $this->factory->create(WorkflowTransitionType::class, $transition, ['timers' => true, 'metadata_schema' => $schema]);
        self::assertSame('old', $form->get('metadata')->get('topics')->getViewData());
        $form->submit(['name' => 'remind', 'timerDelay' => '', 'metadata' => ['topics' => "x\ny", 'codes' => "1\n2", 'color' => 'red']]);
        self::assertTrue($form->isValid(), (string) $form->getErrors(true));
        self::assertSame(['codes' => [1, 2], 'color' => 'red', 'topics' => ['x', 'y']], $transition->getMetadata());
        self::assertNull($transition->getTimerDelay());

        $form = $this->factory->create(WorkflowTransitionType::class, new WorkflowTransition('t', [], []), ['timers' => true, 'metadata_schema' => $schema]);
        $form->submit(['name' => 't', 'timerDelay' => '0', 'metadata' => ['topics' => "a\nb\nc"]]);
        self::assertFalse($form->get('timerDelay')->isValid());
        self::assertStringContainsString('"topics" must be a list of at most 2', (string) $form->getErrors(true), 'too many items');

        // No timers, no schema: no field.
        $plain = $this->factory->create(WorkflowTransitionType::class, new WorkflowTransition('t', [], []));
        self::assertFalse($plain->has('timerDelay'));
        self::assertFalse($plain->has('metadata'));
        self::assertFalse($this->factory->create(WorkflowPlaceType::class, new WorkflowPlace('p'))->has('metadata'));

        // Place metadata: bool, int, float; a strict lock keeps the locked keys read-only, names and order too.
        $place = (new WorkflowPlace('p'))->setMetadata(['urgent' => true, 'sla_hours' => 2]);
        $form  = $this->factory->create(WorkflowPlaceType::class, $place, ['metadata_schema' => $schema, 'structure_locked' => true, 'strict_lock' => true]);
        self::assertTrue($form->get('name')->isDisabled());
        self::assertTrue($form->get('sortOrder')->isDisabled());
        self::assertFalse($form->get('label')->isDisabled());
        self::assertTrue($form->get('metadata')->get('urgent')->isDisabled());
        self::assertFalse($form->get('metadata')->get('sla_hours')->isDisabled());
        $form->submit(['name' => 'hacked', 'label' => 'P', 'sortOrder' => '5', 'metadata' => ['urgent' => '', 'sla_hours' => '8', 'ratio' => '0.5']]);
        self::assertTrue($form->isValid(), (string) $form->getErrors(true));
        self::assertSame(['p', 'P', 0], [$place->getName(), $place->getLabel(), $place->getSortOrder()]);
        self::assertSame(['sla_hours' => 8, 'urgent' => true], $place->getMetadata(), 'a locked key keeps its value, or stays absent');

        // Unlocked: a float is stored; an unticked flag the place did not have is not added.
        $place = new WorkflowPlace('p');
        $form  = $this->factory->create(WorkflowPlaceType::class, $place, ['metadata_schema' => $schema]);
        $form->submit(['name' => 'p', 'label' => 'P', 'sortOrder' => '0', 'metadata' => ['ratio' => '0.5']]);
        self::assertSame(['ratio' => 0.5], $place->getMetadata());

        // Strict lock on a transition: permission, automatic and the timer unit are read-only; the delay is not.
        $form = $this->factory->create(WorkflowTransitionType::class, new WorkflowTransition('t', [], []), ['timers' => true, 'structure_locked' => true, 'strict_lock' => true, 'guards' => ['permission' => true, 'variables' => null, 'automatic' => true]]);
        self::assertTrue($form->get('guardPermission')->isDisabled());
        self::assertTrue($form->get('automatic')->isDisabled());
        self::assertTrue($form->get('timerUnit')->isDisabled());
        self::assertFalse($form->get('timerDelay')->isDisabled());
        self::assertFalse($form->get('label')->isDisabled(), 'labels are editable under a lock since 2.5');
    }
}
