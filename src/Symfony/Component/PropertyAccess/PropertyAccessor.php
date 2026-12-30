<?php

/*
 * This file is part of the Symfony package.
 *
 * (c) Fabien Potencier <fabien@symfony.com>
 *
 * For the full copyright and license information, please view the LICENSE
 * file that was distributed with this source code.
 */

namespace Symfony\Component\PropertyAccess;

use Psr\Cache\CacheItemPoolInterface;
use Psr\Log\LoggerInterface;
use Psr\Log\NullLogger;
use Symfony\Component\Cache\Adapter\AdapterInterface;
use Symfony\Component\Cache\Adapter\ApcuAdapter;
use Symfony\Component\Cache\Adapter\NullAdapter;
use Symfony\Component\PropertyAccess\Exception\AccessException;
use Symfony\Component\PropertyAccess\Exception\InvalidArgumentException;
use Symfony\Component\PropertyAccess\Exception\InvalidTypeException;
use Symfony\Component\PropertyAccess\Exception\NoSuchIndexException;
use Symfony\Component\PropertyAccess\Exception\NoSuchPropertyException;
use Symfony\Component\PropertyAccess\Exception\UnexpectedTypeException;
use Symfony\Component\PropertyAccess\Exception\UninitializedPropertyException;
use Symfony\Component\PropertyInfo\Extractor\ReflectionExtractor;
use Symfony\Component\PropertyInfo\PropertyReadInfo;
use Symfony\Component\PropertyInfo\PropertyReadInfoExtractorInterface;
use Symfony\Component\PropertyInfo\PropertyWriteInfo;
use Symfony\Component\PropertyInfo\PropertyWriteInfoExtractorInterface;

/**
 * Default implementation of {@link PropertyAccessorInterface}.
 *
 * @author Bernhard Schussek <bschussek@gmail.com>
 * @author Kévin Dunglas <dunglas@gmail.com>
 * @author Nicolas Grekas <p@tchwork.com>
 */
class PropertyAccessor implements PropertyAccessorInterface
{
    /** @var int Allow none of the magic methods */
    public const DISALLOW_MAGIC_METHODS = ReflectionExtractor::DISALLOW_MAGIC_METHODS;
    /** @var int Allow magic __get methods */
    public const MAGIC_GET = ReflectionExtractor::ALLOW_MAGIC_GET;
    /** @var int Allow magic __set methods */
    public const MAGIC_SET = ReflectionExtractor::ALLOW_MAGIC_SET;
    /** @var int Allow magic __call methods */
    public const MAGIC_CALL = ReflectionExtractor::ALLOW_MAGIC_CALL;

    public const DO_NOT_THROW = 0;
    public const THROW_ON_INVALID_INDEX = 1;
    public const THROW_ON_INVALID_PROPERTY_PATH = 2;

    private const VALUE = 0;
    private const REF = 1;
    private const IS_REF_CHAINED = 2;
    private const CACHE_PREFIX_READ = 'r';
    private const CACHE_PREFIX_WRITE = 'w';
    private const RESULT_PROTO = [self::VALUE => null];

    private static array $dynamicPropertiesCache = [];
    private static array $readonlyPropertiesCache = [];
    private static array $untypedPropertiesCache = [];

    private bool $ignoreInvalidIndices;
    private bool $ignoreInvalidProperty;
    private ?CacheItemPoolInterface $cacheItemPool;
    private array $propertyPathCache = [];
    private PropertyReadInfoExtractorInterface $readInfoExtractor;
    private PropertyWriteInfoExtractorInterface $writeInfoExtractor;
    private array $readPropertyCache = [];
    private array $writePropertyCache = [];

    /**
     * Should not be used by application code. Use
     * {@link PropertyAccess::createPropertyAccessor()} instead.
     *
     * @param int  $magicMethodsFlags A bitwise combination of the MAGIC_* constants
     *                                to specify the allowed magic methods (__get, __set, __call)
     *                                or self::DISALLOW_MAGIC_METHODS for none
     * @param int  $throw             A bitwise combination of the THROW_* constants
     *                                to specify when exceptions should be thrown
     * @param bool $wildcardReads     Whether "[*]" expands to every element of a collection when reading
     */
    public function __construct(
        private int $magicMethodsFlags = self::MAGIC_GET | self::MAGIC_SET,
        int $throw = self::THROW_ON_INVALID_PROPERTY_PATH,
        ?CacheItemPoolInterface $cacheItemPool = null,
        ?PropertyReadInfoExtractorInterface $readInfoExtractor = null,
        ?PropertyWriteInfoExtractorInterface $writeInfoExtractor = null,
        private bool $wildcardReads = false,
    ) {
        $this->ignoreInvalidIndices = 0 === ($throw & self::THROW_ON_INVALID_INDEX);
        $this->cacheItemPool = $cacheItemPool instanceof NullAdapter ? null : $cacheItemPool; // Replace the NullAdapter by the null value
        $this->ignoreInvalidProperty = 0 === ($throw & self::THROW_ON_INVALID_PROPERTY_PATH);
        $this->readInfoExtractor = $readInfoExtractor ?? new ReflectionExtractor([], null, null, false);
        $this->writeInfoExtractor = $writeInfoExtractor ?? new ReflectionExtractor(['set'], null, null, false);
    }

