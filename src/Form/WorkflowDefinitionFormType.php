<?php

declare(strict_types=1);

namespace Nowo\WorkflowBundle\Form;

use Nowo\FormKitBundle\Attribute\FormKitConfig;
use Nowo\FormKitBundle\Form\FormOptionsTrait;
use Nowo\WorkflowBundle\Entity\WorkflowDefinition;
use Nowo\WorkflowBundle\Enum\WorkflowType;
use Nowo\WorkflowBundle\Metadata\WorkflowMetadataSchema;
use Nowo\WorkflowBundle\Service\WorkflowShapeValidator;
use Symfony\Component\Form\AbstractType;
use Symfony\Component\Form\Extension\Core\Type\CollectionType;
use Symfony\Component\Form\Extension\Core\Type\EnumType;
use Symfony\Component\Form\FormBuilderInterface;
use Symfony\Component\Form\FormError;
use Symfony\Component\Form\FormEvent;
use Symfony\Component\Form\FormEvents;
use Symfony\Component\Form\FormInterface;
use Symfony\Component\OptionsResolver\OptionsResolver;
use Symfony\Component\Validator\Constraints\Regex;

use function is_array;

/**
 * CRUD form for persisted workflow definitions (full or single-section).
 *
 * @extends AbstractType<WorkflowDefinition>
 */
#[FormKitConfig('workflow')]
final class WorkflowDefinitionFormType extends AbstractType
{
    use FormOptionsTrait;

    /**
     * Adds the fields of the selected definition section.
     */
    public function buildForm(FormBuilderInterface $builder, array $options): void
    {
        $section = $options['section'];

        $structureLocked = $options['structure_locked'];
        // Since 2.5: options of the place / transition entries (strict per-workflow lock, timers, metadata schema).
        $extra = ['strict_lock' => $options['strict_lock'], 'metadata_schema' => $options['metadata_schema']];

        if ($section === WorkflowDefinitionFormSection::General) {
            $this->addGeneralFields($builder, $options['slug_locked'], $options['binding_locked'], $options['strict_names'], $structureLocked);
            if ($options['show_structure_lock']) {
                // Since 2.5: a global template locks the structure of its tenant copies.
                $this->addCheckbox($builder, 'structureLocked', ['label' => 'form.field.structure_locked', 'required' => false, 'help' => 'form.help.structure_locked']);
            }
        }

        if ($section === WorkflowDefinitionFormSection::MatchRules) {
            $this->addMatchRulesFields($builder);
        }

        if ($section === WorkflowDefinitionFormSection::Places) {
            $this->addPlacesFields($builder, $options['strict_names'], $structureLocked, $options['label_domains'], $extra);
        }

        if ($section === WorkflowDefinitionFormSection::Transitions) {
            $this->addTransitionsFields($builder, $options['guards'], $options['strict_names'], $structureLocked, $options['label_domains'], $extra + ['timers' => $options['timers']]);
        }

        if ($section === WorkflowDefinitionFormSection::General || $section === WorkflowDefinitionFormSection::Transitions) {
            // Since 1.15.2: the shape of every transition, checked on the submitted type and transitions (switching the
            // type to state_machine in General cannot leave a transition with several targets behind).
            $builder->addEventListener(FormEvents::POST_SUBMIT, static function (FormEvent $event) use ($section): void {
                $definition = $event->getData();
                $form       = $event->getForm();
                $target     = $section === WorkflowDefinitionFormSection::General && $form->has('type') ? $form->get('type') : $form;
                foreach ($definition instanceof WorkflowDefinition ? WorkflowShapeValidator::violations($definition) : [] as $violation) {
                    $target->addError(new FormError($violation));
                }
            });
        }

        if ($section === WorkflowDefinitionFormSection::General || $section === WorkflowDefinitionFormSection::Transitions) {
            // Since 1.15.2: the shape of every transition, checked on the submitted type and transitions (switching the
            // type to state_machine in General cannot leave a transition with several targets behind).
            $builder->addEventListener(FormEvents::POST_SUBMIT, static function (FormEvent $event) use ($section): void {
                $definition = $event->getData();
                $form       = $event->getForm();
                $target     = $section === WorkflowDefinitionFormSection::General && $form->has('type') ? $form->get('type') : $form;
                foreach ($definition instanceof WorkflowDefinition ? WorkflowShapeValidator::violations($definition) : [] as $violation) {
                    $target->addError(new FormError($violation));
                }
            });
        }
    }

