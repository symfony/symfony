<?php

/*
 * This file is part of the Symfony package.
 *
 * (c) Fabien Potencier <fabien@symfony.com>
 *
 * For the full copyright and license information, please view the LICENSE
 * file that was distributed with this source code.
 */

namespace Symfony\Component\PropertyInfo\Extractor;

use phpDocumentor\Reflection\Types\ContextFactory;
use PHPStan\PhpDocParser\Ast\PhpDoc\ParamTagValueNode;
use PHPStan\PhpDocParser\Ast\PhpDoc\PhpDocChildNode;
use PHPStan\PhpDocParser\Ast\PhpDoc\PhpDocNode;
use PHPStan\PhpDocParser\Ast\PhpDoc\PhpDocTagNode;
use PHPStan\PhpDocParser\Ast\PhpDoc\PhpDocTextNode;
use PHPStan\PhpDocParser\Ast\PhpDoc\ReturnTagValueNode;
use PHPStan\PhpDocParser\Ast\PhpDoc\VarTagValueNode;
use PHPStan\PhpDocParser\Lexer\Lexer;
use PHPStan\PhpDocParser\Parser\ConstExprParser;
use PHPStan\PhpDocParser\Parser\PhpDocParser;
use PHPStan\PhpDocParser\Parser\TokenIterator;
use PHPStan\PhpDocParser\Parser\TypeParser;
use PHPStan\PhpDocParser\ParserConfig;
use Symfony\Component\PropertyInfo\PropertyDescriptionExtractorInterface;
use Symfony\Component\PropertyInfo\PropertyTypeExtractorInterface;
use Symfony\Component\PropertyInfo\Util\PhpDocInheritance;
use Symfony\Component\TypeInfo\Exception\InvalidArgumentException;
use Symfony\Component\TypeInfo\Exception\UnsupportedException;
use Symfony\Component\TypeInfo\Type;
use Symfony\Component\TypeInfo\TypeContext\TypeContext;
use Symfony\Component\TypeInfo\TypeContext\TypeContextFactory;
use Symfony\Component\TypeInfo\TypeResolver\StringTypeResolver;

/**
 * Extracts data using PHPStan parser.
 *
 * @author Baptiste Leduc <baptiste.leduc@gmail.com>
 */
final class PhpStanExtractor implements PropertyDescriptionExtractorInterface, PropertyTypeExtractorInterface, ConstructorArgumentTypeExtractorInterface
{
    private const PROPERTY = 0;
    private const ACCESSOR = 1;
    private const MUTATOR = 2;

    private PhpDocParser $phpDocParser;
    private Lexer $lexer;

    private StringTypeResolver $stringTypeResolver;
    private TypeContextFactory $typeContextFactory;

    /** @var array<string, array{PhpDocNode|null, int|null, string|null, string|null, string|null}> */
    private array $docBlocks = [];
    /** @var array<string, array{PhpDocNode, string, string|null}|false> */
    private array $constructorDocBlocks = [];
    private array $mutatorPrefixes;
    private array $accessorPrefixes;
    private array $arrayMutatorPrefixes;

    /** @var array<string, TypeContext> */
    private array $contexts = [];