    public function getValue(object|array $objectOrArray, string|PropertyPathInterface $propertyPath): mixed
    {
        if (\is_object($objectOrArray) && (\is_string($propertyPath) || $propertyPath instanceof PropertyPath) && (false === strpbrk($path = (string) $propertyPath, '.[?') || $objectOrArray instanceof \stdClass && property_exists($objectOrArray, $path))) {
            return $this->readProperty($objectOrArray, $path, $this->ignoreInvalidProperty, false, false, true);
        }

        $propertyPath = $this->getPropertyPath($propertyPath);

        $start = 0;
        if (\is_array($objectOrArray) && PropertyPath::class === $propertyPath::class && $propertyPath->isIndex(0)) {
            $indices = $propertyPath->getElements();
            if (!isset($indices[1])) {
                $index = $indices[0];
                if (!$this->wildcardReads || '*' !== $index) {
                    if ($this->wildcardReads) {
                        $index = $this->unescapeWildcard($index);
                    }

                    if ($this->ignoreInvalidIndices || isset($objectOrArray[$index])) {
                        return $objectOrArray[$index] ?? null;
                    }
                }
            } elseif (!$this->wildcardReads) {
                // Walk nested arrays directly and resume the regular traversal at the first other step
                foreach ($indices as $i => $index) {
                    if (($i && !$propertyPath->isIndex($i)) || !isset($objectOrArray[$index])) {
                        break;
                    }
                    if (!isset($indices[$i + 1])) {
                        return $objectOrArray[$index];
                    }
                    if (!\is_array($objectOrArray[$index]) && !\is_object($objectOrArray[$index])) {
                        break;
                    }
                    $objectOrArray = $objectOrArray[$index];
                    ++$start;
                    if (\is_object($objectOrArray)) {
                        break;
                    }
                }
            }
        }

        $propertyValues = $this->readPropertiesUntil([self::VALUE => $objectOrArray], $propertyPath, $propertyPath->getLength(), $this->ignoreInvalidIndices, true, $start);

        return $propertyValues[\count($propertyValues) - 1][self::VALUE];
    }

    public function setValue(object|array &$objectOrArray, string|PropertyPathInterface $propertyPath, mixed $value): void
    {
        if (\is_object($objectOrArray) && (\is_string($propertyPath) || $propertyPath instanceof PropertyPath) && (false === strpbrk((string) $propertyPath, '.[') || $objectOrArray instanceof \stdClass && property_exists($objectOrArray, $propertyPath))) {
            $zval = [
                self::VALUE => $objectOrArray,
            ];

            try {
                $this->writeProperty($zval, $propertyPath, $value);

                return;
            } catch (\TypeError $e) {
                self::throwInvalidArgumentException($e->getMessage(), $e->getTrace(), 0, $propertyPath, $e);
                // It wasn't thrown in this class so rethrow it
                throw $e;
            }
        }

        $propertyPath = $this->getPropertyPath($propertyPath);

        if ($this->wildcardReads && $this->hasWildcard($propertyPath)) {
            throw new InvalidArgumentException(\sprintf('Cannot write to the property path "%s" because it contains a wildcard.', $propertyPath));
        }

        if (\is_array($objectOrArray) && PropertyPath::class === $propertyPath::class && 1 === $propertyPath->getLength() && $propertyPath->isIndex(0)) {
            $objectOrArray[$this->unescapeWildcard($propertyPath->getElement(0))] = $value;

            return;
        }

        $zval = [
            self::VALUE => $objectOrArray,
            self::REF => &$objectOrArray,
        ];
        $propertyValues = $this->readPropertiesUntil($zval, $propertyPath, $propertyPath->getLength() - 1);
        $overwrite = true;

        try {
            for ($i = \count($propertyValues) - 1; 0 <= $i; --$i) {
                $zval = $propertyValues[$i];
                unset($propertyValues[$i]);

                // You only need set value for current element if:
                // 1. it's the parent of the last index element
                // OR
                // 2. its child is not passed by reference
                //
                // This may avoid unnecessary value setting process for array elements.
                // For example:
                // '[a][b][c]' => 'old-value'
                // If you want to change its value to 'new-value',
                // you only need set value for '[a][b][c]' and it's safe to ignore '[a][b]' and '[a]'
                if ($overwrite) {
                    $property = $propertyPath->getElement($i);

                    if ($propertyPath->isIndex($i)) {
                        $property = $this->unescapeWildcard($property);

                        if ($overwrite = !isset($zval[self::REF])) {
                            $ref = &$zval[self::REF];
                            $ref = $zval[self::VALUE];
                        }
                        $this->writeIndex($zval, $property, $value);
                        if ($overwrite) {
                            $zval[self::VALUE] = $zval[self::REF];
                        }
                    } else {
                        $this->writeProperty($zval, $property, $value);
                    }

                    // if current element is an object
                    // OR
                    // if current element's reference chain is not broken - current element
                    // as well as all its ancients in the property path are all passed by reference,
                    // then there is no need to continue the value setting process
                    if (\is_object($zval[self::VALUE]) || isset($zval[self::IS_REF_CHAINED])) {
                        break;
                    }
                }

                $value = $zval[self::VALUE];
            }
        } catch (\TypeError $e) {
            self::throwInvalidArgumentException($e->getMessage(), $e->getTrace(), 0, $propertyPath, $e);

            // It wasn't thrown in this class so rethrow it
            throw $e;
        }
    }

