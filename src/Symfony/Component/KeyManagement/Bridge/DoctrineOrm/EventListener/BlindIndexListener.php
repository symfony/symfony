<?php

/*
 * This file is part of the Symfony package.
 *
 * (c) Fabien Potencier <fabien@symfony.com>
 *
 * For the full copyright and license information, please view the LICENSE
 * file that was distributed with this source code.
 */

namespace Symfony\Component\KeyManagement\Bridge\DoctrineOrm\EventListener;

use Doctrine\ORM\Event\OnFlushEventArgs;
use Doctrine\ORM\Mapping\ClassMetadata;
use Psr\Container\ContainerInterface;
use Symfony\Component\KeyManagement\BlindIndexInterface;
use Symfony\Component\KeyManagement\Bridge\DoctrineOrm\Attribute\BlindIndexed;

/**
 * Fills the properties marked with {@see BlindIndexed} from the ones they index.
 *
 * It runs on `onFlush` rather than on `prePersist` and `preUpdate`, for one reason that matters:
 * `prePersist` is dispatched when `persist()` is called, not when the flush happens, so an
 * application that persists an entity before filling it would have written an empty tag and lost
 * the row for every search. `onFlush` sees the values the INSERT is about to carry, whatever the
 * order the application did things in, and both cases then take the same path.
 *
 * A tag is derived on every flush of an entity that carries one, not only when the value changed:
 * it costs a keyed digest, the index key is unwrapped once per process, and a row whose tag was
 * written before the index existed repairs itself the next time it is saved. The change set is
 * only recomputed when the tag actually differs from what the property held.
 *
 * @author Florent Morselli <florent.morselli@spomky-labs.com>
 *
 * @experimental
 */
final class BlindIndexListener
{
    /**
     * @var array<class-string, list<array{list<\ReflectionProperty>, \ReflectionProperty, \ReflectionProperty, string}>>
     */
    private array $indexed = [];

    /**
     * @param ContainerInterface $indexes The blind indexes of the application, each a {@see BlindIndexInterface}, keyed by the name it carries
     */
    public function __construct(
        private readonly ContainerInterface $indexes,
    ) {
    }

    public function onFlush(OnFlushEventArgs $event): void
    {
        $manager = $event->getObjectManager();
        $unitOfWork = $manager->getUnitOfWork();

        foreach ([$unitOfWork->getScheduledEntityInsertions(), $unitOfWork->getScheduledEntityUpdates()] as $entities) {
            foreach ($entities as $entity) {
                $classMetadata = $manager->getClassMetadata($entity::class);

                if ($this->fill($entity, $classMetadata)) {
                    $unitOfWork->recomputeSingleEntityChangeSet($classMetadata, $entity);
                }
            }
        }
    }

    /**
     * @return bool Whether any tag was written, and the change set therefore has to be recomputed
     */
    private function fill(object $entity, ClassMetadata $classMetadata): bool
    {
        $written = false;

        foreach ($this->indexedProperties($classMetadata) as [$path, $source, $target, $index]) {
            $object = $entity;
            foreach ($path as $embedded) {
                if (!$embedded->isInitialized($object) || null === $object = $embedded->getValue($object)) {
                    continue 2;
                }
            }

            if (!$source->isInitialized($object)) {
                continue;
            }

            $value = $source->getValue($object);
            if (null !== $value && !\is_string($value) && !$value instanceof \Stringable) {
                throw new \LogicException(\sprintf('The property "%s::$%s" holds a value of type "%s", which "%s" cannot index: a blind index is derived from a string.', $object::class, $source->name, get_debug_type($value), BlindIndexed::class));
            }

            $tag = null === $value ? null : $this->indexes->get($index)->of($value);

            if (!$target->isInitialized($object) || $target->getValue($object) !== $tag) {
                $target->setValue($object, $tag);
                $written = true;
            }
        }

        return $written;
    }

    /**
     * The reflection is resolved once per class.
     *
     * A flush walks every entity it holds, and most of them carry no index at all.
     *
     * @return list<array{list<\ReflectionProperty>, \ReflectionProperty, \ReflectionProperty, string}> The properties leading to the embeddable that holds the index, empty for the entity itself, then the source, the target and the name of the index
     */
    private function indexedProperties(ClassMetadata $classMetadata): array
    {
        $class = $classMetadata->getName();

        if (isset($this->indexed[$class])) {
            return $this->indexed[$class];
        }

        $holders = ['' => [$class, []]];
        foreach ($classMetadata->embeddedClasses as $field => $embedded) {
            [$holder, $path] = $holders[null === $embedded->declaredField ? '' : $embedded->declaredField.'.'];
            $path[] = self::propertiesOf($holder)[$embedded->originalField ?? $field];
            $holders[$field.'.'] = [$embedded->class, $path];
        }

        $indexed = [];
        foreach ($holders as $prefix => [$holder, $path]) {
            $properties = self::propertiesOf($holder);

            foreach ($properties as $target) {
                foreach ($target->getAttributes(BlindIndexed::class) as $attribute) {
                    $attribute = $attribute->newInstance();

                    if (!isset($properties[$attribute->property])) {
                        throw new \LogicException(\sprintf('The property "%s::$%s" is indexed by "%s::$%s", but no such property is declared on that entity.', $holder, $attribute->property, $holder, $target->name));
                    }

                    if (!$classMetadata->hasField($prefix.$target->name)) {
                        throw new \LogicException(\sprintf('The property "%s::$%s" carries "%s" but is not a mapped column, so the tag it holds would never be persisted.', $holder, $target->name, BlindIndexed::class));
                    }

                    $source = $properties[$attribute->property];
                    if ((null === $source->getType() || $source->getType()->allowsNull()) && !($target->getType()?->allowsNull() ?? true)) {
                        throw new \LogicException(\sprintf('The property "%s::$%s" may be null, but "%s::$%s", which indexes it, does not accept null: declare it nullable.', $holder, $source->name, $holder, $target->name));
                    }

                    if (!$this->indexes->has($attribute->index)) {
                        throw new \LogicException(\sprintf('No blind index named "%s" is registered, as "%s::$%s" requires. Tag an index service with that name, or check the name the attribute states.', $attribute->index, $holder, $target->name));
                    }

                    $indexed[] = [$path, $source, $target, $attribute->index];
                }
            }
        }

        return $this->indexed[$class] = $indexed;
    }

    /**
     * @param class-string $class
     *
     * @return array<string, \ReflectionProperty>
     */
    private static function propertiesOf(string $class): array
    {
        $properties = [];
        for ($reflection = new \ReflectionClass($class); false !== $reflection; $reflection = $reflection->getParentClass()) {
            foreach ($reflection->getProperties() as $property) {
                $properties[$property->name] ??= $property;
            }
        }

        return $properties;
    }
}