    /**
     * @param list<string>|null $mutatorPrefixes
     * @param list<string>|null $accessorPrefixes
     * @param list<string>|null $arrayMutatorPrefixes
     */
    public function __construct(?array $mutatorPrefixes = null, ?array $accessorPrefixes = null, ?array $arrayMutatorPrefixes = null, private bool $allowPrivateAccess = true, ?StringTypeResolver $stringTypeResolver = null, ?TypeContextFactory $typeContextFactory = null)
    {
        if (!class_exists(ContextFactory::class)) {
            throw new \LogicException(\sprintf('Unable to use the "%s" class as the "phpdocumentor/type-resolver" package is not installed. Try running composer require "phpdocumentor/type-resolver".', __CLASS__));
        }

        if (!class_exists(PhpDocParser::class)) {
            throw new \LogicException(\sprintf('Unable to use the "%s" class as the "phpstan/phpdoc-parser" package is not installed. Try running composer require "phpstan/phpdoc-parser".', __CLASS__));
        }

        $this->mutatorPrefixes = $mutatorPrefixes ?? ReflectionExtractor::$defaultMutatorPrefixes;
        $this->accessorPrefixes = $accessorPrefixes ?? ReflectionExtractor::$defaultAccessorPrefixes;
        $this->arrayMutatorPrefixes = $arrayMutatorPrefixes ?? ReflectionExtractor::$defaultArrayMutatorPrefixes;

        if (class_exists(ParserConfig::class)) {
            $parserConfig = new ParserConfig([]);
            $this->phpDocParser = new PhpDocParser($parserConfig, new TypeParser($parserConfig, new ConstExprParser($parserConfig)), new ConstExprParser($parserConfig));
            $this->lexer = new Lexer($parserConfig);
        } else {
            $this->phpDocParser = new PhpDocParser(new TypeParser($constExprParser = new ConstExprParser(true, true), true), $constExprParser);
            $this->lexer = new Lexer();
        }
        $this->stringTypeResolver = $stringTypeResolver ?? new StringTypeResolver();
        $this->typeContextFactory = $typeContextFactory ?? new TypeContextFactory($this->stringTypeResolver);
    }

    public function getType(string $class, string $property, array $context = []): ?Type
    {
        /** @var PhpDocNode|null $docNode */
        [$docNode, $source, $prefix, $declaringClass, $selfClass] = $this->getDocBlock($class, $property);

        if (null === $docNode) {
            return null;
        }

        $typeContext = $this->contexts[$class.'/'.$declaringClass.'/'.$selfClass] ??= $this->createTypeContext($class, $declaringClass, $selfClass);

        $tag = match ($source) {
            self::PROPERTY => '@var',
            self::ACCESSOR => '@return',
            self::MUTATOR => '@param',
            default => 'invalid',
        };

        $types = [];

        foreach ($docNode->getTagsByName($tag) as $tagDocNode) {
            if (!$tagDocNode->value instanceof ParamTagValueNode && !$tagDocNode->value instanceof ReturnTagValueNode && !$tagDocNode->value instanceof VarTagValueNode) {
                continue;
            }

            if ($tagDocNode->value instanceof ParamTagValueNode && null === $prefix && $tagDocNode->value->parameterName !== '$'.$property) {
                continue;
            }

            try {
                $types[] = $this->stringTypeResolver->resolve((string) $tagDocNode->value->type, $typeContext);
            } catch (UnsupportedException|InvalidArgumentException) {
            }
        }

        if (!$type = $types[0] ?? null) {
            return null;
        }

        if (!\in_array($prefix, $this->arrayMutatorPrefixes, true)) {
            return $type;
        }

        return Type::list($type);
    }

    public function getTypeFromConstructor(string $class, string $property): ?Type
    {
        $declaringClass = $class;
        if (!$tagDocNode = $this->getDocBlockFromConstructor($declaringClass, $property, $declaringTrait)) {
            // the doc block of a promoted property describes the constructor argument, the one of a plain property does not
            return $this->isPromotedProperty($class, $property) ? $this->getType($class, $property) : null;
        }

        $typeContext = $this->createTypeContext($class, $declaringTrait ?? $declaringClass, $declaringClass);

        try {
            return $this->stringTypeResolver->resolve((string) $tagDocNode->type, $typeContext);
        } catch (UnsupportedException|InvalidArgumentException) {
            return null;
        }
    }

    public function getShortDescription(string $class, string $property, array $context = []): ?string
    {
        /** @var PhpDocNode|null $docNode */
        [$docNode, $constructorDocNode] = $this->getDocBlockFromProperty($class, $property);
        if (null === $docNode && null === $constructorDocNode) {
            return null;
        }

        if ($docNode && $shortDescription = $this->getShortDescriptionFromDocNode($docNode, $property)) {
            return $shortDescription;
        }

        if ($constructorDocNode) {
            return $this->getShortDescriptionFromDocNode($constructorDocNode, $property);
        }

        return null;
    }