    private static function throwInvalidArgumentException(string $message, array $trace, int $i, string $propertyPath, ?\Throwable $previous = null): void
    {
        if (!isset($trace[$i]['file']) || __FILE__ !== $trace[$i]['file']) {
            return;
        }
        if (preg_match('/^(?:\S+(?:\0.*)?::\S+|\S+@anonymous)\(\): Argument #\d+ \(\$\S+\) must be of type (\S+), (\S+) given/s', $message, $matches)) {
            [, $expectedType, $actualType] = $matches;

            throw new InvalidTypeException($expectedType, $actualType, $propertyPath, $previous);
        }
        if (preg_match('/^Cannot assign (\S+) to property \S+(?:\0.*)?::\$\S+ of type (\S+)$/s', $message, $matches)) {
            [, $actualType, $expectedType] = $matches;

            throw new InvalidTypeException($expectedType, $actualType, $propertyPath, $previous);
        }
    }

    public function isReadable(object|array $objectOrArray, string|PropertyPathInterface $propertyPath): bool
    {
        if (!$propertyPath instanceof PropertyPathInterface) {
            $propertyPath = $this->getPropertyPath($propertyPath);
        }

        try {
            $zval = [
                self::VALUE => $objectOrArray,
            ];

            // handle stdClass with properties with a dot in the name
            if ($objectOrArray instanceof \stdClass && $propertyPath instanceof PropertyPath && str_contains($propertyPath, '.') && property_exists($objectOrArray, $propertyPath)) {
                $this->readProperty($objectOrArray, $propertyPath, $this->ignoreInvalidProperty);
            } elseif (\is_object($objectOrArray) && $propertyPath instanceof PropertyPath && 1 === $propertyPath->getLength() && !$propertyPath->isIndex(0)) {
                $this->readProperty($objectOrArray, $propertyPath->getElement(0), $this->ignoreInvalidProperty, $propertyPath->isNullSafe(0), false, true);
            } else {
                $this->readPropertiesUntil($zval, $propertyPath, $propertyPath->getLength(), $this->ignoreInvalidIndices, true);
            }

            return true;
        } catch (AccessException|UnexpectedTypeException) {
            return false;
        }
    }

    public function isWritable(object|array $objectOrArray, string|PropertyPathInterface $propertyPath): bool
    {
        $propertyPath = $this->getPropertyPath($propertyPath);

        if ($this->wildcardReads && $this->hasWildcard($propertyPath)) {
            return false;
        }

        try {
            $zval = [
                self::VALUE => $objectOrArray,
            ];

            // handle stdClass with properties with a dot in the name
            if ($objectOrArray instanceof \stdClass && $propertyPath instanceof PropertyPath && str_contains($propertyPath, '.') && property_exists($objectOrArray, $propertyPath)) {
                $this->readProperty($objectOrArray, $propertyPath, $this->ignoreInvalidProperty);

                return true;
            }

            $propertyValues = $this->readPropertiesUntil($zval, $propertyPath, $propertyPath->getLength() - 1);

            for ($i = \count($propertyValues) - 1; 0 <= $i; --$i) {
                $zval = $propertyValues[$i];
                unset($propertyValues[$i]);

                if ($propertyPath->isIndex($i)) {
                    if (!$zval[self::VALUE] instanceof \ArrayAccess && !\is_array($zval[self::VALUE])) {
                        return false;
                    }
                } elseif (!\is_object($zval[self::VALUE]) || !$this->isPropertyWritable($zval[self::VALUE], $propertyPath->getElement($i))) {
                    return false;
                }

                if (\is_object($zval[self::VALUE])) {
                    return true;
                }
            }

            return true;
        } catch (AccessException|UnexpectedTypeException) {
            return false;
        }
    }

    /**
     * Reads the path from an object up to a given path index.
     *
     * @throws UnexpectedTypeException if a value within the path is neither object nor array
     * @throws NoSuchIndexException    If a non-existing index is accessed
     */
    private function readPropertiesUntil(array $zval, PropertyPathInterface $propertyPath, int $lastIndex, bool $ignoreInvalidIndices = true, bool $expandWildcards = false, int $startIndex = 0): array
    {
        if (!\is_object($zval[self::VALUE]) && !\is_array($zval[self::VALUE])) {
            throw new UnexpectedTypeException($zval[self::VALUE], $propertyPath, $startIndex);
        }

        // Add the root object to the list
        $propertyValues = [$zval];

        for ($i = $startIndex; $i < $lastIndex; ++$i) {
            $property = $propertyPath->getElement($i);
            $isIndex = $propertyPath->isIndex($i);
            $isNullSafe = $propertyPath->isNullSafe($i);

            if ($this->wildcardReads && $expandWildcards && $isIndex && '*' === $property) {
                $propertyValues[] = [self::VALUE => $this->expandWildcard($zval, $propertyPath, $i + 1, $lastIndex, $ignoreInvalidIndices)];

                break;
            }

            if ($isIndex) {
                if ($this->wildcardReads) {
                    $property = $this->unescapeWildcard($property);
                }

                if (\is_array($zval[self::VALUE]) && !isset($zval[self::REF]) && isset($zval[self::VALUE][$property])) {
                    $zval = [self::VALUE => $zval[self::VALUE][$property]];
                } else {
                    // Create missing nested arrays on demand
                    if (($zval[self::VALUE] instanceof \ArrayAccess && !$zval[self::VALUE]->offsetExists($property))
                        || (\is_array($zval[self::VALUE]) && !isset($zval[self::VALUE][$property]) && !\array_key_exists($property, $zval[self::VALUE]))
                    ) {
                        if (!$ignoreInvalidIndices && !$isNullSafe) {
                            if (!\is_array($zval[self::VALUE])) {
                                if (!$zval[self::VALUE] instanceof \Traversable) {
                                    throw new NoSuchIndexException(\sprintf('Cannot read index "%s" while trying to traverse path "%s".', $property, (string) $propertyPath));
                                }

                                $zval[self::VALUE] = iterator_to_array($zval[self::VALUE]);
                            }

                            throw new NoSuchIndexException(\sprintf('Cannot read index "%s" while trying to traverse path "%s". Available indices are "%s".', $property, (string) $propertyPath, print_r(array_keys($zval[self::VALUE]), true)));
                        }

                        // Reading stops at a missing null-safe index, but writing creates the nested array
                        if ($i + 1 < $propertyPath->getLength() && (!$isNullSafe || $lastIndex < $propertyPath->getLength())) {
                            if (isset($zval[self::REF])) {
                                $zval[self::VALUE][$property] = [];
                                $zval[self::REF] = $zval[self::VALUE];
                            } else {
                                $zval[self::VALUE] = [$property => []];
                            }
                        }
                    }

                    $zval = $this->readIndex($zval, $property);
                }
            } elseif ($isNullSafe && !\is_object($zval[self::VALUE])) {
                $zval[self::VALUE] = null;
            } else {
                $zval = $this->readProperty($zval[self::VALUE], $property, $this->ignoreInvalidProperty, $isNullSafe, isset($zval[self::REF]));
            }

            // the final value of the path must not be validated
            if ($i + 1 < $propertyPath->getLength() && !\is_object($zval[self::VALUE]) && !\is_array($zval[self::VALUE]) && !$isNullSafe) {
                throw new UnexpectedTypeException($zval[self::VALUE], $propertyPath, $i + 1);
            }

            if (isset($zval[self::REF]) && (0 === $i || isset($propertyValues[$i - 1][self::IS_REF_CHAINED]))) {
                // Set the IS_REF_CHAINED flag to true if:
                // current property is passed by reference and
                // it is the first element in the property path or
                // the IS_REF_CHAINED flag of its parent element is true
                // Basically, this flag is true only when the reference chain from the top element to current element is not broken
                $zval[self::IS_REF_CHAINED] = true;
            }

            $propertyValues[] = $zval;

            if ($isNullSafe && null === $zval[self::VALUE]) {
                break;
            }
        }

        return $propertyValues;
    }

