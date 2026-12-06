<?php

/*
 * This file is part of the Symfony package.
 *
 * (c) Fabien Potencier <fabien@symfony.com>
 *
 * For the full copyright and license information, please view the LICENSE
 * file that was distributed with this source code.
 */

namespace Symfony\Component\Form\DependencyInjection;

use Symfony\Component\DependencyInjection\Argument\ArgumentInterface;
use Symfony\Component\DependencyInjection\Argument\IteratorArgument;
use Symfony\Component\DependencyInjection\Compiler\CompilerPassInterface;
use Symfony\Component\DependencyInjection\Compiler\PriorityTaggedServiceTrait;
use Symfony\Component\DependencyInjection\Compiler\ServiceLocatorTagPass;
use Symfony\Component\DependencyInjection\ContainerBuilder;
use Symfony\Component\DependencyInjection\Definition;
use Symfony\Component\DependencyInjection\Exception\InvalidArgumentException;
use Symfony\Component\DependencyInjection\Reference;
use Symfony\Component\Form\Attribute\AsFormType;
use Symfony\Component\Form\Attribute\FormField;
use Symfony\Component\Form\DataClassType;
use Symfony\Component\Form\DataTransformerInterface;
use Symfony\Component\Form\Extension\Core\Type\FormType;
use Symfony\Component\Form\Util\StringUtil;

/**
 * Adds all services with the tags "form.type", "form.type_extension" and
 * "form.type_guesser" as arguments of the "form.extension" service.
 *
 * @author Bernhard Schussek <bschussek@gmail.com>
 */
class FormPass implements CompilerPassInterface
{
    use PriorityTaggedServiceTrait;

    public function process(ContainerBuilder $container): void
    {
        if (!$container->hasDefinition('form.extension')) {
            return;
        }

        $definition = $container->getDefinition('form.extension');
        $definition->replaceArgument(0, $this->processFormTypes($container));
        $definition->replaceArgument(1, $this->processFormTypeExtensions($container));
        $definition->replaceArgument(2, $this->processFormTypeGuessers($container));
    }

    private function processFormTypes(ContainerBuilder $container): Reference
    {
        // Get service locator argument
        $servicesMap = [];
        $namespaces = ['Symfony\Component\Form\Extension\Core\Type' => true];
        $csrfTokenIds = [];

        // Builds an array with fully-qualified type class names as keys and service IDs as values
        foreach ($container->findTaggedServiceIds('form.type', true) as $serviceId => $tag) {
            // Add form type service to the service locator
            $serviceDefinition = $container->getDefinition($serviceId);
            $servicesMap[$formType = $serviceDefinition->getClass()] = new Reference($serviceId);
            $namespaces[substr($formType, 0, strrpos($formType, '\\') ?: \strlen($formType))] = true;

            if (isset($tag[0]['csrf_token_id'])) {
                $csrfTokenIds[$formType] = $tag[0]['csrf_token_id'];
            }
        }

        $dataClasses = [];
        $dataClassTypes = [];
        // abstract data classes get a type too, they can be the parent type of concrete ones
        foreach (array_keys($container->findTaggedResourceIds('form.data_class', false)) as $id) {
            $class = $container->getDefinition($id)->getClass();
            $container->setDefinition($typeId = '.form.data_class_type.'.$class, $dataClassTypes[$class] = $this->createDataClassTypeDefinition($container, $class));

            $servicesMap[$class] = new Reference($typeId);
            $dataClasses[] = $class;
            $namespaces[substr($class, 0, strrpos($class, '\\') ?: \strlen($class))] = true;
        }

        if ($container->hasDefinition('console.command.form_debug')) {
            $commandDefinition = $container->getDefinition('console.command.form_debug');
            $commandDefinition->setArgument(1, array_keys($namespaces));
            $commandDefinition->setArgument(2, array_keys($servicesMap));
            $commandDefinition->setArgument('$dataClassTypes', $dataClasses);
        }

        if ($container->hasDefinition('form.type_guesser.type_info.cache_warmer')) {
            $container->getDefinition('form.type_guesser.type_info.cache_warmer')->replaceArgument(0, $this->getGuessedFields($dataClassTypes));
        }

        if ($csrfTokenIds && $container->hasDefinition('form.type_extension.csrf')) {
            $csrfExtension = $container->getDefinition('form.type_extension.csrf');

            if (8 <= \count($csrfExtension->getArguments())) {
                $csrfExtension->replaceArgument(7, $csrfTokenIds);
            }
        }

        return ServiceLocatorTagPass::register($container, $servicesMap);
    }