    public function getLongDescription(string $class, string $property, array $context = []): ?string
    {
        /** @var PhpDocNode|null $docNode */
        [$docNode, $constructorDocNode] = $this->getDocBlockFromProperty($class, $property);
        if (null === $docNode && null === $constructorDocNode) {
            return null;
        }

        if ($docNode && $longDescription = $this->getDescriptionsFromDocNode($docNode)[1]) {
            return $longDescription;
        }

        return $constructorDocNode ? $this->getDescriptionsFromDocNode($constructorDocNode)[1] : null;
    }

    /**
     * A docblock is split into a template marker, a short description, an optional long description and a tags section.
     *
     * - The template marker is either empty, #@+ or #@-.
     * - The short description is started from a non-tag character, and until one or multiple newlines.
     * - The long description (optional) is started from a non-tag character, and until a new line is encountered followed by a tag.
     * - Tags, and the remaining characters
     *
     * This method returns the short and the long descriptions.
     *
     * @return array{0: ?string, 1: ?string}
     */
    private function getDescriptionsFromDocNode(PhpDocNode $docNode): array
    {
        $isTemplateMarker = static fn (PhpDocChildNode $node): bool => $node instanceof PhpDocTextNode && ('#@+' === $node->text || '#@-' === $node->text);

        $shortDescription = '';
        $longDescription = '';
        $shortDescriptionCompleted = false;

        // BC layer for phpstan/phpdoc-parser < 2.0
        if (!class_exists(ParserConfig::class)) {
            $isNewLine = static fn (PhpDocChildNode $node): bool => $node instanceof PhpDocTextNode && '' === $node->text;

            foreach ($docNode->children as $child) {
                if (!$child instanceof PhpDocTextNode) {
                    break;
                }

                if ($isTemplateMarker($child)) {
                    continue;
                }

                if ($isNewLine($child) && !$shortDescriptionCompleted) {
                    if ($shortDescription) {
                        $shortDescriptionCompleted = true;
                    }

                    continue;
                }

                if (!$shortDescriptionCompleted) {
                    $shortDescription = \sprintf("%s\n%s", $shortDescription, $child->text);

                    continue;
                }

                $longDescription = \sprintf("%s\n%s", $longDescription, $child->text);
            }
        } else {
            foreach ($docNode->children as $child) {
                if (!$child instanceof PhpDocTextNode) {
                    break;
                }

                if ($isTemplateMarker($child)) {
                    continue;
                }

                foreach (explode("\n", $child->text) as $line) {
                    if ('' === $line && !$shortDescriptionCompleted) {
                        if ($shortDescription) {
                            $shortDescriptionCompleted = true;
                        }

                        continue;
                    }

                    if (!$shortDescriptionCompleted) {
                        $shortDescription = \sprintf("%s\n%s", $shortDescription, $line);

                        continue;
                    }

                    $longDescription = \sprintf("%s\n%s", $longDescription, $line);
                }
            }
        }

        $shortDescription = trim(preg_replace('/^#@[+-]{1}/m', '', $shortDescription), "\n");
        $longDescription = trim($longDescription, "\n");

        return [
            $shortDescription ?: null,
            $longDescription ?: null,
        ];
    }

    private function getShortDescriptionFromDocNode(PhpDocNode $docNode, string $property): ?string
    {
        if ($shortDescription = $this->getDescriptionsFromDocNode($docNode)[0]) {
            return $shortDescription;
        }

        foreach ($docNode->getVarTagValues() as $var) {
            if (!$var->description) {
                continue;
            }

            if (null !== $var->variableName && '' !== $var->variableName && '$'.$property !== $var->variableName) {
                continue;
            }

            return $var->description;
        }

        foreach ($docNode->getTagsByName('@param') as $tagNode) {
            if (!$tagNode instanceof PhpDocTagNode || !$tagNode->value instanceof ParamTagValueNode) {
                continue;
            }

            if ('$'.$property !== $tagNode->value->parameterName) {
                continue;
            }

            if ($tagNode->value->description) {
                return $tagNode->value->description;
            }
        }

        return null;
    }

