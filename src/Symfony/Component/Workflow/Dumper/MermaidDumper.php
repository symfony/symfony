<?php

/*
 * This file is part of the Symfony package.
 *
 * (c) Fabien Potencier <fabien@symfony.com>
 *
 * For the full copyright and license information, please view the LICENSE
 * file that was distributed with this source code.
 */

namespace Symfony\Component\Workflow\Dumper;

use Symfony\Component\Workflow\Arc;
use Symfony\Component\Workflow\Definition;
use Symfony\Component\Workflow\Exception\InvalidArgumentException;
use Symfony\Component\Workflow\Marking;

class MermaidDumper implements DumperInterface
{
    public const DIRECTION_TOP_TO_BOTTOM = 'TB';
    public const DIRECTION_TOP_DOWN = 'TD';
    public const DIRECTION_BOTTOM_TO_TOP = 'BT';
    public const DIRECTION_RIGHT_TO_LEFT = 'RL';
    public const DIRECTION_LEFT_TO_RIGHT = 'LR';

    private const VALID_DIRECTIONS = [
        self::DIRECTION_TOP_TO_BOTTOM,
        self::DIRECTION_TOP_DOWN,
        self::DIRECTION_BOTTOM_TO_TOP,
        self::DIRECTION_RIGHT_TO_LEFT,
        self::DIRECTION_LEFT_TO_RIGHT,
    ];

    public const TRANSITION_TYPE_STATEMACHINE = 'statemachine';
    public const TRANSITION_TYPE_WORKFLOW = 'workflow';

    private const VALID_TRANSITION_TYPES = [
        self::TRANSITION_TYPE_STATEMACHINE,
        self::TRANSITION_TYPE_WORKFLOW,
    ];

    /**
     * Just tracking the transition id is in some cases inaccurate to
     * get the link's number for styling purposes.
     */
    private int $linkCount = 0;

    public function __construct(
        private string $transitionType,
        private string $direction = self::DIRECTION_LEFT_TO_RIGHT,
    ) {
        $this->validateDirection($direction);
        $this->validateTransitionType($transitionType);
    }

    public function dump(Definition $definition, ?Marking $marking = null, array $options = []): string
    {
        $this->linkCount = 0;
        $placeNameMap = [];
        $placeId = 0;

        $output = ['graph '.$this->direction];

        $meta = $definition->getMetadataStore();

        foreach ($definition->getPlaces() as $place) {
            [$placeNodeName, $placeNode, $placeStyle] = $this->preparePlace(
                $placeId,
                $place,
                $meta->getPlaceMetadata($place),
                \in_array($place, $definition->getInitialPlaces(), true),
                $marking?->has($place) ?? false,
                $marking?->getTokenCount($place) ?? 0
            );

            $output[] = $placeNode;

            if ('' !== $placeStyle) {
                $output[] = $placeStyle;
            }

            $placeNameMap[$place] = $placeNodeName;

            ++$placeId;
        }

        foreach ($definition->getTransitions() as $transitionId => $transition) {
            $transitionMeta = $meta->getTransitionMetadata($transition);

            $transitionLabel = $transition->getName();
            if (\array_key_exists('label', $transitionMeta)) {
                $transitionLabel = $transitionMeta['label'];
            }

            foreach ($transition->getFroms(true) as $fromArc) {
                foreach ($transition->getTos(true) as $toArc) {
                    if (self::TRANSITION_TYPE_STATEMACHINE === $this->transitionType) {
                        $from = $placeNameMap[$fromArc->place];
                        $to = $placeNameMap[$toArc->place];

                        $label = null === $toArc->condition ? $transitionLabel : $transitionLabel.' ['.$toArc->condition.']';
                        [$nodeLines, $linkLines] = $this->styleStateMachineTransition($from, $to, $label);
                    } else {
                        [$nodeLines, $linkLines] = $this->styleWorkflowTransition($placeNameMap, $fromArc, $toArc, $transitionId, $transitionLabel, $transitionMeta);
                    }

                    foreach ($nodeLines as $line) {
                        if (!\in_array($line, $output)) {
                            $output[] = $line;
                        }
                    }

                    foreach ($linkLines as $line) {
                        // links already drawn are skipped, so they must not be counted to align the styling
                        if (\in_array($line, $output)) {
                            continue;
                        }

                        $output[] = $line;

                        $linkStyle = $this->styleLink($transitionMeta);
                        if ('' !== $linkStyle) {
                            $output[] = $linkStyle;
                        }

                        ++$this->linkCount;
                    }
                }
            }
        }

        return implode("\n", $output);
    }

