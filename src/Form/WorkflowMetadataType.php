<?php

declare(strict_types=1);

namespace Nowo\WorkflowBundle\Form;

use Nowo\FormKitBundle\Attribute\FormKitConfig;
use Nowo\FormKitBundle\Form\FormOptionsTrait;
use Nowo\WorkflowBundle\Metadata\WorkflowMetadataField;
use Nowo\WorkflowBundle\Metadata\WorkflowMetadataSchema;
use Symfony\Component\Form\AbstractType;
use Symfony\Component\Form\CallbackTransformer;
use Symfony\Component\Form\FormBuilderInterface;
use Symfony\Component\Form\FormEvent;
use Symfony\Component\Form\FormEvents;
use Symfony\Component\OptionsResolver\Options;
use Symfony\Component\OptionsResolver\OptionsResolver;
use Symfony\Component\Validator\Constraints\Callback;
use Symfony\Component\Validator\Context\ExecutionContextInterface;

use function array_filter;
use function array_key_exists;
use function array_map;
use function implode;
use function is_array;
use function is_numeric;
use function is_string;
use function preg_split;
use function trim;

/**
 * The typed metadata of a place or a transition (since 2.5): one field per key of the host's schema
 * ({@see WorkflowMetadataSchema}), a list as one item per line. The whole value is checked against the schema on save
 * (types, sizes, required keys). With a structure lock, keys without `editable_when_locked` are read-only.
 *
 * @extends AbstractType<array<string, mixed>>
 */
#[FormKitConfig('workflow')]
final class WorkflowMetadataType extends AbstractType
{
    use FormOptionsTrait;

    /**
     * Adds one field per key of the scope.
     */
    public function buildForm(FormBuilderInterface $builder, array $options): void
    {
        /** @var WorkflowMetadataSchema $schema */
        $schema = $options['schema'];
        /** @var string $scope */
        $scope = $options['scope'];
        foreach ($schema->fields($scope) as $name => $field) {
            $common = [
                'label'    => $field->label ?? $name,
                'required' => $field->required,
                'disabled' => $options['locked'] && !$field->editableWhenLocked,
            ];
            match ($field->type) {
                'bool'  => $this->addCheckbox($builder, $name, ['required' => false] + $common),
                'int'   => $this->addInteger($builder, $name, $common),
                'float' => $this->addNumber($builder, $name, ['scale' => 6] + $common),
                'list'  => $this->addTextarea($builder, $name, ['help' => 'form.help.metadata_list'] + $common),
                default => $this->addText($builder, $name, $common),
            };
            if ($field->type === 'list') {
                $builder->get($name)->addModelTransformer($this->listTransformer($field));
            }
        }
        $builder->addEventListener(FormEvents::SUBMIT, $this->keepUntouchedKeys(...));
    }

    /**
     * A read-only key keeps its stored value, or stays absent; an unticked checkbox does not add a `false` the
     * stored value did not have. Saving the form alone thus never changes the locked metadata.
     */
    private function keepUntouchedKeys(FormEvent $event): void
    {
        $form     = $event->getForm();
        $previous = $form->getData();
        $previous = is_array($previous) ? $previous : [];
        $data     = $event->getData();
        $data     = is_array($data) ? $data : [];
        foreach ($form->all() as $name => $child) {
            $absentFlag = !array_key_exists($name, $previous) && ($data[$name] ?? null) === false;
            if ($child->isDisabled() || $absentFlag) {
                if (array_key_exists($name, $previous)) {
                    $data[$name] = $previous[$name];
                } else {
                    unset($data[$name]);
                }
            }
        }
        $event->setData($data);
    }

    /**
     * Configures the schema, the scope, the lock and the whole-value check.
     */
    public function configureOptions(OptionsResolver $resolver): void
    {
        $resolver->setDefaults([
            'translation_domain' => 'NowoWorkflowBundle',
            'label'              => 'form.field.metadata',
            'required'           => false,
            'locked'             => false,
            'constraints'        => static function (Options $options): array {
                // Read while the options resolve (the resolver cannot be read later, when the form is validated).
                /** @var WorkflowMetadataSchema $schema */
                $schema = $options['schema'];
                /** @var string $scope */
                $scope = $options['scope'];

                return [new Callback(static function (mixed $value, ExecutionContextInterface $context) use ($schema, $scope): void {
                    $values = is_array($value) ? array_filter($value, static fn (mixed $item): bool => $item !== null && $item !== []) : [];
                    foreach ($schema->validate($scope, $values) as $violation) {
                        $context->addViolation($violation);
                    }
                })];
            },
        ]);
        $resolver->setRequired(['schema', 'scope']);
        $resolver->setAllowedTypes('schema', WorkflowMetadataSchema::class);
        $resolver->setAllowedValues('scope', [WorkflowMetadataSchema::SCOPE_PLACE, WorkflowMetadataSchema::SCOPE_TRANSITION]);
        $resolver->setAllowedTypes('locked', 'bool');
    }

    /**
     * A list as one item per line (empty lines dropped; integers for an `int` list, a non-number left as text so the
     * schema check reports it).
     */
    private function listTransformer(WorkflowMetadataField $field): CallbackTransformer
    {
        return new CallbackTransformer(
            static fn (mixed $list): string => is_array($list) ? implode("\n", array_map('strval', $list)) : '',
            static function (mixed $text) use ($field): ?array {
                if (!is_string($text) || trim($text) === '') {
                    return null;
                }
                $items = [];
                foreach (preg_split('/\R/', $text) ?: [] as $line) {
                    $line = trim($line);
                    if ($line !== '') {
                        $items[] = $field->itemType === 'int' && is_numeric($line) && (string) (int) $line === $line ? (int) $line : $line;
                    }
                }

                return $items;
            },
        );
    }
}