    private function getDocBlockFromConstructor(string &$class, string $property, ?string &$declaringTrait = null): ?ParamTagValueNode
    {
        if ($constructorDocBlock = $this->getConstructorDocBlock($class)) {
            [$phpDocNode, $constructorClass, $constructorTrait] = $constructorDocBlock;

            if ($tagDocNode = $this->filterDocBlockParams($phpDocNode, $property)) {
                [$class, $declaringTrait] = [$constructorClass, $constructorTrait];

                return $tagDocNode;
            }
        }

        try {
            $parameter = PhpDocInheritance::getConstructorParameter((new \ReflectionClass($class))->getConstructor(), $property);
        } catch (\ReflectionException) {
            return null;
        }

        if (!$parameter || !$inheritedDocBlock = $this->getInheritedDocBlock($parameter)) {
            return null;
        }
        [$phpDocNode, , , $declaringTrait, $class] = $inheritedDocBlock;

        return $this->filterDocBlockParams($phpDocNode, $property);
    }

    /**
     * @return array{PhpDocNode, string, string|null}|null
     */
    private function getConstructorDocBlock(string $class): ?array
    {
        if (isset($this->constructorDocBlocks[$class])) {
            return $this->constructorDocBlocks[$class] ?: null;
        }

        try {
            $reflectionConstructor = (new \ReflectionClass($class))->getConstructor();
        } catch (\ReflectionException) {
            return null;
        }

        if (!$rawDocNode = $reflectionConstructor?->getDocComment()) {
            $this->constructorDocBlocks[$class] = false;

            return null;
        }

        return $this->constructorDocBlocks[$class] = [$this->getPhpDocNode($rawDocNode), $reflectionConstructor->class, PhpDocInheritance::getDeclaringTrait($reflectionConstructor)?->name];
    }

    private function filterDocBlockParams(PhpDocNode $docNode, string $allowedParam): ?ParamTagValueNode
    {
        $tags = array_values(array_filter($docNode->getTagsByName('@param'), static fn ($tagNode) => $tagNode instanceof PhpDocTagNode && ('$'.$allowedParam) === $tagNode->value->parameterName));

        if (!$tags) {
            return null;
        }

        return $tags[0]->value;
    }

    /**
     * @return array{PhpDocNode|null, int|null, string|null, string|null, string|null}
     */
    private function getDocBlock(string $class, string $property): array
    {
        $propertyHash = $class.'::'.$property;

        if (isset($this->docBlocks[$propertyHash])) {
            return $this->docBlocks[$propertyHash];
        }

        if (1000 < \count($this->docBlocks)) {
            // stop memory leak if there are many keys
            $this->docBlocks = \array_slice($this->docBlocks, 500, null, true);
        }

        $ucFirstProperty = ucfirst($property);
        $inherit = true;

        if ([$docBlock, $constructorDocBlock, $source, $declaringClass, $selfClass] = $this->getDocBlockFromProperty($class, $property)) {
            if (!$docBlock?->getTagsByName('@var') && $constructorDocBlock) {
                $docBlock = $constructorDocBlock;
            }

            $data = [$docBlock, $source, null, $declaringClass, $selfClass];

            if (!(self::PROPERTY === $source ? $docBlock->getVarTagValues() : $this->filterDocBlockParams($docBlock, $property))) {
                $data = $this->getInheritedDocBlockFromProperty($class, $property) ?? $data;
            }
        } elseif ($inheritedData = $this->getInheritedDocBlockFromProperty($class, $property)) {
            $data = $inheritedData;
        } elseif ([$docBlock, $_, $declaringClass, $selfClass] = $this->getDocBlockFromMethod($class, $ucFirstProperty, self::ACCESSOR, $inherit)) {
            $data = [$docBlock, self::ACCESSOR, null, $declaringClass, $selfClass];
        } elseif ([$docBlock, $prefix, $declaringClass, $selfClass] = $this->getDocBlockFromMethod($class, $ucFirstProperty, self::MUTATOR, $inherit)) {
            $data = [$docBlock, self::MUTATOR, $prefix, $declaringClass, $selfClass];
        } else {
            $data = [null, null, null, null, null];
        }

        return $this->docBlocks[$propertyHash] = $data;
    }