    private function preparePlace(int $placeId, string $placeName, array $meta, bool $isInitial, bool $hasMarking, int $tokenCount): array
    {
        $placeLabel = $placeName;
        if (\array_key_exists('label', $meta)) {
            $placeLabel = $meta['label'];
        }
        if (1 < $tokenCount) {
            $placeLabel .= ' ('.$tokenCount.')';
        }

        $placeLabel = $this->escape($placeLabel);

        $labelShape = '((%s))';
        if ($isInitial) {
            $labelShape = '([%s])';
        }

        $placeNodeName = 'place'.$placeId;
        $placeNodeFormat = '%s'.$labelShape;
        $placeNode = \sprintf($placeNodeFormat, $placeNodeName, $placeLabel);

        $placeStyle = $this->styleNode($meta, $placeNodeName, $hasMarking);

        return [$placeNodeName, $placeNode, $placeStyle];
    }

    private function styleNode(array $meta, string $nodeName, bool $hasMarking = false): string
    {
        $nodeStyles = [];

        if (\array_key_exists('bg_color', $meta)) {
            $nodeStyles[] = \sprintf(
                'fill:%s',
                $meta['bg_color']
            );
        }

        if ($hasMarking) {
            $nodeStyles[] = 'stroke-width:4px';
        }

        if (!$nodeStyles) {
            return '';
        }

        return \sprintf('style %s %s', $nodeName, implode(',', $nodeStyles));
    }

    /**
     * Wraps the label in quotes and writes the characters that would end it as Mermaid entities.
     */
    private function escape(string $label): string
    {
        // "#" goes first so that the entity written for the quote is not escaped again
        return \sprintf('"%s"', str_replace(['#', '"'], ['#35;', '#quot;'], $label));
    }

    public function validateDirection(string $direction): void
    {
        if (!\in_array($direction, self::VALID_DIRECTIONS, true)) {
            throw new InvalidArgumentException(\sprintf('Direction "%s" is not valid, valid directions are: "%s".', $direction, implode(', ', self::VALID_DIRECTIONS)));
        }
    }

    private function validateTransitionType(string $transitionType): void
    {
        if (!\in_array($transitionType, self::VALID_TRANSITION_TYPES, true)) {
            throw new InvalidArgumentException(\sprintf('Transition type "%s" is not valid, valid types are: "%s".', $transitionType, implode(', ', self::VALID_TRANSITION_TYPES)));
        }
    }

    /**
     * @return array{list<string>, list<string>} The node lines and the link lines
     */
    private function styleStateMachineTransition(string $from, string $to, string $transitionLabel): array
    {
        return [[], [\sprintf('%s-->|%s|%s', $from, str_replace("\n", ' ', $this->escape($transitionLabel)), $to)]];
    }

    /**
     * @return array{list<string>, list<string>} The node lines and the link lines
     */
    private function styleWorkflowTransition(array $placeNameMap, Arc $from, Arc $to, int $transitionId, string $transitionLabel, array $transitionMeta): array
    {
        $transitionOutput = [];
        $linkOutput = [];

        $transitionLabel = $this->escape($transitionLabel);
        $transitionNodeName = 'transition'.$transitionId;

        $transitionOutput[] = \sprintf('%s[%s]', $transitionNodeName, $transitionLabel);

        $transitionNodeStyle = $this->styleNode($transitionMeta, $transitionNodeName);
        if ('' !== $transitionNodeStyle) {
            $transitionOutput[] = $transitionNodeStyle;
        }

        if ($from->weight > 1) {
            $linkOutput[] = \sprintf('%s-->|%d|%s', $placeNameMap[$from->place], $from->weight, $transitionNodeName);
        } else {
            $linkOutput[] = \sprintf('%s-->%s', $placeNameMap[$from->place], $transitionNodeName);
        }

        if (null !== $to->condition) {
            $label = ($to->weight > 1 ? $to->weight.' ' : '').'['.$to->condition.']';
            $linkOutput[] = \sprintf('%s-->|%s|%s', $transitionNodeName, str_replace("\n", ' ', $this->escape($label)), $placeNameMap[$to->place]);
        } elseif ($to->weight > 1) {
            $linkOutput[] = \sprintf('%s-->|%d|%s', $transitionNodeName, $to->weight, $placeNameMap[$to->place]);
        } else {
            $linkOutput[] = \sprintf('%s-->%s', $transitionNodeName, $placeNameMap[$to->place]);
        }

        return [$transitionOutput, $linkOutput];
    }

    private function styleLink(array $transitionMeta): string
    {
        if (\array_key_exists('color', $transitionMeta)) {
            return \sprintf('linkStyle %d stroke:%s', $this->linkCount, $transitionMeta['color']);
        }

        return '';
    }
}