    private function processFormTypeExtensions(ContainerBuilder $container): array
    {
        $typeExtensions = [];
        $typeExtensionsClasses = [];
        foreach ($this->findAndSortTaggedServices('form.type_extension', $container) as $reference) {
            $serviceId = (string) $reference;
            $serviceDefinition = $container->getDefinition($serviceId);

            $tag = $serviceDefinition->getTag('form.type_extension');
            $typeExtensionClass = $container->getParameterBag()->resolveValue($serviceDefinition->getClass());

            if (isset($tag[0]['extended_type'])) {
                $typeExtensions[$tag[0]['extended_type']][] = new Reference($serviceId);
                $typeExtensionsClasses[] = $typeExtensionClass;
            } else {
                $extendsTypes = false;

                $typeExtensionsClasses[] = $typeExtensionClass;
                $container->getReflectionClass($typeExtensionClass);
                foreach ($typeExtensionClass::getExtendedTypes() as $extendedType) {
                    $typeExtensions[$extendedType][] = new Reference($serviceId);
                    $extendsTypes = true;
                }

                if (!$extendsTypes) {
                    throw new InvalidArgumentException(\sprintf('The getExtendedTypes() method for service "%s" does not return any extended types.', $serviceId));
                }
            }
        }

        foreach ($typeExtensions as $extendedType => $extensions) {
            $typeExtensions[$extendedType] = new IteratorArgument($extensions);
        }

        if ($container->hasDefinition('console.command.form_debug')) {
            $commandDefinition = $container->getDefinition('console.command.form_debug');
            $commandDefinition->setArgument(3, $typeExtensionsClasses);
        }

        return $typeExtensions;
    }

    private function processFormTypeGuessers(ContainerBuilder $container): ArgumentInterface
    {
        $guessers = [];
        $guessersClasses = [];
        foreach ($container->findTaggedServiceIds('form.type_guesser', true) as $serviceId => $tags) {
            $guessers[] = new Reference($serviceId);

            $serviceDefinition = $container->getDefinition($serviceId);
            $guessersClasses[] = $serviceDefinition->getClass();
        }

        if ($container->hasDefinition('console.command.form_debug')) {
            $commandDefinition = $container->getDefinition('console.command.form_debug');
            $commandDefinition->setArgument(4, $guessersClasses);
        }

        return new IteratorArgument($guessers);
    }