    /**
     * @param FormBuilderInterface<WorkflowDefinition|null> $builder
     */
    private function addGeneralFields(FormBuilderInterface $builder, bool $slugLocked, bool $bindingLocked = false, bool $strictNames = false, bool $structureLocked = false): void
    {
        $this->addText($builder, 'name', ['label' => 'form.field.name']);
        // With tenancy the slug ties the versions of a definition together: set once, when it is created.
        $this->addText($builder, 'slug', ['label' => 'form.field.slug', 'disabled' => $slugLocked] + ($strictNames ? ['constraints' => [new Regex(WorkflowTransitionType::STRICT_NAME_PATTERN, 'Use 1 to 64 lower-case letters, digits or underscores.')]] : []));
        $this->addWithDefaults($builder, 'type', EnumType::class, [
            'class'        => WorkflowType::class,
            'label'        => 'form.field.type',
            'choice_label' => static fn (WorkflowType $type): string => 'workflow_type.' . $type->value,
            'disabled'     => $bindingLocked,
        ]);
        // Since 1.16: the initial place is part of a locked clone's structure (tenancy.lock_clone_structure).
        $this->addText($builder, 'initialPlace', ['label' => 'form.field.initial_place', 'disabled' => $structureLocked]);
        // Audit NO M2: in a tenant scope the runtime binding comes from the template or tenancy.subject_classes.
        $this->addText($builder, 'subjectClass', ['label' => 'form.field.subject_class', 'disabled' => $bindingLocked]);
        $this->addText($builder, 'markingProperty', ['label' => 'form.field.marking_property', 'disabled' => $bindingLocked]);
        $this->addCheckbox($builder, 'enabled', ['label' => 'form.field.enabled', 'required' => false]);
        $this->addInteger($builder, 'priority', ['label' => 'form.field.priority']);
        $this->addTextarea($builder, 'description', ['label' => 'form.field.description', 'required' => false]);
    }

    /**
     * @param FormBuilderInterface<WorkflowDefinition|null> $builder
     */
    private function addMatchRulesFields(FormBuilderInterface $builder): void
    {
        $this->addWithDefaults($builder, 'matchRules', CollectionType::class, [
            'entry_type'     => WorkflowMatchRuleType::class,
            'allow_add'      => true,
            'allow_delete'   => true,
            'by_reference'   => false,
            'label'          => false,
            'prototype'      => true,
            'prototype_name' => '__name__',
        ]);
    }

    /**
     * @param FormBuilderInterface<WorkflowDefinition|null> $builder
     * @param list<string> $labelDomains
     * @param array<string, mixed> $extra since 2.5: strict_lock, metadata_schema
     */
    private function addPlacesFields(FormBuilderInterface $builder, bool $strictNames = false, bool $structureLocked = false, array $labelDomains = LabelTranslationConstraints::DEFAULT_DOMAINS, array $extra = []): void
    {
        // Since 1.16: a locked clone's places cannot be added or removed, their names and order cannot change; since 2.5
        // their labels (and the metadata the lock leaves editable) can.
        $this->addWithDefaults($builder, 'places', CollectionType::class, [
            'entry_type'     => WorkflowPlaceType::class,
            'entry_options'  => ['strict_names' => $strictNames, 'label_domains' => $labelDomains, 'structure_locked' => $structureLocked] + $extra,
            'allow_add'      => !$structureLocked,
            'allow_delete'   => !$structureLocked,
            'by_reference'   => false,
            'label'          => false,
            'prototype'      => true,
            'prototype_name' => '__name__',
        ]);
    }

