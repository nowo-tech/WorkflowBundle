<?php

declare(strict_types=1);

namespace Nowo\WorkflowBundle\Form;

use Nowo\FormKitBundle\Attribute\FormKitConfig;
use Nowo\FormKitBundle\Form\FormOptionsTrait;
use Nowo\WorkflowBundle\Entity\WorkflowPlace;
use Nowo\WorkflowBundle\Metadata\WorkflowMetadataSchema;
use Symfony\Component\Form\AbstractType;
use Symfony\Component\Form\FormBuilderInterface;
use Symfony\Component\OptionsResolver\OptionsResolver;
use Symfony\Component\Validator\Constraints\Regex;

/**
 * Form type for a workflow place row.
 *
 * @extends AbstractType<WorkflowPlace>
 */
#[FormKitConfig('workflow')]
final class WorkflowPlaceType extends AbstractType
{
    use FormOptionsTrait;

    /**
     * Adds the place name, label and sort order fields.
     */
    public function buildForm(FormBuilderInterface $builder, array $options): void
    {
        // Since 2.5: with a structure lock the name and the order are read-only; labels stay editable.
        $locked = $options['structure_locked'];
        $this->addText($builder, 'name', ['label' => 'form.field.name', 'disabled' => $locked] + ($options['strict_names'] ? ['constraints' => [new Regex(WorkflowTransitionType::STRICT_NAME_PATTERN, 'Use 1 to 64 lower-case letters, digits or underscores.')]] : []));
        $this->addText($builder, 'label', ['label' => 'form.field.label', 'required' => false]);
        // Since 1.16: translatable label (key + domain), the plain label is the fallback.
        $this->addText($builder, 'labelKey', ['label' => 'form.field.label_key', 'required' => false, 'help' => 'form.help.label_key', 'constraints' => LabelTranslationConstraints::key()]);
        $this->addText($builder, 'labelDomain', ['label' => 'form.field.label_domain', 'required' => false, 'constraints' => LabelTranslationConstraints::domain($options['label_domains'])]);
        $this->addInteger($builder, 'sortOrder', ['label' => 'form.field.order', 'disabled' => $locked]);
        /** @var WorkflowMetadataSchema $schema */
        $schema = $options['metadata_schema'];
        if (!$schema->isEmpty(WorkflowMetadataSchema::SCOPE_PLACE)) {
            // Since 2.5: typed metadata (nowo_workflow.metadata.places).
            $builder->add('metadata', WorkflowMetadataType::class, ['schema' => $schema, 'scope' => WorkflowMetadataSchema::SCOPE_PLACE, 'locked' => $options['strict_lock']]);
        }
    }

    /**
     * Configures the data class and the translation domain.
     */
    public function configureOptions(OptionsResolver $resolver): void
    {
        $resolver->setDefaults([
            'data_class'         => WorkflowPlace::class,
            'empty_data'         => static fn (): WorkflowPlace => new WorkflowPlace(''),
            'translation_domain' => 'NowoWorkflowBundle',
            'strict_names'       => false,
            // Since 2.5: a locked structure (name and order read-only) and the strict per-workflow lock (locked
            // metadata keys read-only), the typed metadata schema.
            'structure_locked' => false,
            'strict_lock'      => false,
            'metadata_schema'  => new WorkflowMetadataSchema(),
        ]);
        $resolver->setAllowedTypes('strict_names', 'bool');
        $resolver->setAllowedTypes('structure_locked', 'bool');
        $resolver->setAllowedTypes('strict_lock', 'bool');
        $resolver->setAllowedTypes('metadata_schema', WorkflowMetadataSchema::class);
        // Since 1.16 (tenancy.label_domains): the translation domains a label key may use.
        $resolver->setDefault('label_domains', LabelTranslationConstraints::DEFAULT_DOMAINS);
        $resolver->setAllowedTypes('label_domains', 'string[]');
    }
}