    private function createDataClassTypeDefinition(ContainerBuilder $container, string $class): Definition
    {
        $reflector = $container->getReflectionClass($class);
        // the resource registered by getReflectionClass() ignores the attributes of private properties
        $container->addObjectResource($class);

        if (!$attributes = $reflector->getAttributes(AsFormType::class, \ReflectionAttribute::IS_INSTANCEOF)) {
            throw new InvalidArgumentException(\sprintf('The class "%s" is tagged "form.data_class" but has no #[AsFormType] attribute.', $class));
        }
        $asFormData = $attributes[0]->newInstance();
        $options = $asFormData->options;

        if (\array_key_exists('data_class', $options)) {
            throw new InvalidArgumentException(\sprintf('The "data_class" option cannot be set on the #[AsFormType] attribute of class "%s", the class itself is the data class.', $class));
        }
        $options = $this->compileOptionValues($options, \sprintf('the #[AsFormType] attribute of class "%s"', $class), $class, null);

        // the closest parent class with #[AsFormType] adds its fields through its own type, so only the classes below it are read
        $parent = FormType::class;
        $declaringClasses = [$reflector];
        while ($parentReflector = end($declaringClasses)->getParentClass()) {
            if ($parentReflector->getAttributes(AsFormType::class, \ReflectionAttribute::IS_INSTANCEOF)) {
                $parent = $parentReflector->name;
                break;
            }
            $declaringClasses[] = $parentReflector;
        }

        $fields = [];
        foreach (array_reverse($declaringClasses) as $declaringClass) {
            foreach ($declaringClass->getProperties() as $property) {
                if ($property->class !== $declaringClass->name || !$fieldAttributes = $property->getAttributes(FormField::class, \ReflectionAttribute::IS_INSTANCEOF)) {
                    continue;
                }
                // a property redeclared by a child class is read from that child class
                if (!$property->isPrivate() && $reflector->getProperty($property->name)->class !== $property->class) {
                    continue;
                }
                $field = $fieldAttributes[0]->newInstance();
                $context = \sprintf('the #[FormField] attribute of property "%s::$%s"', $property->class, $property->name);

                if (null !== $field->type && !class_exists($field->type)) {
                    throw new InvalidArgumentException(\sprintf('The form type "%s" declared on %s does not exist.', $field->type, $context));
                }
                if (null !== $field->modelTransformer && !is_subclass_of($field->modelTransformer, DataTransformerInterface::class)) {
                    throw new InvalidArgumentException(\sprintf('The model transformer "%s" declared on %s must implement "%s".', $field->modelTransformer, $context, DataTransformerInterface::class));
                }

                $name = $property->name;
                $fieldOptions = $field->options;
                if (null !== $field->name) {
                    if (isset($fieldOptions['property_path'])) {
                        throw new InvalidArgumentException(\sprintf('The "name" argument of %s cannot be combined with the "property_path" option.', $context));
                    }
                    $fieldOptions['property_path'] = $name;
                    $name = $field->name;
                }
                if (isset($fields[$name])) {
                    throw new InvalidArgumentException(\sprintf('Duplicate field "%s" declared on %s.', $name, $context));
                }

                $fields[$name] = [$field->type, $this->compileOptionValues($fieldOptions, $context, $property->class, $property->name)];

                if (null !== $field->modelTransformer) {
                    $fields[$name][] = new Reference($field->modelTransformer);
                }
            }
        }

        // escape option values so that "%" is kept verbatim when the definition is resolved
        $parameterBag = $container->getParameterBag();

        return new Definition(DataClassType::class, [$class, $parent, StringUtil::fqcnToBlockPrefix($class) ?: '', $parameterBag->escapeValue($fields), $parameterBag->escapeValue($options)]);
    }

    /**
     * Lists the fields that have no type, for which the type guessers are called.
     *
     * @param array<class-string, Definition> $dataClassTypes
     *
     * @return array<class-string, list<string>>
     */
    private function getGuessedFields(array $dataClassTypes): array
    {
        $guessedFields = [];

        foreach ($dataClassTypes as $class => $definition) {
            $fields = [];

            // the parent types add their fields to the form of the child class, so the guessers are called with the child class
            do {
                foreach ($definition->getArgument(3) as $name => [$type, $options]) {
                    if (null === $type) {
                        $propertyPath = $options['property_path'] ?? null;
                        $fields[$name] = \is_string($propertyPath) && '' !== $propertyPath && false === strpbrk($propertyPath, '.[]?\\') ? $propertyPath : $name;
                    }
                }
            } while ($definition = $dataClassTypes[$definition->getArgument(1)] ?? null);

            if ($fields) {
                $guessedFields[$class] = array_values($fields);
            }
        }

        return $guessedFields;
    }

    /**
     * @param string          $class    The class declaring the attribute of the options
     * @param string|null     $property The property declaring the #[FormField] attribute, null for the #[AsFormType] attribute
     * @param list<array-key> $keys     The keys leading to the options in the options of the attribute
     */
    private function compileOptionValues(array $options, string $context, string $class, ?string $property, array $keys = []): array
    {
        foreach ($options as $key => $value) {
            $valueKeys = [...$keys, $key];

            if (\is_array($value)) {
                $options[$key] = $this->compileOptionValues($value, $context, $class, $property, $valueKeys);
            } elseif ($value instanceof \Closure) {
                $options[$key] = (new Definition(\Closure::class, [$class, $property, $valueKeys]))
                    ->setFactory([DataClassType::class, 'getOptionClosure']);
            } elseif (!\is_scalar($value) && null !== $value && !$value instanceof \UnitEnum && !$value instanceof Reference) {
                $name = $valueKeys[0].implode('', array_map(static fn ($k) => '['.$k.']', \array_slice($valueKeys, 1)));

                throw new InvalidArgumentException(\sprintf('The "%s" option declared on %s contains a value of type "%s"; only scalar, array, enum, closure and service reference values can be compiled. Use a form type class or a type extension for dynamic options.', $name, $context, get_debug_type($value)));
            }
        }

        return $options;
    }
}