    /**
     * Reads the rest of the path from every element of a collection.
     *
     * @throws NoSuchIndexException If the value cannot be iterated over
     */
    private function expandWildcard(array $zval, PropertyPathInterface $propertyPath, int $nextIndex, int $lastIndex, bool $ignoreInvalidIndices): array
    {
        if (!is_iterable($zval[self::VALUE])) {
            throw new NoSuchIndexException(\sprintf('Cannot expand the wildcard in path "%s" because the value of type "%s" is not iterable.', $propertyPath, get_debug_type($zval[self::VALUE])));
        }

        $values = [];
        $property = $index = null;
        $nullSafe = false;

        if ($nextIndex + 1 === $lastIndex) {
            $element = $propertyPath->getElement($nextIndex);

            if (!$propertyPath->isIndex($nextIndex)) {
                $property = $element;
                $nullSafe = $propertyPath->isNullSafe($nextIndex);
            } elseif ('*' !== $element) {
                $index = $this->unescapeWildcard($element);
            }
        }

        foreach ($zval[self::VALUE] as $value) {
            if (null !== $index && \is_array($value) && isset($value[$index])) {
                $value = $value[$index];
            } elseif (null !== $property && \is_object($value)) {
                $value = $this->readProperty($value, $property, $this->ignoreInvalidProperty, $nullSafe, false, true);
            } elseif ($nextIndex < $lastIndex && (null !== $value || !$propertyPath->isNullSafe($nextIndex - 1))) {
                $branch = $this->readPropertiesUntil([self::VALUE => $value], $propertyPath, $lastIndex, $ignoreInvalidIndices, true, $nextIndex);
                $value = $branch[\count($branch) - 1][self::VALUE];
            }

            $values[] = $value;
        }

        return $values;
    }

    private function hasWildcard(PropertyPathInterface $propertyPath): bool
    {
        for ($i = 0, $length = $propertyPath->getLength(); $i < $length; ++$i) {
            if ($propertyPath->isIndex($i) && '*' === $propertyPath->getElement($i)) {
                return true;
            }
        }

        return false;
    }

    private function unescapeWildcard(string $index): string
    {
        $backslashes = strspn($index, '\\');

        return $this->wildcardReads && 0 < $backslashes && $backslashes === \strlen($index) - 1 && '*' === $index[$backslashes] ? substr($index, 1) : $index;
    }

    /**
     * Reads a key from an array-like structure.
     *
     * @throws NoSuchIndexException If the array does not implement \ArrayAccess or it is not an array
     */
    private function readIndex(array $zval, string|int $index): array
    {
        if (!$zval[self::VALUE] instanceof \ArrayAccess && !\is_array($zval[self::VALUE])) {
            throw new NoSuchIndexException(\sprintf('Cannot read index "%s" from object of type "%s" because it doesn\'t implement \ArrayAccess.', $index, get_debug_type($zval[self::VALUE])));
        }

        $result = self::RESULT_PROTO;

        if (isset($zval[self::VALUE][$index])) {
            $result[self::VALUE] = $zval[self::VALUE][$index];

            if (!isset($zval[self::REF])) {
                // Save creating references when doing read-only lookups
            } elseif (\is_array($zval[self::VALUE])) {
                $result[self::REF] = &$zval[self::REF][$index];
            } elseif (\is_object($result[self::VALUE])) {
                $result[self::REF] = $result[self::VALUE];
            }
        }

        return $result;
    }

