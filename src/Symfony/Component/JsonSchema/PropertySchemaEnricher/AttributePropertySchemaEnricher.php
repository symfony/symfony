<?php

/*
 * This file is part of the Symfony package.
 *
 * (c) Fabien Potencier <fabien@symfony.com>
 *
 * For the full copyright and license information, please view the LICENSE
 * file that was distributed with this source code.
 */

namespace Symfony\Component\JsonSchema\PropertySchemaEnricher;

use Psr\Container\ContainerInterface;
use Symfony\Component\JsonSchema\Attribute\JsonSchemaConstraint;
use Symfony\Component\JsonSchema\Attribute\JsonSchemaFile;
use Symfony\Component\JsonSchema\Attribute\JsonSchemaFragment;
use Symfony\Component\JsonSchema\Configuration;
use Symfony\Component\JsonSchema\Dialect;
use Symfony\Component\JsonSchema\DialectKeywords;
use Symfony\Component\JsonSchema\Exception\InvalidArgumentException;
use Symfony\Component\JsonSchema\Exception\LogicException;
use Symfony\Component\JsonSchema\SchemaDocument;
use Symfony\Component\JsonSchema\SchemaFragmentProvider\SchemaFragmentProviderInterface;

/**
 * Applies the #[JsonSchemaConstraint], #[JsonSchemaFile] and #[JsonSchemaFragment] attributes.
 *
 * The keywords of #[JsonSchemaConstraint] are applied first, then the schema of #[JsonSchemaFile] and finally the fragment of #[JsonSchemaFragment], each one on top of the previous ones.
 *
 * @experimental
 */
final class AttributePropertySchemaEnricher implements PropertySchemaEnricherInterface
{
    /**
     * @param array<string, SchemaFragmentProviderInterface>|ContainerInterface $schemaFragmentProviders Indexed by the name used in #[JsonSchemaFragment]
     */
    public function __construct(
        private readonly array|ContainerInterface $schemaFragmentProviders = [],
    ) {
    }

    public function enrich(PropertySchema $property, Configuration $config, SchemaDocument $document): PropertySchema
    {
        if (!property_exists($property->class, $property->property)) {
            return $property;
        }

        $required = $property->required;
        $schema = self::applyAttributes(new \ReflectionProperty($property->class, $property->property), $property->schema, $required, $config->dialect, $this->schemaFragmentProviders);

        return $property->withSchema($schema)->withRequired($required);
    }

    /**
     * @internal
     *
     * @param array<string, mixed>                                              $schema
     * @param array<string, SchemaFragmentProviderInterface>|ContainerInterface $schemaFragmentProviders
     *
     * @return array<string, mixed>
     */
    public static function applyAttributes(\ReflectionProperty|\ReflectionParameter $reflector, array $schema, bool &$required, Dialect $dialect, array|ContainerInterface $schemaFragmentProviders = []): array
    {
        foreach ($reflector->getAttributes(JsonSchemaConstraint::class) as $attribute) {
            $constraint = $attribute->newInstance();
            $schema = self::applyConstraint($constraint, $schema, $dialect);
            $required = $constraint->required ?? $required;
        }

        foreach ($reflector->getAttributes(JsonSchemaFile::class) as $attribute) {
            $schema = self::applyFragment($schema, self::readFile($attribute->newInstance()->path, $reflector));
        }

        foreach ($reflector->getAttributes(JsonSchemaFragment::class) as $attribute) {
            $attribute = $attribute->newInstance();

            if (\is_array($schemaFragmentProviders)) {
                $provider = $schemaFragmentProviders[$attribute->provider] ?? null;
            } else {
                $provider = $schemaFragmentProviders->has($attribute->provider) ? $schemaFragmentProviders->get($attribute->provider) : null;
            }

            if (!$provider) {
                throw new LogicException(\sprintf('The schema fragment provider "%s" used on "%s" is not registered: pass it to "SchemaGenerator::create()" or to "%s", or tag its service with "json_schema.schema_fragment_provider".', $attribute->provider, self::describeTarget($reflector), $reflector instanceof \ReflectionProperty ? 'AttributePropertySchemaEnricher' : 'AttributeParameterSchemaEnricher'));
            }

            $schema = self::applyFragment($schema, $provider->getSchemaFragment($attribute->context));
        }

        return $schema;
    }

    /**
     * @internal
     *
     * @param array<string, mixed> $schema
     *
     * @return array<string, mixed>
     */
    public static function applyConstraint(JsonSchemaConstraint $constraint, array $schema, Dialect $dialect): array
    {
        foreach (get_object_vars($constraint) as $keyword => $value) {
            if (null === $value || 'required' === $keyword) {
                continue;
            }

            $schema = match ($keyword) {
                'enum' => DialectKeywords::enum($schema, $value),
                'const' => [...$schema, ...$dialect->const($value)],
                'exclusiveMinimum' => [...$schema, ...$dialect->exclusiveMinimum($value)],
                'exclusiveMaximum' => [...$schema, ...$dialect->exclusiveMaximum($value)],
                'example' => [...$schema, ...$dialect->example($value)],
                default => [...$schema, $keyword => $value],
            };
        }

        return $schema;
    }

    private static function describeTarget(\ReflectionProperty|\ReflectionParameter $reflector): string
    {
        if ($reflector instanceof \ReflectionProperty) {
            return $reflector->class.'::$'.$reflector->name;
        }

        return \sprintf('%s%s($%s)', $reflector->getDeclaringClass() ? $reflector->getDeclaringClass()->name.'::' : '', $reflector->getDeclaringFunction()->name, $reflector->name);
    }

    /**
     * @return array<string, mixed>
     */
    private static function readFile(string $path, \ReflectionProperty|\ReflectionParameter $reflector): array
    {
        if (!preg_match('{^(?:[/\\\\]|[a-zA-Z]:[/\\\\]|[a-zA-Z][a-zA-Z0-9+.-]*://)}', $path)) {
            throw new InvalidArgumentException(\sprintf('The schema file "%s" used on "%s" must be an absolute path, as a relative one depends on the current working directory.', $path, self::describeTarget($reflector)));
        }

        if (!is_file($path) || !is_readable($path)) {
            throw new InvalidArgumentException(\sprintf('The schema file "%s" used on "%s" is not readable.', $path, self::describeTarget($reflector)));
        }

        try {
            $schema = json_decode((string) file_get_contents($path), true, flags: \JSON_THROW_ON_ERROR);
        } catch (\JsonException $e) {
            throw new InvalidArgumentException(\sprintf('The schema file "%s" used on "%s" does not contain valid JSON: %s', $path, self::describeTarget($reflector), $e->getMessage()), 0, $e);
        }

        if (!\is_array($schema) || ($schema && array_is_list($schema))) {
            throw new InvalidArgumentException(\sprintf('The schema file "%s" used on "%s" must contain a JSON object.', $path, self::describeTarget($reflector)));
        }

        return $schema;
    }

    /**
     * Replaces the keywords of the schema by the ones of the fragment, like #[JsonSchemaConstraint] does.
     *
     * @param array<string, mixed> $schema
     * @param array<string, mixed> $fragment
     *
     * @return array<string, mixed>
     */
    private static function applyFragment(array $schema, array $fragment): array
    {
        if (\is_array($fragment['enum'] ?? null)) {
            // null stays allowed when the schema allows it
            $fragment['enum'] = DialectKeywords::enum([...$schema, ...array_diff_key($fragment, ['enum' => true])], $fragment['enum'])['enum'];
        }

        return [...$schema, ...$fragment];
    }
}
