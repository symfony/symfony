<?php

/*
 * This file is part of the Symfony package.
 *
 * (c) Fabien Potencier <fabien@symfony.com>
 *
 * For the full copyright and license information, please view the LICENSE
 * file that was distributed with this source code.
 */

namespace Symfony\Component\JsonSchema\Attribute;

use Symfony\Component\JsonSchema\SchemaFragmentProvider\SchemaFragmentProviderInterface;

/**
 * Adds the schema fragment of a {@see SchemaFragmentProviderInterface} to the schema of a property or a parameter, each time the schema is generated.
 *
 * @experimental
 */
#[\Attribute(\Attribute::TARGET_PROPERTY | \Attribute::TARGET_PARAMETER)]
final class JsonSchemaFragment
{
    /**
     * @param string               $provider The name the provider is registered with, its service ID by default
     * @param array<string, mixed> $context  Passed to the provider, to let several properties share it
     */
    public function __construct(
        public readonly string $provider,
        public readonly array $context = [],
    ) {
    }
}