    /**
     * Returns whether an array held by a property can be modified through a reference from outside the class.
     */
    private static function isReferenceable(object $object, string $name): bool
    {
        if (!property_exists($object, $name)) {
            return true;
        }

        $r = new \ReflectionProperty($object, $name);

        if ($r->hasHooks()) {
            return $r->getHook(\PropertyHookType::Get)?->returnsReference() ?? false;
        }

        return !$r->isReadOnly() && !$r->isPrivateSet() && !$r->isProtectedSet();
    }

    /**
     * Reads the value of a property from an object.
     *
     * @return ($valueOnly is true ? mixed : array)
     *
     * @throws NoSuchPropertyException If $ignoreInvalidProperty is false and the property does not exist or is not public
     */
    private function readProperty(mixed $object, string $property, bool $ignoreInvalidProperty = false, bool $isNullSafe = false, bool $byRef = false, bool $valueOnly = false): mixed
    {
        if (!\is_object($object)) {
            throw new NoSuchPropertyException(\sprintf('Cannot read property "%s" from an array. Maybe you intended to write the property path as "[%1$s]" instead.', $property));
        }

        $result = self::RESULT_PROTO;
        $value = null;
        $class = $object::class;
        $access = $this->readPropertyCache[$class][$property] ?? $this->getReadInfo($class, $property);

        if (null !== $access) {
            $name = $access->getName();
            $type = $access->getType();

            try {
                if (PropertyReadInfo::TYPE_METHOD === $type) {
                    try {
                        $value = $object->$name();
                    } catch (\TypeError $e) {
                        [$trace] = $e->getTrace();

                        // handle uninitialized properties in PHP >= 7
                        if (__FILE__ === ($trace['file'] ?? null)
                            && $name === $trace['function']
                            && $object instanceof $trace['class']
                            && preg_match('/Return value (?:of .*::\w+\(\) )?must be of (?:the )?type (\w+), null returned$/', $e->getMessage(), $matches)
                        ) {
                            throw new UninitializedPropertyException(\sprintf('The method "%s::%s()" returned "null", but expected type "%3$s". Did you forget to initialize a property or to make the return type nullable using "?%3$s"?', get_debug_type($object), $name, $matches[1]), 0, $e);
                        }

                        throw $e;
                    }
                } elseif (PropertyReadInfo::TYPE_PROPERTY === $type) {
                    if ($access->isStatic() && !$this->hasMagicGet($object) && !self::hasArrayAsProps($object) || PropertyReadInfo::VISIBILITY_PUBLIC !== $access->getVisibility()) {
                        if (!$isNullSafe && !$ignoreInvalidProperty) {
                            throw new NoSuchPropertyException(\sprintf($access->isStatic() ? 'The property "%s" in class "%s" is static.' : 'The property "%s" in class "%s" is not publicly readable.', $name, get_debug_type($object)));
                        }

                        return $valueOnly ? null : $result;
                    }

                    // get_mangled_object_vars() copies every property of the object, and it only
                    // tells an initialized null apart from an unset property for untyped public
                    // properties: reading an uninitialized typed property throws below anyway
                    if (!isset($object->$name)
                        && (self::$untypedPropertiesCache[$class][$name] ??= self::isUntypedPublicProperty($class, $name))
                        && !\array_key_exists($name, get_mangled_object_vars($object))) {
                        try {
                            $r = new \ReflectionProperty($class, $name);

                            if ($r->isPublic() && !$r->isStatic() && !$r->hasType() && !$r->isVirtual()) {
                                throw new UninitializedPropertyException(\sprintf('The property "%s::$%s" is not initialized.', $class, $name));
                            }
                        } catch (\ReflectionException $e) {
                            if (!$ignoreInvalidProperty) {
                                throw new NoSuchPropertyException(\sprintf('Can\'t get a way to read the property "%s" in class "%s".', $property, $class));
                            }
                        }
                    }

                    $value = $object->$name;

                    if ($byRef && $access->canBeReference() && (\is_object($result[self::VALUE]) || self::isReferenceable($object, $name))) {
                        $result[self::REF] = &$object->$name;
                    }
                }
            } catch (\Error $e) {
                // handle uninitialized properties in PHP >= 7.4
                if (preg_match('/^Typed property ([\w\\\\@]+)(?:\0.*)?::\$(\w+) must not be accessed before initialization$/s', $e->getMessage(), $matches) || preg_match('/^Cannot access uninitialized non-nullable property ([\w\\\\@]+)(?:\0.*)?::\$(\w+) by reference$/s', $e->getMessage(), $matches)) {
                    $r = new \ReflectionProperty(str_contains($matches[1], '@anonymous') ? $class : $matches[1], $matches[2]);
                    $type = ($type = $r->getType()) instanceof \ReflectionNamedType ? $type->getName() : (string) $type;

                    throw new UninitializedPropertyException(\sprintf('The property "%s::$%s" is not readable because it is typed "%s". You should initialize it or declare a default value instead.', $matches[1], $r->getName(), $type), 0, $e);
                }

                if (__FILE__ === $e->getFile() && ($r = new \ReflectionClass($class))->hasProperty($name) && ($r = $r->getProperty($name))->isVirtual() && !$r->hasHook(\PropertyHookType::Get)) {
                    if (!$isNullSafe && !$ignoreInvalidProperty) {
                        throw new NoSuchPropertyException(\sprintf('The property "%s" in class "%s" is not publicly readable.', $name, get_debug_type($object)), 0, $e);
                    }

                    return $valueOnly ? null : $result;
                }

                throw $e;
            }
        } elseif (property_exists($object, $property) && \array_key_exists($property, (array) $object)) {
            $value = $object->$property;
            if ($byRef) {
                $result[self::REF] = &$object->$property;
            }
        } elseif ($isNullSafe) {
            $value = null;
        } elseif (!$ignoreInvalidProperty) {
            throw new NoSuchPropertyException(\sprintf('Can\'t get a way to read the property "%s" in class "%s".', $property, $class));
        }

        if ($valueOnly) {
            return $value;
        }

        $result[self::VALUE] = $value;

        // Objects are always passed around by reference
        if ($byRef && \is_object($result[self::VALUE])) {
            $result[self::REF] = $result[self::VALUE];
        }

        return $result;
    }