    /**
     * @return array{?PhpDocNode, ?PhpDocNode, int, string, string}|null
     */
    private function getDocBlockFromProperty(string $class, string $property, ?string $selfClass = null): ?array
    {
        // Use a ReflectionProperty instead of $class to get the parent class if applicable
        try {
            $reflectionProperty = new \ReflectionProperty($class, $property);
        } catch (\ReflectionException) {
            return null;
        }

        if (!$this->canAccessMemberBasedOnItsVisibility($reflectionProperty)) {
            return null;
        }

        $reflector = $reflectionProperty->getDeclaringClass();

        foreach ($reflector->getTraits() as $trait) {
            // a class can declare a property of its traits again, with another doc comment
            if ($trait->hasProperty($property) && $trait->getProperty($property)->getDocComment() === $reflectionProperty->getDocComment()) {
                return $this->getDocBlockFromProperty($trait->getName(), $property, $reflector->isTrait() ? $selfClass : $reflector->getName());
            }
        }

        $rawDocNode = $reflectionProperty->getDocComment();
        $phpDocNode = $rawDocNode ? $this->getPhpDocNode($rawDocNode) : null;

        $constructorPhpDocNode = null;
        if ($reflectionProperty->isPromoted()) {
            $constructorPhpDocNode = $this->getConstructorDocBlock($reflectionProperty->class)[0] ?? null;
        }

        $source = self::PROPERTY;
        if (!$phpDocNode?->getTagsByName('@var') && $constructorPhpDocNode) {
            $source = self::MUTATOR;
        }

        if (!$phpDocNode && !$constructorPhpDocNode) {
            return null;
        }

        return [$phpDocNode, $constructorPhpDocNode, $source, $reflectionProperty->class, $reflector->isTrait() ? $selfClass ?? $class : $reflectionProperty->class];
    }

    /**
     * @param bool $inherit Whether a method without a type tag of its own inherits the docblock of the method that it overrides; set to false when the native type of the accessor is more precise than the type that it inherits
     *
     * @return array{PhpDocNode, string, string, string}|null
     */
    private function getDocBlockFromMethod(string $class, string $ucFirstProperty, int $type, bool &$inherit): ?array
    {
        $prefixes = self::ACCESSOR === $type ? $this->accessorPrefixes : $this->mutatorPrefixes;
        $prefix = null;
        $method = null;

        foreach ($prefixes as $prefix) {
            $methodName = $prefix.$ucFirstProperty;

            try {
                $method = new \ReflectionMethod($class, $methodName);
                if ($method->isStatic()) {
                    $method = null;

                    continue;
                }

                if (self::ACCESSOR === $type && \in_array((string) $method->getReturnType(), ['void', 'never'], true)) {
                    $method = null;

                    continue;
                }

                if (
                    (
                        (self::ACCESSOR === $type && !$method->getNumberOfRequiredParameters())
                        || (self::MUTATOR === $type && $method->getNumberOfParameters() >= 1 && $method->getNumberOfRequiredParameters() <= 1)
                    )
                    && $this->canAccessMemberBasedOnItsVisibility($method)
                ) {
                    break;
                }

                $method = null;
            } catch (\ReflectionException) {
                // Try the next prefix if the method doesn't exist
            }
        }

        if (!$method) {
            return null;
        }

        $phpDocNode = ($rawDocNode = $method->getDocComment()) ? $this->getPhpDocNode($rawDocNode) : null;

        if ($inherit && !(self::ACCESSOR === $type ? $phpDocNode?->getReturnTagValues() : $phpDocNode?->getParamTagValues())) {
            if ($inheritedDocBlock = $this->getInheritedDocBlock(self::ACCESSOR === $type ? $method : $method->getParameters()[0])) {
                return [$inheritedDocBlock[0], $prefix, $inheritedDocBlock[3], $inheritedDocBlock[4]];
            }

            $inherit = false !== $inheritedDocBlock;
        }

        if (!$phpDocNode) {
            return null;
        }

        return [$phpDocNode, $prefix, PhpDocInheritance::getDeclaringTrait($method)?->name ?? $method->class, $method->class];
    }

