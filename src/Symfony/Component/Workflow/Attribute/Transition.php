<?php

/*
 * This file is part of the Symfony package.
 *
 * (c) Fabien Potencier <fabien@symfony.com>
 *
 * For the full copyright and license information, please view the LICENSE
 * file that was distributed with this source code.
 */

namespace Symfony\Component\Workflow\Attribute;

use Symfony\Component\Workflow\Arc;

/**
 * Defines a transition of a workflow defined with the AsWorkflow attribute.
 *
 * Use it on the constants of the class, whose values are the names of the transitions.
 * Repeat it on a constant to define several transitions with the same name.
 * A state machine has one input per transition and enters the first matching output place.
 * An unconditional output can be used as the last choice.
 *
 * @author Grégoire Pineau <lyrixx@lyrixx.info>
 */
#[\Attribute(\Attribute::TARGET_CLASS_CONSTANT | \Attribute::IS_REPEATABLE)]
class Transition
{
    use BuildMetadataTrait;

    /**
     * The metadata of the transition, including its description.
     *
     * @var array<string, mixed>
     */
    public readonly array $metadata;

    /**
     * @param \BackedEnum|Arc|string|non-empty-list<\BackedEnum|Arc|string> $from        The input place(s) of the transition, using an Arc to set a weight
     * @param \BackedEnum|Arc|string|non-empty-list<\BackedEnum|Arc|string> $to          The output place(s) of the transition, using an Arc to set a weight or a condition
     * @param string|null                                                   $description The description of the transition, stored under the "description" key of its metadata
     * @param string|null                                                   $guard       An expression that must be true to enable the transition
     * @param array<string, mixed>                                          $metadata    The metadata of the transition
     *
     * @stable-parameter-names
     */
    public function __construct(
        public readonly \BackedEnum|Arc|string|array $from,
        public readonly \BackedEnum|Arc|string|array $to,
        ?string $description = null,
        public readonly ?string $guard = null,
        array $metadata = [],
    ) {
        $this->metadata = self::buildMetadata($metadata, $description);
    }
}