    /**
     * @param FormBuilderInterface<WorkflowDefinition|null> $builder
     * @param array{permission: bool, variables: list<string>|null, automatic: bool} $guards
     * @param list<string> $labelDomains
     * @param array<string, mixed> $extra since 2.5: strict_lock, timers, metadata_schema
     */
    private function addTransitionsFields(FormBuilderInterface $builder, array $guards, bool $strictNames = false, bool $structureLocked = false, array $labelDomains = LabelTranslationConstraints::DEFAULT_DOMAINS, array $extra = []): void
    {
        $builder->addEventListener(FormEvents::PRE_SET_DATA, static function (FormEvent $event) use ($guards, $strictNames, $structureLocked, $labelDomains, $extra): void {
            $definition = $event->getData();
            $placeNames = $definition instanceof WorkflowDefinition ? $definition->getPlaceNames() : [];

            self::configureTransitionsField($event->getForm(), $placeNames, $guards, $strictNames, $structureLocked, $labelDomains, $extra);
        });

        $builder->addEventListener(FormEvents::PRE_SUBMIT, static function (FormEvent $event) use ($guards, $strictNames, $structureLocked, $labelDomains, $extra): void {
            $definition = $event->getForm()->getData();
            $submitted  = $event->getData();

            $placeNames = is_array($submitted) && isset($submitted['places'])
                ? PlaceChoiceHelper::extractNamesFromSubmittedPlaces($submitted['places'])
                : ($definition instanceof WorkflowDefinition ? $definition->getPlaceNames() : []);

            self::configureTransitionsField($event->getForm(), $placeNames, $guards, $strictNames, $structureLocked, $labelDomains, $extra);
        });
    }

    /**
     * @param FormInterface<WorkflowDefinition|null> $form
     * @param list<string> $placeNames
     * @param array{permission: bool, variables: list<string>|null, automatic: bool} $guards
     * @param list<string> $labelDomains
     * @param array<string, mixed> $extra since 2.5: strict_lock, timers, metadata_schema
     */
    private static function configureTransitionsField(FormInterface $form, array $placeNames, array $guards, bool $strictNames = false, bool $structureLocked = false, array $labelDomains = LabelTranslationConstraints::DEFAULT_DOMAINS, array $extra = []): void
    {
        if ($form->has('transitions')) {
            $form->remove('transitions');
        }

        $form->add('transitions', CollectionType::class, [
            'entry_type'    => WorkflowTransitionType::class,
            'entry_options' => ['place_choices' => $placeNames, 'guards' => $guards, 'strict_names' => $strictNames, 'structure_locked' => $structureLocked, 'label_domains' => $labelDomains] + $extra,
            // Since 1.16: a locked clone keeps its transitions (only their guards and conditions are edited).
            'allow_add'      => !$structureLocked,
            'allow_delete'   => !$structureLocked,
            'by_reference'   => false,
            'label'          => false,
            'prototype'      => true,
            'prototype_name' => '__name__',
        ]);
    }

    /**
     * Configures the data class, the section option and the translation domain.
     */
    public function configureOptions(OptionsResolver $resolver): void
    {
        $resolver->setDefaults([
            'data_class'         => WorkflowDefinition::class,
            'translation_domain' => 'NowoWorkflowBundle',
            'section'            => WorkflowDefinitionFormSection::General,
            // Since 1.15: guard fields of the transition editor (WorkflowUiTenancy::guardFields()).
            'guards'      => ['permission' => false, 'variables' => null, 'automatic' => false],
            'slug_locked' => false,
            // Since 1.15 (audit NO M2): tenant scopes cannot change the runtime binding; strict place / transition names.
            'binding_locked' => false,
            'strict_names'   => false,
            // Since 1.16 (tenancy.lock_clone_structure): places, transitions and the initial place are read-only.
            'structure_locked' => false,
            // Since 2.5: the strict per-workflow lock of a tenant copy, the timer fields, the typed metadata schema and
            // the "lock the structure of tenant copies" checkbox of a global template.
            'strict_lock'         => false,
            'timers'              => false,
            'metadata_schema'     => new WorkflowMetadataSchema(),
            'show_structure_lock' => false,
        ]);
        $resolver->setAllowedTypes('strict_lock', 'bool');
        $resolver->setAllowedTypes('timers', 'bool');
        $resolver->setAllowedTypes('metadata_schema', WorkflowMetadataSchema::class);
        $resolver->setAllowedTypes('show_structure_lock', 'bool');
        $resolver->setAllowedTypes('structure_locked', 'bool');
        // Since 1.16 (tenancy.label_domains): translation domains of place / transition label keys.
        $resolver->setDefault('label_domains', LabelTranslationConstraints::DEFAULT_DOMAINS);
        $resolver->setAllowedTypes('label_domains', 'string[]');
        $resolver->setAllowedTypes('section', WorkflowDefinitionFormSection::class);
        $resolver->setAllowedTypes('guards', 'array');
        $resolver->setAllowedTypes('slug_locked', 'bool');
        $resolver->setAllowedTypes('binding_locked', 'bool');
        $resolver->setAllowedTypes('strict_names', 'bool');
    }
}
