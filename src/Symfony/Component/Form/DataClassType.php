<?php

/*
 * This file is part of the Symfony package.
 *
 * (c) Fabien Potencier <fabien@symfony.com>
 *
 * For the full copyright and license information, please view the LICENSE
 * file that was distributed with this source code.
 */

namespace Symfony\Component\Form;

use Symfony\Component\Form\Attribute\AsFormType;
use Symfony\Component\Form\Attribute\FormField;
use Symfony\Component\OptionsResolver\OptionsResolver;

/**
 * A form type derived at compile time from a class marked with the AsFormType attribute.
 *
 * @author Benjamin Georgeault <git@wedgesama.fr>
 *
 * @internal
 */
final class DataClassType extends AbstractType
{
    /**
     * @param class-string                                                                                      $dataClass
     * @param class-string                                                                                      $parent
     * @param array<string, array{0: class-string|null, 1: array<string, mixed>, 2?: DataTransformerInterface}> $fields
     * @param array<string, mixed>                                                                              $options
     */
    public function __construct(
        private string $dataClass,
        private string $parent,
        private string $blockPrefix,
        private array $fields,
        private array $options,
    ) {
    }

    public function getParent(): string
    {
        return $this->parent;
    }

    public function configureOptions(OptionsResolver $resolver): void
    {
        $resolver->setDefaults($this->options + ['data_class' => $this->dataClass]);
    }

    public function buildForm(FormBuilderInterface $builder, array $options): void
    {
        foreach ($this->fields as $name => [$type, $fieldOptions]) {
            $builder->add($name, $type, $fieldOptions);

            if (isset($this->fields[$name][2])) {
                $builder->get($name)->addModelTransformer($this->fields[$name][2]);
            }
        }
    }

    public function getBlockPrefix(): string
    {
        return $this->blockPrefix;
    }

    /**
     * @return class-string
     */
    public function getDataClass(): string
    {
        return $this->dataClass;
    }

    /**
     * Reads a closure from the options of the attribute declaring it, as closures cannot be dumped in the container.
     *
     * @param class-string    $class    The class declaring the attribute
     * @param string|null     $property The property declaring the #[FormField] attribute, null for the #[AsFormType] attribute
     * @param list<array-key> $keys     The keys leading to the closure in the options of the attribute
     */
    public static function getOptionClosure(string $class, ?string $property, array $keys): \Closure
    {
        $attributes = null === $property
            ? (new \ReflectionClass($class))->getAttributes(AsFormType::class, \ReflectionAttribute::IS_INSTANCEOF)
            : (new \ReflectionProperty($class, $property))->getAttributes(FormField::class, \ReflectionAttribute::IS_INSTANCEOF);
        $value = $attributes[0]->newInstance()->options;

        foreach ($keys as $key) {
            $value = $value[$key];
        }

        return $value;
    }
}