    /**
     * Guesses how to read the property value.
     */
    private function getReadInfo(string $class, string $property): ?PropertyReadInfo
    {
        // don't use isset() here, the cached value can be null
        if (\array_key_exists($property, $this->readPropertyCache[$class] ?? [])) {
            return $this->readPropertyCache[$class][$property];
        }

        if (1000 < \count($this->readPropertyCache[$class] ?? [])) {
            // stop memory leak if there are many keys
            $this->readPropertyCache[$class] = \array_slice($this->readPropertyCache[$class], 500, null, true);
        }

        if ($this->cacheItemPool) {
            $item = $this->cacheItemPool->getItem(self::CACHE_PREFIX_READ.rawurlencode(str_replace('\\', '.', $class).'..'.$property));
            if ($item->isHit()) {
                return $this->readPropertyCache[$class][$property] = $item->get();
            }
        }

        $accessor = $this->readInfoExtractor->getReadInfo($class, $property, [
            'enable_getter_setter_extraction' => true,
            'enable_magic_methods_extraction' => $this->magicMethodsFlags,
            'enable_constructor_extraction' => false,
        ]);

        if (isset($item) && self::isPersistable($class, $property, $accessor)) {
            $this->cacheItemPool->save($item->set($accessor));
        }

        return $this->readPropertyCache[$class][$property] = $accessor;
    }

    /**
     * Sets the value of an index in a given array-accessible value.
     *
     * @throws NoSuchIndexException If the array does not implement \ArrayAccess or it is not an array
     */
    private function writeIndex(array $zval, string|int $index, mixed $value): void
    {
        if (!$zval[self::VALUE] instanceof \ArrayAccess && !\is_array($zval[self::VALUE])) {
            throw new NoSuchIndexException(\sprintf('Cannot modify index "%s" in object of type "%s" because it doesn\'t implement \ArrayAccess.', $index, get_debug_type($zval[self::VALUE])));
        }

        $zval[self::REF][$index] = $value;
    }

    /**
     * Sets the value of a property in the given object.
     *
     * @throws NoSuchPropertyException if the property does not exist or is not public
     */
    private function writeProperty(array $zval, string $property, mixed $value, bool $recursive = false): void
    {
        if (!\is_object($zval[self::VALUE])) {
            throw new NoSuchPropertyException(\sprintf('Cannot write property "%s" to an array. Maybe you should write the property path as "[%1$s]" instead?', $property));
        }

        $object = $zval[self::VALUE];
        $class = $object::class;
        $mutator = $this->getWriteInfo($class, $property, $value);

        try {
            if (PropertyWriteInfo::TYPE_NONE !== $mutator->getType()) {
                $type = $mutator->getType();

                if (PropertyWriteInfo::TYPE_METHOD === $type) {
                    $object->{$mutator->getName()}($value);
                } elseif (PropertyWriteInfo::TYPE_PROPERTY === $type) {
                    if ($mutator->isStatic() && !$this->hasMagicSet($object) && !self::hasArrayAsProps($object)) {
                        if (!$this->ignoreInvalidProperty) {
                            throw new NoSuchPropertyException(\sprintf('The property "%s" in class "%s" is static.', $mutator->getName(), get_debug_type($object)));
                        }
                    } elseif (PropertyWriteInfo::VISIBILITY_PUBLIC === $mutator->getVisibility() && !self::isInitializedReadonlyProperty($object, $mutator->getName())) {
                        $object->{$mutator->getName()} = $value;
                    } elseif (!$this->ignoreInvalidProperty) {
                        throw new NoSuchPropertyException(\sprintf(PropertyWriteInfo::VISIBILITY_PUBLIC === $mutator->getVisibility() ? 'The property "%s" in class "%s" is readonly and already initialized.' : 'The property "%s" in class "%s" is not publicly writable.', $mutator->getName(), get_debug_type($object)));
                    }
                } elseif (PropertyWriteInfo::TYPE_ADDER_AND_REMOVER === $type) {
                    $this->writeCollection($zval, $property, $value, $mutator->getAdderInfo(), $mutator->getRemoverInfo());
                }
            } elseif ($object instanceof \stdClass ? property_exists($object, $property) : $this->isDynamicPropertyWritable($object, $class, $property)) {
                $object->$property = $value;
            } elseif (!$this->ignoreInvalidProperty) {
                if ($mutator->hasErrors()) {
                    throw new NoSuchPropertyException(implode('. ', \array_map(static fn (string $error): string => rtrim($error, '.'), $mutator->getErrors())).'.');
                }

                throw new NoSuchPropertyException(\sprintf('Could not determine access type for property "%s" in class "%s".', $property, get_debug_type($object)));
            }
        } catch (\TypeError $e) {
            if ($recursive || !$value instanceof \DateTimeInterface || !\in_array($value::class, ['DateTime', 'DateTimeImmutable'], true) || __FILE__ !== ($e->getTrace()[0]['file'] ?? null)) {
                throw $e;
            }

            $value = $value instanceof \DateTimeImmutable ? \DateTime::createFromImmutable($value) : \DateTimeImmutable::createFromMutable($value);
            try {
                $this->writeProperty($zval, $property, $value, true);
            } catch (\TypeError) {
                throw $e; // throw the previous error
            }
        }
    }