    /**
     * @return array{PhpDocNode, int, null, string, string}|null
     */
    private function getInheritedDocBlockFromProperty(string $class, string $property): ?array
    {
        try {
            $reflectionProperty = new \ReflectionProperty($class, $property);
        } catch (\ReflectionException) {
            return null;
        }

        return $this->canAccessMemberBasedOnItsVisibility($reflectionProperty) ? $this->getInheritedDocBlock($reflectionProperty) ?: null : null;
    }

    /**
     * Returns the docblock that a member without a type tag of its own inherits, with the tag to read, the class where the docblock is written and the class that "self" refers to in it.
     *
     * @return array{PhpDocNode, int, null, string, string}|false|null False when the native type of the member is more precise than the type of the docblock
     */
    private function getInheritedDocBlock(\ReflectionMethod|\ReflectionParameter|\ReflectionProperty $member): array|false|null
    {
        foreach (PhpDocInheritance::getOverriddenMembers($member) as [$overriddenMember, $docClass, $selfClass]) {
            if (!$rawDocNode = ($overriddenMember instanceof \ReflectionParameter ? $overriddenMember->getDeclaringFunction() : $overriddenMember)->getDocComment()) {
                continue;
            }

            $docNode = $this->getPhpDocNode($rawDocNode);

            [$tagValues, $source] = match (true) {
                $overriddenMember instanceof \ReflectionMethod => [$docNode->getReturnTagValues(), self::ACCESSOR],
                $overriddenMember instanceof \ReflectionParameter => [$this->filterDocBlockParams($docNode, $overriddenMember->name), self::MUTATOR],
                default => [$docNode->getVarTagValues(), self::PROPERTY],
            };

            if ($tagValues) {
                if (!PhpDocInheritance::hasSameNativeType($member, $overriddenMember, $selfClass)) {
                    return null;
                }

                try {
                    $type = $this->stringTypeResolver->resolve((string) (\is_array($tagValues) ? $tagValues[0] : $tagValues)->type, $this->createTypeContext($member->getDeclaringClass()->name, $docClass->name, $selfClass));
                } catch (UnsupportedException|InvalidArgumentException) {
                    $type = null;
                }

                return !$type || PhpDocInheritance::fitsAddedNativeType($type, $member, $overriddenMember) ? [$docNode, $source, null, $docClass->name, $selfClass] : false;
            }
        }

        return null;
    }

    private function getPhpDocNode(string $rawDocNode): PhpDocNode
    {
        $tokens = new TokenIterator($this->lexer->tokenize($rawDocNode));
        $phpDocNode = $this->phpDocParser->parse($tokens);
        $tokens->consumeTokenType(Lexer::TOKEN_END);

        return $phpDocNode;
    }

    private function canAccessMemberBasedOnItsVisibility(\ReflectionProperty|\ReflectionMethod $member): bool
    {
        return $this->allowPrivateAccess || $member->isPublic();
    }

    private function isPromotedProperty(string $class, string $property): bool
    {
        try {
            return (new \ReflectionProperty($class, $property))->isPromoted();
        } catch (\ReflectionException) {
            return false;
        }
    }

    /**
     * Creates a type context that reads class names where the docblock is written, and that resolves "self" to the class using a trait.
     */
    private function createTypeContext(string $class, ?string $declaringClass, ?string $selfClass): TypeContext
    {
        $typeContext = $this->typeContextFactory->createFromClassName($class, $declaringClass);

        if (null === $selfClass || $selfClass === $typeContext->declaringClassName) {
            return $typeContext;
        }

        return new TypeContext($typeContext->calledClassName, $selfClass, $typeContext->namespace, $typeContext->uses, $typeContext->templates, $typeContext->typeAliases, $typeContext->inheritedTemplateTypes ?? []);
    }
}
