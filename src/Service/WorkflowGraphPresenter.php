<?php

declare(strict_types=1);

namespace Nowo\WorkflowBundle\Service;

use Nowo\WorkflowBundle\Entity\WorkflowDefinition;
use Nowo\WorkflowBundle\Entity\WorkflowPlace;
use Nowo\WorkflowBundle\Entity\WorkflowTransition;

use function array_map;
use function count;
use function implode;
use function in_array;
use function is_array;
use function is_bool;
use function is_scalar;

/**
 * Builds graph data for the workflow detail visualization.
 *
 * Layout: a single chain of places renders as a linear `sequence`; any other graph goes through
 * {@see WorkflowGraphLayout} (ranks from the initial place, `columns` per rank, forward `bridges` per source rank,
 * true `backEdges` only, and the SVG `diagram` geometry).
 */
final class WorkflowGraphPresenter
{
    /**
     * Since 1.16: display labels are translated (label key and domain, fallback to the plain label).
     */
    public function __construct(
        private readonly WorkflowLabelTranslator $labels = new WorkflowLabelTranslator(),
    ) {
    }

    /**
     * @return array{
     *     definitionId: int|null,
     *     initialPlace: string,
     *     type: string,
     *     typeLabel: string,
     *     places: list<array{
     *         id: int|null,
     *         name: string,
     *         label: string|null,
     *         displayLabel: string,
     *         sortOrder: int,
     *         index: int,
     *         isInitial: bool,
     *         incoming: list<array{transitionIndex: int, transitionName: string, transitionLabel: string, fromPlaces: list<string>}>,
     *         outgoing: list<array{transitionIndex: int, transitionName: string, transitionLabel: string, toPlaces: list<string>}>,
     *         metadata: array<string, string>
     *     }>,
     *     transitions: list<array{
     *         id: int|null,
     *         name: string,
     *         label: string|null,
     *         displayLabel: string,
     *         fromPlaces: list<string>,
     *         toPlaces: list<string>,
     *         timerDelay: int|null,
     *         timerUnit: string|null,
     *         metadata: array<string, string>
     *     }>,
     *     layout: array{
     *         sequence: list<array<string, mixed>>|null,
     *         columns: list<array{index: int, places: list<array<string, mixed>>}>,
     *         bridges: list<list<array{transitionIndex: int, transitionLabel: string, fromPlace: string, toPlace: string}>>,
     *         backEdges: list<array{transitionIndex: int, transitionLabel: string, fromPlace: string, toPlace: string}>,
     *         ranks: array<string, int>,
     *         diagram: array<string, mixed>|null
     *     }
     * }
     */
    public function present(WorkflowDefinition $definition): array
    {
        $transitions = [];
        foreach ($definition->getTransitions() as $transition) {
            $transitions[] = $this->presentTransition($transition);
        }

        $places     = [];
        $placeIndex = 0;
        foreach ($definition->getPlaces() as $place) {
            $places[] = $this->presentPlace($place, $definition, $transitions, $placeIndex);
            ++$placeIndex;
        }

        $placeByName = [];
        foreach ($places as $place) {
            $placeByName[$place['name']] = $place;
        }

        return [
            // Lazy dialogs: the diagram links each place / transition to its own page of this definition.
            'definitionId' => $definition->getId(),
            'initialPlace' => $definition->getInitialPlace(),
            'type'         => $definition->getType()->value,
            'typeLabel'    => $definition->getType()->label(),
            'places'       => $places,
            'transitions'  => $transitions,
            'layout'       => $this->buildLayout($places, $transitions, $definition->getInitialPlace(), $placeByName),
        ];
    }

    /**
     * @param list<array<string, mixed>> $places
     * @param list<array<string, mixed>> $transitions
     * @param array<string, array<string, mixed>> $placeByName
     *
     * @return array{
     *     sequence: list<array<string, mixed>>|null,
     *     columns: list<array{index: int, places: list<array<string, mixed>>}>,
     *     bridges: list<list<array{transitionIndex: int, transitionLabel: string, fromPlace: string, toPlace: string}>>,
     *     backEdges: list<array{transitionIndex: int, transitionLabel: string, fromPlace: string, toPlace: string}>,
     *     ranks: array<string, int>,
     *     diagram: array<string, mixed>|null
     * }
     */
    private function buildLayout(array $places, array $transitions, string $initialPlace, array $placeByName): array
    {
        $sequence = $this->buildLinearSequence($places, $transitions, $initialPlace, $placeByName);
        if ($sequence !== null) {
            return [
                'sequence'  => $sequence,
                'columns'   => [],
                'bridges'   => [],
                'backEdges' => [],
                'ranks'     => [],
                'diagram'   => null,
            ];
        }

        return ['sequence' => null] + (new WorkflowGraphLayout())->layout($places, $transitions, $initialPlace);
    }