    /**
     * Adjusts a collection-valued property by calling add*() and remove*() methods.
     */
    private function writeCollection(array $zval, string $property, iterable $collection, PropertyWriteInfo $addMethod, PropertyWriteInfo $removeMethod): void
    {
        // At this point the add and remove methods have been found
        $previousValue = $this->readProperty($zval[self::VALUE], $property, false, false, isset($zval[self::REF]));
        $previousValue = $previousValue[self::VALUE];

        $removeMethodName = $removeMethod->getName();
        $addMethodName = $addMethod->getName();

        if ($previousValue instanceof \Traversable) {
            $previousValue = iterator_to_array($previousValue);
        }
        if ($previousValue && \is_array($previousValue)) {
            if (\is_object($collection)) {
                $collection = iterator_to_array($collection);
            }
            if ($previousValue === $collection && array_all($collection, static fn (mixed $item): bool => \is_object($item))) {
                return;
            }
            // diffing by object identity keeps large object collections linear instead of quadratic;
            // duplicates and non-objects keep the in_array() path below, which calls the adder/remover once per occurrence
            if (16 <= \count($previousValue) && 16 <= \count($collection)
                && \is_object($previousValue[array_key_first($previousValue)])
                && \is_object($collection[array_key_first($collection)])
            ) {
                try {
                    $previousById = array_combine(\array_map('spl_object_id', $previousValue), $previousValue);
                    $collectionById = array_combine(\array_map('spl_object_id', $collection), $collection);
                } catch (\TypeError) {
                    $previousById = null;
                }
                if (null !== $previousById && \count($previousById) === \count($previousValue) && \count($collectionById) === \count($collection)) {
                    foreach (array_diff_key($previousById, $collectionById) as $item) {
                        $zval[self::VALUE]->$removeMethodName($item);
                    }
                    foreach (array_diff_key($collectionById, $previousById) as $item) {
                        $zval[self::VALUE]->$addMethodName($item);
                    }

                    return;
                }
            }
            foreach ($previousValue as $key => $item) {
                if (!\in_array($item, $collection, true)) {
                    unset($previousValue[$key]);
                    $zval[self::VALUE]->$removeMethodName($item);
                }
            }
        } else {
            $previousValue = false;
        }

        foreach ($collection as $item) {
            if (!$previousValue || !\in_array($item, $previousValue, true)) {
                $zval[self::VALUE]->$addMethodName($item);
            }
        }
    }

    private function getWriteInfo(string $class, string $property, mixed $value): PropertyWriteInfo
    {
        $useAdderAndRemover = is_iterable($value);
        $key = str_replace('\\', '.', $class).'..'.$property.'..'.(int) $useAdderAndRemover;

        if (isset($this->writePropertyCache[$key])) {
            return $this->writePropertyCache[$key];
        }

        if (1000 < \count($this->writePropertyCache)) {
            // stop memory leak if there are many keys
            $this->writePropertyCache = \array_slice($this->writePropertyCache, 500, null, true);
        }

        if ($this->cacheItemPool) {
            $item = $this->cacheItemPool->getItem(self::CACHE_PREFIX_WRITE.rawurlencode($key));
            if ($item->isHit()) {
                return $this->writePropertyCache[$key] = $item->get();
            }
        }

        $mutator = $this->writeInfoExtractor->getWriteInfo($class, $property, [
            'enable_getter_setter_extraction' => true,
            'enable_magic_methods_extraction' => $this->magicMethodsFlags,
            'enable_constructor_extraction' => false,
            'enable_adder_remover_extraction' => $useAdderAndRemover,
        ]);

        if (isset($item) && self::isPersistable($class, $property, $mutator)) {
            $this->cacheItemPool->save($item->set($mutator));
        }

        return $this->writePropertyCache[$key] = $mutator;
    }

    /**
     * Returns whether a property is writable in the given object.
     */
    private function isPropertyWritable(object $object, string $property): bool
    {
        if ($object instanceof \stdClass && property_exists($object, $property)) {
            return true;
        }

        $class = $object::class;
        $mutatorForArray = $this->getWriteInfo($class, $property, []);
        if (PropertyWriteInfo::TYPE_PROPERTY === $mutatorForArray->getType()) {
            return 'public' === $mutatorForArray->getVisibility() && !self::isInitializedReadonlyProperty($object, $mutatorForArray->getName()) && (!$mutatorForArray->isStatic() || $this->hasMagicSet($object) || self::hasArrayAsProps($object));
        }

        if (PropertyWriteInfo::TYPE_NONE !== $mutatorForArray->getType()) {
            return true;
        }

        $mutator = $this->getWriteInfo($class, $property, '');

        return PropertyWriteInfo::TYPE_NONE !== $mutator->getType() || $this->isDynamicPropertyWritable($object, $class, $property);
    }

    /**
     * Gets a PropertyPath instance and caches it.
     */
    private function getPropertyPath(string|PropertyPathInterface $propertyPath): PropertyPathInterface
    {
        if ($propertyPath instanceof PropertyPathInterface) {
            // Don't call the copy constructor has it is not needed here
            return $propertyPath;
        }

        if (isset($this->propertyPathCache[$propertyPath])) {
            return $this->propertyPathCache[$propertyPath];
        }

        if (1000 < \count($this->propertyPathCache)) {
            // stop memory leak if there are many keys
            $this->propertyPathCache = \array_slice($this->propertyPathCache, 500, null, true);
        }

        // property paths are not persisted in the cache pool: they can come from the input and parsing them is as fast as fetching them
        return $this->propertyPathCache[$propertyPath] = new PropertyPath($propertyPath);
    }

