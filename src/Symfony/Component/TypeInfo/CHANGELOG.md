CHANGELOG
=========

8.3
---

 * Add `IntRangeType`, `FloatRangeType`, `LiteralType`, `StringRefinementType` and `ClassStringType`, and the `Type::intRange()`, `Type::floatRange()`, `Type::literal()`, `Type::stringRefinement()` and `Type::classString()` factories
 * Add the `StringRefinement` enum
 * Add the `$refinements` argument to `StringTypeResolver` and `TypeResolver::create()`
 * Make `BuiltinType` non-final, and its `getTypeIdentifier()`, `isIdentifiedBy()` and `isNullable()` methods final
 * Make `PhpDocAwareReflectionTypeResolver` read the `@phpstan-` and `@psalm-` variants of the `@param`, `@var` and `@return` tags, and prefer them

8.2
---

 * Add `TypeInfoBundle`, which provides the `type_info` configuration and the services previously provided by `FrameworkBundle` under `framework.type_info`
 * Add support for `@template-covariant`, `@template-contravariant` and their vendor prefixed synonyms
 * Add `Type::map()` to map a type and its parts bottom-up
 * Add `Type::getMismatches()` and `TypeMismatch` to tell where and why a value is not accepted by a type
 * Add `TypeContext::$inheritedTemplateTypes` to resolve the templates of parent classes, interfaces and traits with the types given by `@extends`, `@implements` and `@use` tags
 * Make `PhpDocAwareReflectionTypeResolver` inherit PHPDoc types from parent classes, interfaces and abstract trait methods

8.1
---

 * Add `ObjectShapeType` to represent the exact shape of an anonymous object
 * Resolve tentative return types

8.0
---

 * Constructing a `CollectionType` instance as a list that is not an array throws an `InvalidArgumentException`
 * Remove the third `$asList` argument of `TypeFactoryTrait::iterable()`, use `TypeFactoryTrait::list()` instead

   ```diff
    use Symfony\Component\TypeInfo\Type;

   -$type = Type::iterable(Type::string(), asList: true);
   +$type = Type::list(Type::string());
   ```

7.4
---

 * Add extra type alias support in `TypeContext` and `StringTypeResolver`

7.3
---

 * Add `Type::accepts()` method
 * Add the `TypeFactoryTrait::fromValue()`, `TypeFactoryTrait::arrayShape()`, and `TypeFactoryTrait::arrayKey()` methods
 * Deprecate constructing a `CollectionType` instance as a list that is not an array
 * Deprecate the third `$asList` argument of `TypeFactoryTrait::iterable()`, use `TypeFactoryTrait::list()` instead
 * Add type alias support in `TypeContext` and `StringTypeResolver`
 * Add `CollectionType::mergeCollectionValueTypes()` method
 * Add `ArrayShapeType` to represent the exact shape of an array
 * Add `Type::traverse()` method

7.2
---

 * Add construction validation for `BackedEnumType`, `CollectionType`, `GenericType`, `IntersectionType`, and `UnionType`
 * Add `TypeIdentifier::isStandalone()`, `TypeIdentifier::isScalar()`, and `TypeIdentifier::isBool()` methods
 * Add `WrappingTypeInterface` and `CompositeTypeInterface` type interfaces
 * Add `NullableType` type class
 * Rename `Type::isA()` to `Type::isIdentifiedBy()` and `Type::is()` to `Type::isSatisfiedBy()`
 * Remove `Type::__call()`
 * Remove `Type::getBaseType()`, use `WrappingTypeInterface::getWrappedType()` instead
 * Remove `Type::asNonNullable()`, use `NullableType::getWrappedType()` instead
 * Remove `CompositeTypeTrait`
 * Add `PhpDocAwareReflectionTypeResolver` resolver
 * The type resolvers are not marked as `@internal` anymore
 * The component is not marked as `@experimental` anymore

7.1
---

 * Add the component as experimental
