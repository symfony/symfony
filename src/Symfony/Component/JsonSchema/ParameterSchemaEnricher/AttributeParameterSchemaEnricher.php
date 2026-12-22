<?php

/*
 * This file is part of the Symfony package.
 *
 * (c) Fabien Potencier <fabien@symfony.com>
 *
 * For the full copyright and license information, please view the LICENSE
 * file that was distributed with this source code.
 */

namespace Symfony\Component\JsonSchema\ParameterSchemaEnricher;

use Psr\Container\ContainerInterface;
use Symfony\Component\JsonSchema\Configuration;
use Symfony\Component\JsonSchema\PropertySchemaEnricher\AttributePropertySchemaEnricher;
use Symfony\Component\JsonSchema\SchemaDocument;
use Symfony\Component\JsonSchema\SchemaFragmentProvider\SchemaFragmentProviderInterface;

/**
 * Applies the #[JsonSchemaConstraint], #[JsonSchemaFile] and #[JsonSchemaFragment] attributes, the same way as {@see AttributePropertySchemaEnricher}.
 *
 * @experimental
 */
final class AttributeParameterSchemaEnricher implements ParameterSchemaEnricherInterface
{
    /**
     * @param array<string, SchemaFragmentProviderInterface>|ContainerInterface $schemaFragmentProviders Indexed by the name used in #[JsonSchemaFragment]
     */
    public function __construct(
        private readonly array|ContainerInterface $schemaFragmentProviders = [],
    ) {
    }

    public function enrich(ParameterSchema $parameter, Configuration $config, SchemaDocument $document): ParameterSchema
    {
        $required = $parameter->required;
        $schema = AttributePropertySchemaEnricher::applyAttributes($parameter->parameter, $parameter->schema, $required, $config->dialect, $this->schemaFragmentProviders);

        return $parameter->withSchema($schema)->withRequired($required);
    }
}