    /**
     * Creates the APCu adapter if applicable.
     *
     * @throws \LogicException When the Cache Component isn't available
     */
    public static function createCache(string $namespace, int $defaultLifetime, string $version, ?LoggerInterface $logger = null): AdapterInterface
    {
        if (!class_exists(ApcuAdapter::class)) {
            throw new \LogicException(\sprintf('The Symfony Cache component must be installed to use "%s()".', __METHOD__));
        }

        if (!ApcuAdapter::isSupported()) {
            return new NullAdapter();
        }

        $apcu = new ApcuAdapter($namespace, $defaultLifetime / 5, $version);
        if ('cli' === \PHP_SAPI && !filter_var(\ini_get('apc.enable_cli'), \FILTER_VALIDATE_BOOL)) {
            $apcu->setLogger(new NullLogger());
        } elseif (null !== $logger) {
            $apcu->setLogger($logger);
        }

        return $apcu;
    }

    /**
     * Returns whether a property that the class doesn't declare can be written like a public one.
     */
    private function isDynamicPropertyWritable(object $object, string $class, string $property): bool
    {
        if ($object instanceof \SimpleXMLElement) {
            // Several children that have the same name can't be written at once, and count() returns 0 for an attribute
            return !property_exists($class, $property) && property_exists($object, $property) && 2 > \count($object->$property);
        }

        return (self::$dynamicPropertiesCache[$class] ??= self::allowsDynamicProperties($class)) && !property_exists($class, $property) && property_exists($object, $property);
    }

    /**
     * Returns whether reading a property calls __get(), as PHP does for a static property read from an instance.
     */
    private function hasMagicGet(object $object): bool
    {
        return (bool) ($this->magicMethodsFlags & self::MAGIC_GET) && method_exists($object, '__get');
    }

    /**
     * Returns whether writing a property calls __set(), as PHP does for a static property written from an instance.
     */
    private function hasMagicSet(object $object): bool
    {
        return (bool) ($this->magicMethodsFlags & self::MAGIC_SET) && method_exists($object, '__set');
    }

    /**
     * Returns whether properties are read and written as array keys, so a static property doesn't get in the way.
     */
    private static function hasArrayAsProps(object $object): bool
    {
        return ($object instanceof \ArrayObject || $object instanceof \ArrayIterator) && $object->getFlags() & \ArrayObject::ARRAY_AS_PROPS;
    }

    /**
     * Returns whether the property is readonly and already initialized, so that it cannot be written anymore.
     */
    private static function isInitializedReadonlyProperty(object $object, string $property): bool
    {
        $class = $object::class;

        if (!property_exists($class, $property) || !(self::$readonlyPropertiesCache[$class][$property] ??= (new \ReflectionProperty($class, $property))->isReadOnly())) {
            return false;
        }

        return (new \ReflectionProperty($class, $property))->isInitialized($object);
    }

    /**
     * Returns whether the class or one of its parents has the #[AllowDynamicProperties] attribute.
     *
     * Internal classes are ignored: stdClass is handled separately, and the properties of __PHP_Incomplete_Class can't be accessed.
     */
    private static function allowsDynamicProperties(string $class): bool
    {
        $r = new \ReflectionClass($class);

        do {
            if (!$r->isInternal() && $r->getAttributes(\AllowDynamicProperties::class)) {
                return true;
            }
        } while ($r = $r->getParentClass());

        return false;
    }

    /**
     * Tells whether the info found for a property can be persisted in the cache pool.
     *
     * Magic methods accept any name, and a method can be found through many spellings of its name. Persisting all of them would let the pool grow with the input.
     *
     * @param PropertyReadInfo|PropertyWriteInfo|null $info
     */
    private static function isPersistable(string $class, string $property, $info): bool
    {
        if (property_exists($class, $property)) {
            return true;
        }

        if ($info instanceof PropertyReadInfo && PropertyReadInfo::TYPE_METHOD === $info->getType()) {
            $methods = [$info->getName()];
        } elseif ($info instanceof PropertyWriteInfo && PropertyWriteInfo::TYPE_METHOD === $info->getType()) {
            $methods = [$info->getName()];
        } elseif ($info instanceof PropertyWriteInfo && PropertyWriteInfo::TYPE_ADDER_AND_REMOVER === $info->getType()) {
            $methods = [$info->getAdderInfo()->getName(), $info->getRemoverInfo()->getName()];
        } else {
            return false;
        }

        // camelCase or snake_case only, since extractors also accept extra underscores and spaces
        if (!preg_match('/^(?:[a-zA-Z0-9\x80-\xff]++|[a-z0-9\x80-\xff]++(?:_[a-z0-9\x80-\xff]++)++)$/D', $property)) {
            return false;
        }

        foreach ($methods as $method) {
            if (!method_exists($class, $method) || $method !== (new \ReflectionMethod($class, $method))->name) {
                return false;
            }
        }

        return true;
    }

    private static function isUntypedPublicProperty(string $class, string $name): bool
    {
        try {
            $r = new \ReflectionProperty($class, $name);
        } catch (\ReflectionException) {
            // keep the current behavior for properties reflection cannot describe
            return true;
        }

        return $r->isPublic() && !$r->isStatic() && !$r->hasType() && !$r->isVirtual();
    }
}