    /**
     * @param list<array<string, mixed>> $places
     * @param list<array<string, mixed>> $transitions
     * @param array<string, array<string, mixed>> $placeByName
     *
     * @return list<array<string, mixed>>|null
     */
    private function buildLinearSequence(array $places, array $transitions, string $initialPlace, array $placeByName): ?array
    {
        if ($places === [] || !isset($placeByName[$initialPlace])) {
            return null;
        }

        $incomingCount = array_fill_keys(array_keys($placeByName), 0);
        $outgoingCount = array_fill_keys(array_keys($placeByName), 0);

        foreach ($transitions as $transition) {
            foreach ($transition['fromPlaces'] as $from) {
                if (isset($outgoingCount[$from])) {
                    ++$outgoingCount[$from];
                }
            }

            foreach ($transition['toPlaces'] as $to) {
                if (isset($incomingCount[$to])) {
                    ++$incomingCount[$to];
                }
            }
        }

        foreach (array_keys($placeByName) as $name) {
            if ($incomingCount[$name] > 1 || $outgoingCount[$name] > 1) {
                return null;
            }
        }

        $sequence = [];
        $visited  = [];
        $current  = $initialPlace;

        while ($current !== null) {
            if (isset($visited[$current])) {
                return null;
            }

            $visited[$current] = true;
            $sequence[]        = ['type' => 'place', 'place' => $placeByName[$current]];

            $nextTransition = null;
            foreach ($transitions as $index => $transition) {
                if (in_array($current, $transition['fromPlaces'], true)) {
                    $nextTransition = ['index' => $index, 'data' => $transition];
                    break;
                }
            }

            if ($nextTransition === null) {
                break;
            }

            if (count($nextTransition['data']['toPlaces']) !== 1) {
                return null;
            }

            $sequence[] = [
                'type'            => 'transition',
                'transitionIndex' => $nextTransition['index'],
                'transitionLabel' => $nextTransition['data']['displayLabel'],
            ];

            $current = $nextTransition['data']['toPlaces'][0];
        }

        return count($visited) === count($places) ? $sequence : null;
    }

    /**
     * @param list<array{
     *     id: int|null,
     *     name: string,
     *     label: string|null,
     *     displayLabel: string,
     *     fromPlaces: list<string>,
     *     toPlaces: list<string>
     * }> $transitions
     *
     * @return array{
     *     id: int|null,
     *     name: string,
     *     label: string|null,
     *     displayLabel: string,
     *     sortOrder: int,
     *     index: int,
     *     isInitial: bool,
     *     incoming: list<array{transitionIndex: int, transitionName: string, transitionLabel: string, fromPlaces: list<string>}>,
     *     outgoing: list<array{transitionIndex: int, transitionName: string, transitionLabel: string, toPlaces: list<string>}>,
     *     metadata: array<string, string>
     * }
     */
    private function presentPlace(WorkflowPlace $place, WorkflowDefinition $definition, array $transitions, int $placeIndex): array
    {
        $name     = $place->getName();
        $incoming = [];
        $outgoing = [];

        foreach ($transitions as $transitionIndex => $transition) {
            if (in_array($name, $transition['toPlaces'], true)) {
                $incoming[] = [
                    'transitionIndex' => $transitionIndex,
                    'transitionName'  => $transition['name'],
                    'transitionLabel' => $transition['displayLabel'],
                    'fromPlaces'      => $transition['fromPlaces'],
                ];
            }

            if (in_array($name, $transition['fromPlaces'], true)) {
                $outgoing[] = [
                    'transitionIndex' => $transitionIndex,
                    'transitionName'  => $transition['name'],
                    'transitionLabel' => $transition['displayLabel'],
                    'toPlaces'        => $transition['toPlaces'],
                ];
            }
        }

        return [
            'id'           => $place->getId(),
            'name'         => $name,
            'label'        => $place->getLabel(),
            'displayLabel' => $this->labels->place($place),
            'sortOrder'    => $place->getSortOrder(),
            'index'        => $placeIndex,
            'isInitial'    => $name === $definition->getInitialPlace(),
            'incoming'     => $incoming,
            'outgoing'     => $outgoing,
            // Since 2.5: the typed metadata, shown in the place dialog.
            'metadata' => $this->flatMetadata($place->getMetadata()),
        ];
    }

    /** @return array{id: int|null, name: string, label: string|null, displayLabel: string, fromPlaces: list<string>, toPlaces: list<string>, timerDelay: int|null, timerUnit: string|null, metadata: array<string, string>} */
    private function presentTransition(WorkflowTransition $transition): array
    {
        return [
            'id'           => $transition->getId(),
            'name'         => $transition->getName(),
            'label'        => $transition->getLabel(),
            'displayLabel' => $this->labels->transition($transition),
            'fromPlaces'   => $transition->getFromPlaces(),
            'toPlaces'     => $transition->getToPlaces(),
            // Since 2.5: the timer (delay and unit) and the typed metadata, shown in the transition dialog.
            'timerDelay' => $transition->getTimerDelay(),
            'timerUnit'  => $transition->getTimerUnit()?->value,
            'metadata'   => $this->flatMetadata($transition->getMetadata()),
        ];
    }

    /**
     * Metadata values as display text (a list joined with commas, booleans as true / false).
     *
     * @param array<string, mixed> $metadata
     *
     * @return array<string, string>
     */
    private function flatMetadata(array $metadata): array
    {
        $flat = [];
        foreach ($metadata as $key => $value) {
            $flat[$key] = match (true) {
                is_array($value) => implode(', ', array_map(static fn (mixed $item): string => is_scalar($item) ? (string) $item : '', $value)),
                is_bool($value)  => $value ? 'true' : 'false',
                default          => is_scalar($value) ? (string) $value : '',
            };
        }

        return $flat;
    }
}
