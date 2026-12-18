<?php

/*
 * This file is part of the Symfony package.
 *
 * (c) Fabien Potencier <fabien@symfony.com>
 *
 * For the full copyright and license information, please view the LICENSE
 * file that was distributed with this source code.
 */

namespace Symfony\Component\ObjectMapper\Tests;

use Doctrine\Persistence\Proxy;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\Attributes\RequiresPhp;
use PHPUnit\Framework\TestCase;
use Psr\Container\ContainerInterface;
use Symfony\Component\ObjectMapper\Attribute\Map;
use Symfony\Component\ObjectMapper\Exception\MappingException;
use Symfony\Component\ObjectMapper\Exception\MappingTransformException;
use Symfony\Component\ObjectMapper\Exception\NoSuchPropertyException;
use Symfony\Component\ObjectMapper\Metadata\Mapping;
use Symfony\Component\ObjectMapper\Metadata\ObjectMapperMetadataFactoryInterface;
use Symfony\Component\ObjectMapper\Metadata\ReflectionObjectMapperMetadataFactory;
use Symfony\Component\ObjectMapper\ObjectMapper;
use Symfony\Component\ObjectMapper\ObjectMapperInterface;
use Symfony\Component\ObjectMapper\Tests\Fixtures\A;
use Symfony\Component\ObjectMapper\Tests\Fixtures\B;
use Symfony\Component\ObjectMapper\Tests\Fixtures\C;
use Symfony\Component\ObjectMapper\Tests\Fixtures\CacheKeyCollision\Foo as CacheKeyCollisionFoo;
use Symfony\Component\ObjectMapper\Tests\Fixtures\CacheKeyCollision\Foobar as CacheKeyCollisionFoobar;
use Symfony\Component\ObjectMapper\Tests\Fixtures\CacheKeyCollision\Target as CacheKeyCollisionTarget;
use Symfony\Component\ObjectMapper\Tests\Fixtures\ClassWithoutTarget;
use Symfony\Component\ObjectMapper\Tests\Fixtures\ConditionalConstructorArgument\InputSource;
use Symfony\Component\ObjectMapper\Tests\Fixtures\ConditionalSourceMap\Address as ConditionalSourceMapAddress;
use Symfony\Component\ObjectMapper\Tests\Fixtures\ConditionalSourceMap\User as ConditionalSourceMapUser;
use Symfony\Component\ObjectMapper\Tests\Fixtures\ConditionalSourceMap\UserDto as ConditionalSourceMapUserDto;
use Symfony\Component\ObjectMapper\Tests\Fixtures\ConstructorParameterType\Address as ConstructorParameterTypeAddress;
use Symfony\Component\ObjectMapper\Tests\Fixtures\ConstructorParameterType\AddressInput as ConstructorParameterTypeAddressInput;
use Symfony\Component\ObjectMapper\Tests\Fixtures\ConstructorParameterType\CoordinatesInput as ConstructorParameterTypeCoordinatesInput;
use Symfony\Component\ObjectMapper\Tests\Fixtures\ConstructorParameterType\DeliveryInput as ConstructorParameterTypeDeliveryInput;
use Symfony\Component\ObjectMapper\Tests\Fixtures\ConstructorParameterType\LocatableParcel as ConstructorParameterTypeLocatableParcel;
use Symfony\Component\ObjectMapper\Tests\Fixtures\ConstructorParameterType\ParcelInput as ConstructorParameterTypeParcelInput;
use Symfony\Component\ObjectMapper\Tests\Fixtures\ConstructorParameterType\PinInput as ConstructorParameterTypePinInput;
use Symfony\Component\ObjectMapper\Tests\Fixtures\ConstructorParameterType\Shipment as ConstructorParameterTypeShipment;
use Symfony\Component\ObjectMapper\Tests\Fixtures\ConstructorParameterType\ShipmentInput as ConstructorParameterTypeShipmentInput;
use Symfony\Component\ObjectMapper\Tests\Fixtures\ConstructorParameterType\ShipmentPlainInput as ConstructorParameterTypeShipmentPlainInput;
use Symfony\Component\ObjectMapper\Tests\Fixtures\ConstructorParameterType\ShipmentRenamedInput as ConstructorParameterTypeShipmentRenamedInput;
use Symfony\Component\ObjectMapper\Tests\Fixtures\ConstructorParameterType\ShipmentWithAddressTransform as ConstructorParameterTypeShipmentWithAddressTransform;
use Symfony\Component\ObjectMapper\Tests\Fixtures\ConstructorParameterType\ShipmentWithUntypedAddress as ConstructorParameterTypeShipmentWithUntypedAddress;
use Symfony\Component\ObjectMapper\Tests\Fixtures\ConstructorParameterType\UntypedParcel as ConstructorParameterTypeUntypedParcel;
use Symfony\Component\ObjectMapper\Tests\Fixtures\D;
use Symfony\Component\ObjectMapper\Tests\Fixtures\DeeperRecursion\Recursive;
use Symfony\Component\ObjectMapper\Tests\Fixtures\DeeperRecursion\RecursiveDto;
use Symfony\Component\ObjectMapper\Tests\Fixtures\DeeperRecursion\Relation;
use Symfony\Component\ObjectMapper\Tests\Fixtures\DeeperRecursion\RelationDto;
use Symfony\Component\ObjectMapper\Tests\Fixtures\DefaultLazy\OrderSource;
use Symfony\Component\ObjectMapper\Tests\Fixtures\DefaultLazy\OrderTarget;
use Symfony\Component\ObjectMapper\Tests\Fixtures\DefaultLazy\UserSource;
use Symfony\Component\ObjectMapper\Tests\Fixtures\DefaultLazy\UserTarget;
use Symfony\Component\ObjectMapper\Tests\Fixtures\DefaultValueStdClass\TargetDto;
use Symfony\Component\ObjectMapper\Tests\Fixtures\DirectionlessTargetTransform\Product as DirectionlessTransformProduct;
use Symfony\Component\ObjectMapper\Tests\Fixtures\DirectionlessTargetTransform\ProductInput as DirectionlessTransformProductInput;
use Symfony\Component\ObjectMapper\Tests\Fixtures\EmbeddedMapping\Address;
use Symfony\Component\ObjectMapper\Tests\Fixtures\EmbeddedMapping\User as UserEmbeddedMapping;
use Symfony\Component\ObjectMapper\Tests\Fixtures\EmbeddedMapping\UserDto;
use Symfony\Component\ObjectMapper\Tests\Fixtures\ExplicitSource\NestedSource as ExplicitSourceNestedSource;
use Symfony\Component\ObjectMapper\Tests\Fixtures\ExplicitSource\NestedTarget as ExplicitSourceNestedTarget;
use Symfony\Component\ObjectMapper\Tests\Fixtures\ExplicitSource\Source as ExplicitSource;
use Symfony\Component\ObjectMapper\Tests\Fixtures\ExplicitSource\Target as ExplicitSourceTarget;
use Symfony\Component\ObjectMapper\Tests\Fixtures\ExplicitTargetPriority\ChildSource as ExplicitTargetPriorityChildSource;
use Symfony\Component\ObjectMapper\Tests\Fixtures\ExplicitTargetPriority\ConditionalSource as ExplicitTargetPriorityConditionalSource;
use Symfony\Component\ObjectMapper\Tests\Fixtures\ExplicitTargetPriority\ReversedSource as ExplicitTargetPriorityReversedSource;
use Symfony\Component\ObjectMapper\Tests\Fixtures\ExplicitTargetPriority\Source as ExplicitTargetPrioritySource;
use Symfony\Component\ObjectMapper\Tests\Fixtures\FalseCondition\DisabledSource as FalseConditionDisabledSource;
use Symfony\Component\ObjectMapper\Tests\Fixtures\FalseCondition\OtherTarget as FalseConditionOtherTarget;
use Symfony\Component\ObjectMapper\Tests\Fixtures\FalseCondition\Source as FalseConditionSource;
use Symfony\Component\ObjectMapper\Tests\Fixtures\Flatten\TargetUser;
use Symfony\Component\ObjectMapper\Tests\Fixtures\Flatten\User;
use Symfony\Component\ObjectMapper\Tests\Fixtures\Flatten\UserProfile;
use Symfony\Component\ObjectMapper\Tests\Fixtures\GetterOnlySource\Address as GetterOnlySourceAddress;
use Symfony\Component\ObjectMapper\Tests\Fixtures\GetterOnlySource\AnonymousPerson as GetterOnlySourceAnonymousPerson;
use Symfony\Component\ObjectMapper\Tests\Fixtures\GetterOnlySource\Card as GetterOnlySourceCard;
use Symfony\Component\ObjectMapper\Tests\Fixtures\GetterOnlySource\ChildPerson as GetterOnlySourceChildPerson;
use Symfony\Component\ObjectMapper\Tests\Fixtures\GetterOnlySource\Contact as GetterOnlySourceContact;
use Symfony\Component\ObjectMapper\Tests\Fixtures\GetterOnlySource\DeliverySource as GetterOnlySourceDeliverySource;
use Symfony\Component\ObjectMapper\Tests\Fixtures\GetterOnlySource\MagicAccount as GetterOnlySourceMagicAccount;
use Symfony\Component\ObjectMapper\Tests\Fixtures\GetterOnlySource\NamedPerson as GetterOnlySourceNamedPerson;
use Symfony\Component\ObjectMapper\Tests\Fixtures\GetterOnlySource\NonPromotedShopper as GetterOnlySourceNonPromotedShopper;
use Symfony\Component\ObjectMapper\Tests\Fixtures\GetterOnlySource\Owner as GetterOnlySourceOwner;
use Symfony\Component\ObjectMapper\Tests\Fixtures\GetterOnlySource\Person as GetterOnlySourcePerson;
use Symfony\Component\ObjectMapper\Tests\Fixtures\GetterOnlySource\SecretContact as GetterOnlySourceSecretContact;
use Symfony\Component\ObjectMapper\Tests\Fixtures\GetterOnlySource\SecretPerson as GetterOnlySourceSecretPerson;
use Symfony\Component\ObjectMapper\Tests\Fixtures\GetterOnlySource\Shopper as GetterOnlySourceShopper;
use Symfony\Component\ObjectMapper\Tests\Fixtures\GetterOnlySource\ShopperWithTransform as GetterOnlySourceShopperWithTransform;
use Symfony\Component\ObjectMapper\Tests\Fixtures\GetterOnlySource\UninitializedPerson as GetterOnlySourceUninitializedPerson;
use Symfony\Component\ObjectMapper\Tests\Fixtures\GetterOnlySource\UnsavedAccount as GetterOnlySourceUnsavedAccount;
use Symfony\Component\ObjectMapper\Tests\Fixtures\HydrateObject\SourceOnly;
use Symfony\Component\ObjectMapper\Tests\Fixtures\InitializedConstructor\A as InitializedConstructorA;
use Symfony\Component\ObjectMapper\Tests\Fixtures\InitializedConstructor\B as InitializedConstructorB;
use Symfony\Component\ObjectMapper\Tests\Fixtures\InitializedConstructor\C as InitializedConstructorC;
use Symfony\Component\ObjectMapper\Tests\Fixtures\InitializedConstructor\D as InitializedConstructorD;
use Symfony\Component\ObjectMapper\Tests\Fixtures\InitializedConstructor\VariadicTarget;
use Symfony\Component\ObjectMapper\Tests\Fixtures\InstanceCallback\A as InstanceCallbackA;
use Symfony\Component\ObjectMapper\Tests\Fixtures\InstanceCallback\B as InstanceCallbackB;
use Symfony\Component\ObjectMapper\Tests\Fixtures\InstanceCallbackWithArguments\A as InstanceCallbackWithArgumentsA;
use Symfony\Component\ObjectMapper\Tests\Fixtures\InstanceCallbackWithArguments\B as InstanceCallbackWithArgumentsB;
use Symfony\Component\ObjectMapper\Tests\Fixtures\LazyFoo;
use Symfony\Component\ObjectMapper\Tests\Fixtures\MagicGet\MagicGetUser;
use Symfony\Component\ObjectMapper\Tests\Fixtures\MagicGet\MagicGetUserView;
use Symfony\Component\ObjectMapper\Tests\Fixtures\MapExistingObject\ExistingObjectWithPublicProperty;
use Symfony\Component\ObjectMapper\Tests\Fixtures\MapExistingObject\ExistingObjectWithSetter;
use Symfony\Component\ObjectMapper\Tests\Fixtures\MapExistingObject\NestedExistingTagTransformer;
use Symfony\Component\ObjectMapper\Tests\Fixtures\MapExistingObject\Post as MapExistingObjectPost;
use Symfony\Component\ObjectMapper\Tests\Fixtures\MapExistingObject\PostDto;
use Symfony\Component\ObjectMapper\Tests\Fixtures\MapExistingObject\Tag;
use Symfony\Component\ObjectMapper\Tests\Fixtures\MapStruct\AToBMapper;
use Symfony\Component\ObjectMapper\Tests\Fixtures\MapStruct\MapStructMapperMetadataFactory;
use Symfony\Component\ObjectMapper\Tests\Fixtures\MapStruct\Source;
use Symfony\Component\ObjectMapper\Tests\Fixtures\MapStruct\Target;
use Symfony\Component\ObjectMapper\Tests\Fixtures\MapTargetToSource\A as MapTargetToSourceA;
use Symfony\Component\ObjectMapper\Tests\Fixtures\MapTargetToSource\B as MapTargetToSourceB;
use Symfony\Component\ObjectMapper\Tests\Fixtures\MapTargetToSource\C as MapTargetToSourceC;
use Symfony\Component\ObjectMapper\Tests\Fixtures\MultipleSourcesWithTransform\ApiSource as MultipleSourcesWithTransformApiSource;
use Symfony\Component\ObjectMapper\Tests\Fixtures\MultipleSourcesWithTransform\FormSource as MultipleSourcesWithTransformFormSource;
use Symfony\Component\ObjectMapper\Tests\Fixtures\MultipleSourcesWithTransform\LegacyApiSource as MultipleSourcesWithTransformLegacyApiSource;
use Symfony\Component\ObjectMapper\Tests\Fixtures\MultipleSourcesWithTransform\Target as MultipleSourcesWithTransformTarget;
use Symfony\Component\ObjectMapper\Tests\Fixtures\MultipleTargetProperty\A as MultipleTargetPropertyA;
use Symfony\Component\ObjectMapper\Tests\Fixtures\MultipleTargetProperty\B as MultipleTargetPropertyB;
use Symfony\Component\ObjectMapper\Tests\Fixtures\MultipleTargetProperty\C as MultipleTargetPropertyC;
use Symfony\Component\ObjectMapper\Tests\Fixtures\MultipleTargets\A as MultipleTargetsA;
use Symfony\Component\ObjectMapper\Tests\Fixtures\MultipleTargets\C as MultipleTargetsC;
use Symfony\Component\ObjectMapper\Tests\Fixtures\MultipleTargetsWithTransform\PlainTarget as MultipleTargetsWithTransformPlainTarget;
use Symfony\Component\ObjectMapper\Tests\Fixtures\MultipleTargetsWithTransform\Source as MultipleTargetsWithTransformSource;
use Symfony\Component\ObjectMapper\Tests\Fixtures\MyProxy;
use Symfony\Component\ObjectMapper\Tests\Fixtures\NestedClassTransform\Dog;
use Symfony\Component\ObjectMapper\Tests\Fixtures\NestedClassTransform\KennelSource;
use Symfony\Component\ObjectMapper\Tests\Fixtures\NestedClassTransform\KennelTarget;
use Symfony\Component\ObjectMapper\Tests\Fixtures\NestedConstructedTarget\Inner;
use Symfony\Component\ObjectMapper\Tests\Fixtures\NestedConstructedTarget\InnerMapped;
use Symfony\Component\ObjectMapper\Tests\Fixtures\NestedConstructedTarget\Outer;
use Symfony\Component\ObjectMapper\Tests\Fixtures\NestedLazyGhost\ArrayObjectTarget as NestedLazyGhostArrayObjectTarget;
use Symfony\Component\ObjectMapper\Tests\Fixtures\NestedLazyGhost\ParentSource as NestedLazyGhostParentSource;
use Symfony\Component\ObjectMapper\Tests\Fixtures\NestedLazyGhost\StdClassTarget as NestedLazyGhostStdClassTarget;
use Symfony\Component\ObjectMapper\Tests\Fixtures\NestedMappingWithClassTransformer\ChildWithClassTransformTarget;
use Symfony\Component\ObjectMapper\Tests\Fixtures\NestedMappingWithClassTransformer\ChildWithoutClassTransformerTarget;
use Symfony\Component\ObjectMapper\Tests\Fixtures\NestedMappingWithClassTransformer\ParentSource;
use Symfony\Component\ObjectMapper\Tests\Fixtures\NestedMappingWithClassTransformer\ParentTarget;
use Symfony\Component\ObjectMapper\Tests\Fixtures\NestedMultiTarget\InnerSource;
use Symfony\Component\ObjectMapper\Tests\Fixtures\NestedMultiTarget\InnerTargetA;
use Symfony\Component\ObjectMapper\Tests\Fixtures\NestedMultiTarget\InnerTargetB;
use Symfony\Component\ObjectMapper\Tests\Fixtures\NestedMultiTarget\MapToInnerTargetB;
use Symfony\Component\ObjectMapper\Tests\Fixtures\NestedMultiTarget\OuterSource as MultiTargetOuterSource;
use Symfony\Component\ObjectMapper\Tests\Fixtures\NestedMultiTarget\OuterSourceWithRenamedProperty;
use Symfony\Component\ObjectMapper\Tests\Fixtures\NestedMultiTarget\OuterTarget as MultiTargetOuterTarget;
use Symfony\Component\ObjectMapper\Tests\Fixtures\NestedMultiTarget\OuterTargetWithInnerSourceProperty;
use Symfony\Component\ObjectMapper\Tests\Fixtures\NestedMultiTarget\OuterTargetWithInterfaceProperty;
use Symfony\Component\ObjectMapper\Tests\Fixtures\NestedMultiTarget\OuterTargetWithRenamedProperty;
use Symfony\Component\ObjectMapper\Tests\Fixtures\NestedMultiTarget\OuterTargetWithUntypedProperty;
use Symfony\Component\ObjectMapper\Tests\Fixtures\NestedValueOfPropertyType\OuterSource as PropertyTypeOuterSource;
use Symfony\Component\ObjectMapper\Tests\Fixtures\NestedValueOfPropertyType\OuterTarget as PropertyTypeOuterTarget;
use Symfony\Component\ObjectMapper\Tests\Fixtures\OutgoingRename\Source as OutgoingRenameSource;
use Symfony\Component\ObjectMapper\Tests\Fixtures\OutgoingRename\Target as OutgoingRenameTarget;
use Symfony\Component\ObjectMapper\Tests\Fixtures\OutgoingTransform\Source as OutgoingTransformSource;
use Symfony\Component\ObjectMapper\Tests\Fixtures\OutgoingTransform\Target as OutgoingTransformTarget;
use Symfony\Component\ObjectMapper\Tests\Fixtures\PartialInput\FinalInput;
use Symfony\Component\ObjectMapper\Tests\Fixtures\PartialInput\PartialInput;
use Symfony\Component\ObjectMapper\Tests\Fixtures\PassThroughTransform\Event as PassThroughTransformEvent;
use Symfony\Component\ObjectMapper\Tests\Fixtures\PassThroughTransform\EventInput as PassThroughTransformEventInput;
use Symfony\Component\ObjectMapper\Tests\Fixtures\PassThroughTransform\InvoiceInput as PassThroughTransformInvoiceInput;
use Symfony\Component\ObjectMapper\Tests\Fixtures\PassThroughTransform\Order as PassThroughTransformOrder;
use Symfony\Component\ObjectMapper\Tests\Fixtures\PassThroughTransform\OrderInput as PassThroughTransformOrderInput;
use Symfony\Component\ObjectMapper\Tests\Fixtures\PassThroughTransform\PlainOrderInput as PassThroughTransformPlainOrderInput;
use Symfony\Component\ObjectMapper\Tests\Fixtures\PassThroughTransform\PreparedOrderInput as PassThroughTransformPreparedOrderInput;
use Symfony\Component\ObjectMapper\Tests\Fixtures\PrivateParentProperty\ChildEntity;
use Symfony\Component\ObjectMapper\Tests\Fixtures\PrivateParentProperty\ChildEntityDto;
use Symfony\Component\ObjectMapper\Tests\Fixtures\PrivateParentProperty\ConstructorlessChildEntityDto;
use Symfony\Component\ObjectMapper\Tests\Fixtures\PrivateParentProperty\MappedChildEntity;
use Symfony\Component\ObjectMapper\Tests\Fixtures\PrivateParentProperty\MappedChildEntityDto;
use Symfony\Component\ObjectMapper\Tests\Fixtures\PrivateParentProperty\MappedStatusSource;
use Symfony\Component\ObjectMapper\Tests\Fixtures\PrivateParentProperty\PromotedChildEntity;
use Symfony\Component\ObjectMapper\Tests\Fixtures\PrivateParentProperty\PromotedEntitySource;
use Symfony\Component\ObjectMapper\Tests\Fixtures\PrivateParentProperty\RedeclaredChildEntity;
use Symfony\Component\ObjectMapper\Tests\Fixtures\PrivateParentProperty\RedeclaredChildEntityDto;
use Symfony\Component\ObjectMapper\Tests\Fixtures\PrivateParentProperty\SetterChildEntity;
use Symfony\Component\ObjectMapper\Tests\Fixtures\PrivateParentProperty\StatusSource;
use Symfony\Component\ObjectMapper\Tests\Fixtures\PromotedConstructor\Source as PromotedConstructorSource;
use Symfony\Component\ObjectMapper\Tests\Fixtures\PromotedConstructor\Target as PromotedConstructorTarget;
use Symfony\Component\ObjectMapper\Tests\Fixtures\PromotedConstructorWithMetadata\Source as PromotedConstructorWithMetadataSource;
use Symfony\Component\ObjectMapper\Tests\Fixtures\PromotedConstructorWithMetadata\Target as PromotedConstructorWithMetadataTarget;
use Symfony\Component\ObjectMapper\Tests\Fixtures\PromotedPropertiesWithInstanceHook\Event as PromotedPropertiesWithInstanceHookEvent;
use Symfony\Component\ObjectMapper\Tests\Fixtures\PromotedPropertiesWithInstanceHook\EventSource as PromotedPropertiesWithInstanceHookEventSource;
use Symfony\Component\ObjectMapper\Tests\Fixtures\PromotedPropertiesWithInstanceHook\PlainSource as PromotedPropertiesWithInstanceHookPlainSource;
use Symfony\Component\ObjectMapper\Tests\Fixtures\PromotedPropertiesWithInstanceHook\Profile as PromotedPropertiesWithInstanceHookProfile;
use Symfony\Component\ObjectMapper\Tests\Fixtures\PromotedPropertiesWithInstanceHook\ProfileSource as PromotedPropertiesWithInstanceHookProfileSource;
use Symfony\Component\ObjectMapper\Tests\Fixtures\PromotedPropertiesWithInstanceHook\Source as PromotedPropertiesWithInstanceHookSource;
use Symfony\Component\ObjectMapper\Tests\Fixtures\PromotedPropertiesWithInstanceHook\Target as PromotedPropertiesWithInstanceHookTarget;
use Symfony\Component\ObjectMapper\Tests\Fixtures\PromotedPropertiesWithInstanceHook\TargetReturnedAsIs as PromotedPropertiesWithInstanceHookTargetReturnedAsIs;
use Symfony\Component\ObjectMapper\Tests\Fixtures\PromotedPropertiesWithInstanceHook\TargetWithOwnTransform as PromotedPropertiesWithInstanceHookTargetWithOwnTransform;
use Symfony\Component\ObjectMapper\Tests\Fixtures\PromotedPropertiesWithInstanceHook\TargetWithSetter as PromotedPropertiesWithInstanceHookTargetWithSetter;
use Symfony\Component\ObjectMapper\Tests\Fixtures\ProxiedSource\Address as ProxiedSourceAddress;
use Symfony\Component\ObjectMapper\Tests\Fixtures\ProxiedSource\AddressDto as ProxiedSourceAddressDto;
use Symfony\Component\ObjectMapper\Tests\Fixtures\ProxiedSource\CountryDoctrineProxy;
use Symfony\Component\ObjectMapper\Tests\Fixtures\ProxiedSource\CountryDto;
use Symfony\Component\ObjectMapper\Tests\Fixtures\ProxiedSource\CountrySubclass;
use Symfony\Component\ObjectMapper\Tests\Fixtures\ProxiedSource\CountryVirtualProxy;
use Symfony\Component\ObjectMapper\Tests\Fixtures\ReadOnlyPromotedProperty\ReadOnlyPromotedPropertyA;
use Symfony\Component\ObjectMapper\Tests\Fixtures\ReadOnlyPromotedProperty\ReadOnlyPromotedPropertyAMapped;
use Symfony\Component\ObjectMapper\Tests\Fixtures\ReadOnlyPromotedProperty\ReadOnlyPromotedPropertyB;
use Symfony\Component\ObjectMapper\Tests\Fixtures\ReadOnlyPromotedProperty\ReadOnlyPromotedPropertyBMapped;
use Symfony\Component\ObjectMapper\Tests\Fixtures\Recursion\AB;
use Symfony\Component\ObjectMapper\Tests\Fixtures\Recursion\Dto;
use Symfony\Component\ObjectMapper\Tests\Fixtures\RecursionCacheMultiTarget\SelfSource as RecursionCacheSelfSource;
use Symfony\Component\ObjectMapper\Tests\Fixtures\RecursionCacheMultiTarget\SelfSummaryTarget as RecursionCacheSelfSummaryTarget;
use Symfony\Component\ObjectMapper\Tests\Fixtures\RecursionCacheMultiTarget\SelfTarget as RecursionCacheSelfTarget;
use Symfony\Component\ObjectMapper\Tests\Fixtures\RenamedConstructorArgument\MappedFromAnotherPropertyTarget as RenamedConstructorArgumentMappedFromAnotherPropertyTarget;
use Symfony\Component\ObjectMapper\Tests\Fixtures\RenamedConstructorArgument\OptionalArgumentsTarget as RenamedConstructorArgumentOptionalArgumentsTarget;
use Symfony\Component\ObjectMapper\Tests\Fixtures\RenamedConstructorArgument\RequiredArgumentsTarget as RenamedConstructorArgumentRequiredArgumentsTarget;
use Symfony\Component\ObjectMapper\Tests\Fixtures\RenamedConstructorArgument\Source as RenamedConstructorArgumentSource;
use Symfony\Component\ObjectMapper\Tests\Fixtures\RenamedConstructorArgument\SourceWithoutMetadata as RenamedConstructorArgumentSourceWithoutMetadata;
use Symfony\Component\ObjectMapper\Tests\Fixtures\SelfTypedProperty\ChildSource as SelfTypedPropertyChildSource;
use Symfony\Component\ObjectMapper\Tests\Fixtures\SelfTypedProperty\ChildTarget as SelfTypedPropertyChildTarget;
use Symfony\Component\ObjectMapper\Tests\Fixtures\SelfTypedProperty\ParentlessTarget as SelfTypedPropertyParentlessTarget;
use Symfony\Component\ObjectMapper\Tests\Fixtures\SelfTypedProperty\ParentTarget as SelfTypedPropertyParentTarget;
use Symfony\Component\ObjectMapper\Tests\Fixtures\SelfTypedProperty\RelatedSource as SelfTypedPropertyRelatedSource;
use Symfony\Component\ObjectMapper\Tests\Fixtures\SelfTypedProperty\Source as SelfTypedPropertySource;
use Symfony\Component\ObjectMapper\Tests\Fixtures\SelfTypedProperty\Target as SelfTypedPropertyTarget;
use Symfony\Component\ObjectMapper\Tests\Fixtures\ServiceLoadedValue\LoadedValueService;
use Symfony\Component\ObjectMapper\Tests\Fixtures\ServiceLoadedValue\ServiceLoadedValueTransformer;
use Symfony\Component\ObjectMapper\Tests\Fixtures\ServiceLoadedValue\ValueToMap;
use Symfony\Component\ObjectMapper\Tests\Fixtures\ServiceLoadedValue\ValueToMapRelation;
use Symfony\Component\ObjectMapper\Tests\Fixtures\ServiceLocator\A as ServiceLocatorA;
use Symfony\Component\ObjectMapper\Tests\Fixtures\ServiceLocator\B as ServiceLocatorB;
use Symfony\Component\ObjectMapper\Tests\Fixtures\ServiceLocator\ConditionCallable;
use Symfony\Component\ObjectMapper\Tests\Fixtures\ServiceLocator\TransformCallable;
use Symfony\Component\ObjectMapper\Tests\Fixtures\SharedReferences\MemberSource;
use Symfony\Component\ObjectMapper\Tests\Fixtures\SharedReferences\TeamSource;
use Symfony\Component\ObjectMapper\Tests\Fixtures\SkippedPromotedMap\MappedThenRejectedTarget as SkippedPromotedMapMappedThenRejectedTarget;
use Symfony\Component\ObjectMapper\Tests\Fixtures\SkippedPromotedMap\MappedThenSkippedTarget as SkippedPromotedMapMappedThenSkippedTarget;
use Symfony\Component\ObjectMapper\Tests\Fixtures\SkippedPromotedMap\ReadonlyTarget as SkippedPromotedMapReadonlyTarget;
use Symfony\Component\ObjectMapper\Tests\Fixtures\SkippedPromotedMap\RejectedThenMappedReadonlyTarget as SkippedPromotedMapRejectedThenMappedReadonlyTarget;
use Symfony\Component\ObjectMapper\Tests\Fixtures\SkippedPromotedMap\SkippedTarget as SkippedPromotedMapSkippedTarget;
use Symfony\Component\ObjectMapper\Tests\Fixtures\SkippedPromotedMap\SkippedThenMappedReadonlyTarget as SkippedPromotedMapSkippedThenMappedReadonlyTarget;
use Symfony\Component\ObjectMapper\Tests\Fixtures\SkippedPromotedMap\SkippedThenSameNameSource as SkippedPromotedMapSkippedThenSameNameSource;
use Symfony\Component\ObjectMapper\Tests\Fixtures\SkippedPromotedMap\Source as SkippedPromotedMapSource;
use Symfony\Component\ObjectMapper\Tests\Fixtures\SourceCarriesMetadata\Lead as SourceCarriesMetadataLead;
use Symfony\Component\ObjectMapper\Tests\Fixtures\SourceCarriesMetadata\LeadDto as SourceCarriesMetadataLeadDto;
use Symfony\Component\ObjectMapper\Tests\Fixtures\SourceCarriesMetadata\TypeDto as SourceCarriesMetadataTypeDto;
use Symfony\Component\ObjectMapper\Tests\Fixtures\StaticProperty\Label as StaticPropertyLabel;
use Symfony\Component\ObjectMapper\Tests\Fixtures\StaticProperty\LabelInput as StaticPropertyLabelInput;
use Symfony\Component\ObjectMapper\Tests\Fixtures\StaticProperty\MagicLabelInput as StaticPropertyMagicLabelInput;
use Symfony\Component\ObjectMapper\Tests\Fixtures\StaticProperty\Settings as StaticPropertySettings;
use Symfony\Component\ObjectMapper\Tests\Fixtures\StaticProperty\SettingsInput as StaticPropertySettingsInput;
use Symfony\Component\ObjectMapper\Tests\Fixtures\StaticProperty\Tag as StaticPropertyTag;
use Symfony\Component\ObjectMapper\Tests\Fixtures\StaticProperty\TagInput as StaticPropertyTagInput;
use Symfony\Component\ObjectMapper\Tests\Fixtures\SubclassTargetWithTransform\ChildTarget as SubclassTargetWithTransformChildTarget;
use Symfony\Component\ObjectMapper\Tests\Fixtures\SubclassTargetWithTransform\ParentTarget as SubclassTargetWithTransformParentTarget;
use Symfony\Component\ObjectMapper\Tests\Fixtures\SubclassTargetWithTransform\Source as SubclassTargetWithTransformSource;
use Symfony\Component\ObjectMapper\Tests\Fixtures\TargetClassConstructorArgument\AllowedTarget as TargetClassConstructorArgumentAllowedTarget;
use Symfony\Component\ObjectMapper\Tests\Fixtures\TargetClassConstructorArgument\GuardedTarget as TargetClassConstructorArgumentGuardedTarget;
use Symfony\Component\ObjectMapper\Tests\Fixtures\TargetClassConstructorArgument\PerTargetSource as TargetClassConstructorArgumentPerTargetSource;
use Symfony\Component\ObjectMapper\Tests\Fixtures\TargetClassConstructorArgument\Source as TargetClassConstructorArgumentSource;
use Symfony\Component\ObjectMapper\Tests\Fixtures\TargetTransform\SourceEntity;
use Symfony\Component\ObjectMapper\Tests\Fixtures\TargetTransform\TargetDto as TargetTransformTargetDto;
use Symfony\Component\ObjectMapper\Tests\Fixtures\TransformCollection\TransformCollectionA;
use Symfony\Component\ObjectMapper\Tests\Fixtures\TransformCollection\TransformCollectionB;
use Symfony\Component\ObjectMapper\Tests\Fixtures\TransformCollection\TransformCollectionC;
use Symfony\Component\ObjectMapper\Tests\Fixtures\TransformCollection\TransformCollectionD;
use Symfony\Component\ObjectMapper\Tests\Fixtures\TransformSourceProperty\Source as TransformSourcePropertySource;
use Symfony\Component\ObjectMapper\Tests\Fixtures\TransformSourceProperty\Target as TransformSourcePropertyTarget;
use Symfony\Component\ObjectMapper\Tests\Fixtures\Uninitialized\Post;
use Symfony\Component\ObjectMapper\Tests\Fixtures\Uninitialized\PostView;
use Symfony\Component\ObjectMapper\Tests\Fixtures\Unreadable\Order;
use Symfony\Component\ObjectMapper\Tests\Fixtures\Unreadable\OrderView;
use Symfony\Component\ObjectMapper\Tests\Fixtures\UnwritableTargetProperty\AsymmetricVisibilityTarget;
use Symfony\Component\ObjectMapper\Tests\Fixtures\UnwritableTargetProperty\ReadonlyPropertyTarget;
use Symfony\Component\ObjectMapper\Tests\Fixtures\VirtualProxySource\CountryDto as VirtualProxySourceCountryDto;
use Symfony\Component\ObjectMapper\Tests\Fixtures\VirtualProxySource\CountryProxy as VirtualProxySourceCountryProxy;
use Symfony\Component\ObjectMapper\Tests\Fixtures\WriteOnlyVirtualProperty\ConstructorTarget as WriteOnlyVirtualPropertyConstructorTarget;
use Symfony\Component\ObjectMapper\Tests\Fixtures\WriteOnlyVirtualProperty\Source as WriteOnlyVirtualPropertySource;
use Symfony\Component\PropertyAccess\PropertyAccess;
use Symfony\Component\PropertyAccess\PropertyAccessorInterface;

final class ObjectMapperTest extends TestCase
{
    #[DataProvider('mapProvider')]
    public function testMap($expect, $args, array $deps = [])
    {
        $mapper = new ObjectMapper(...$deps);
        $mapped = $mapper->map(...$args);

        if (\PHP_VERSION_ID >= 80400 && isset($mapped->relation) && $mapped->relation instanceof D) {
            $mapped->relation->baz;
        }

        $this->assertEquals($expect, $mapped);
    }

    /**
     * @return iterable<array{0: object, 1: array, 2: array}>
     */
    public static function mapProvider(): iterable
    {
        $d = new D(baz: 'foo', bat: 'bar');
        $c = new C(foo: 'foo', bar: 'bar');
        $a = new A();
        $a->foo = 'test';
        $a->transform = 'test';
        $a->baz = 'me';
        $a->notinb = 'test';
        $a->relation = $c;
        $a->relationNotMapped = $d;

        $b = new B('test');
        $b->transform = 'TEST';
        $b->baz = 'me';
        $b->nomap = true;
        $b->concat = 'testme';
        $b->relation = $d;
        $b->relationNotMapped = $d;
        yield [$b, [$a]];

        $c = clone $b;
        $c->id = 1;
        yield [$c, [$a, $c]];

        $d = clone $b;
        // with propertyAccessor we call the getter
        $d->concat = 'shouldtestme';

        yield [$d, [$a], [new ReflectionObjectMapperMetadataFactory(), PropertyAccess::createPropertyAccessor()]];

        $existingObjectWithSetterExpected = new ExistingObjectWithSetter('bar');
        $existingObjectWithSetterTarget = new ExistingObjectWithSetter('foo');
        yield [$existingObjectWithSetterExpected, [(object) ['name' => 'bar'], $existingObjectWithSetterTarget], [new ReflectionObjectMapperMetadataFactory(), PropertyAccess::createPropertyAccessor()]];

        $existingObjectWithPublicPropertyExpected = new ExistingObjectWithPublicProperty('bar');
        $existingObjectWithPublicPropertyTarget = new ExistingObjectWithPublicProperty('foo');
        yield [$existingObjectWithPublicPropertyExpected, [(object) ['name' => 'bar'], $existingObjectWithPublicPropertyTarget], [new ReflectionObjectMapperMetadataFactory(), PropertyAccess::createPropertyAccessor()]];

        yield [new MultipleTargetsC(foo: 'bar'), [new MultipleTargetsA()]];
    }

    public function testHasNothingToMapTo()
    {
        $this->expectException(MappingException::class);
        $this->expectExceptionMessage('Mapping target not found for source "class@anonymous".');
        (new ObjectMapper())->map(new class {});
    }

    public function testHasNothingToMapToWithNamedClass()
    {
        $this->expectException(MappingException::class);
        $this->expectExceptionMessage(\sprintf('Mapping target not found for source "%s".', ClassWithoutTarget::class));
        (new ObjectMapper())->map(new ClassWithoutTarget());
    }

    public function testTargetNotFound()
    {
        $this->expectException(MappingException::class);
        $this->expectExceptionMessage(\sprintf('Mapping target class "InexistantClass" does not exist for source "%s".', ClassWithoutTarget::class));
        (new ObjectMapper())->map(new ClassWithoutTarget(), 'InexistantClass');
    }

    public function testRecursion()
    {
        $ab = new AB();
        $ab->ab = $ab;
        $mapper = new ObjectMapper();
        $mapped = $mapper->map($ab);
        $this->assertInstanceOf(Dto::class, $mapped);
        $this->assertSame($mapped, $mapped->dto);
    }

    public function testNestedMapCallDoesNotReconstructExistingTarget()
    {
        $existingTag = new Tag('original name');
        $this->assertSame(1, $existingTag->constructorCalls);

        $mapper = new ObjectMapper(
            transformCallableLocator: $this->getServiceLocator([
                NestedExistingTagTransformer::class => new NestedExistingTagTransformer($existingTag),
            ]),
        );

        $post = $mapper->map(new PostDto(), MapExistingObjectPost::class);

        $this->assertInstanceOf(MapExistingObjectPost::class, $post);
        $this->assertSame($existingTag, $post->tag);
        $this->assertSame('updated name', $existingTag->name);
        $this->assertSame(1, $existingTag->constructorCalls);
    }

    public function testDeeperRecursion()
    {
        $recursive = new Recursive();
        $recursive->name = 'hi';
        $recursive->relation = new Relation();
        $recursive->relation->recursion = $recursive;
        $mapper = new ObjectMapper();
        $mapped = $mapper->map($recursive);
        $this->assertSame($mapped->relation->recursion, $mapped);
        $this->assertInstanceOf(RecursiveDto::class, $mapped);
        $this->assertInstanceOf(RelationDto::class, $mapped->relation);
    }

    public function testMapWithInitializedConstructor()
    {
        $a = new InitializedConstructorA();
        $mapper = new ObjectMapper(new ReflectionObjectMapperMetadataFactory(), PropertyAccess::createPropertyAccessor());
        $b = $mapper->map($a, InitializedConstructorB::class);
        $this->assertInstanceOf(InitializedConstructorB::class, $b);
        $this->assertEquals($b->tags, ['foo', 'bar']);
    }

    public function testMapReliesOnConstructorsOwnInitialization()
    {
        $expected = 'bar';

        $mapper = new ObjectMapper(new ReflectionObjectMapperMetadataFactory(), PropertyAccess::createPropertyAccessor());

        $source = new \stdClass();
        $source->bar = $expected;

        $c = $mapper->map($source, InitializedConstructorC::class);

        $this->assertInstanceOf(InitializedConstructorC::class, $c);
        $this->assertEquals($expected, $c->bar);
    }

    public function testMapConstructorArgumentsDifferFromClassFields()
    {
        $expected = 'bar';

        $mapper = new ObjectMapper(new ReflectionObjectMapperMetadataFactory(), PropertyAccess::createPropertyAccessor());

        $source = new \stdClass();
        $source->bar = $expected;

        $actual = $mapper->map($source, InitializedConstructorD::class);

        $this->assertInstanceOf(InitializedConstructorD::class, $actual);
        $this->assertStringContainsStringIgnoringCase($expected, $actual->barUpperCase);
    }

    public function testMissingVariadicConstructorArgument()
    {
        $mapper = new ObjectMapper();
        $source = (object) ['name' => 'first'];

        $target = $mapper->map($source, VariadicTarget::class);
        $this->assertSame('first', $target->name);
        $this->assertSame([], $target->values);
    }

    public function testExplicitMappingToVariadicConstructorArgument()
    {
        $source = new class {
            public string $name = 'first';

            #[Map(if: false)]
            public string $category = 'ignored';

            #[Map(target: 'tags')]
            public array $labels = ['a', 'b'];
        };

        $target = (new ObjectMapper())->map($source, VariadicTarget::class);
        $this->assertSame('default', $target->category);
        $this->assertSame(['a', 'b'], $target->values);
    }

    public function testMappedVariadicConstructorArgumentPreservesNamedArguments()
    {
        $source = (object) ['name' => 'first', 'tags' => ['a', 'second' => 'b']];

        $target = (new ObjectMapper())->map($source, VariadicTarget::class);
        $this->assertSame('first', $target->name);
        $this->assertSame(['a', 'second' => 'b'], $target->values);
    }

    #[DataProvider('provideNonArrayVariadicConstructorArguments')]
    public function testNonArrayVariadicConstructorArgument(mixed $tags)
    {
        $this->expectException(MappingException::class);
        $this->expectExceptionMessage(\sprintf('The variadic parameter "$tags" of "%s::__construct()" expects an array, "%s" given.', VariadicTarget::class, get_debug_type($tags)));

        (new ObjectMapper())->map((object) ['name' => 'first', 'tags' => $tags], VariadicTarget::class);
    }

    public static function provideNonArrayVariadicConstructorArguments(): iterable
    {
        yield ['a'];
        yield [null];
    }

    public function testVariadicConstructorArgumentsCannotFillASkippedRequiredParameter()
    {
        $source = new class {
            #[Map(if: false)]
            public string $name = 'ignored';

            public array $tags = ['a', 'b'];
        };

        $this->expectException(MappingException::class);
        $this->expectExceptionMessage(\sprintf('Cannot pass variadic arguments to "%s::__construct()" because the required parameter "$name" is missing.', VariadicTarget::class));

        (new ObjectMapper())->map($source, VariadicTarget::class);
    }

    public function testMapToWithInstanceHook()
    {
        $a = new InstanceCallbackA();
        $mapper = new ObjectMapper();
        $b = $mapper->map($a, InstanceCallbackB::class);
        $this->assertInstanceOf(InstanceCallbackB::class, $b);
        $this->assertSame($b->getId(), 1);
        $this->assertSame($b->name, 'test');
    }

    public function testMapToWithInstanceHookWithArguments()
    {
        $a = new InstanceCallbackWithArgumentsA();
        $mapper = new ObjectMapper();
        $b = $mapper->map($a);
        $this->assertInstanceOf(InstanceCallbackWithArgumentsB::class, $b);
        $this->assertSame($a, $b->transformSource);
        $this->assertInstanceOf(InstanceCallbackWithArgumentsB::class, $b->transformValue);
    }

    #[DataProvider('provideAccessor')]
    public function testPromotedPropertiesAreMappedOnATargetCreatedByAClassTransform(?PropertyAccessorInterface $accessor)
    {
        $target = (new ObjectMapper(new ReflectionObjectMapperMetadataFactory(), $accessor))->map(new PromotedPropertiesWithInstanceHookSource(), PromotedPropertiesWithInstanceHookTarget::class);

        $this->assertInstanceOf(PromotedPropertiesWithInstanceHookTarget::class, $target);
        $this->assertSame('factory-id', $target->id);
        $this->assertSame('Ana', $target->name);
        $this->assertSame('ana@example.com', $target->email);
    }

    #[DataProvider('provideAccessor')]
    public function testPromotedPropertiesAreMappedOnATargetCreatedByItsOwnClassTransform(?PropertyAccessorInterface $accessor)
    {
        $target = (new ObjectMapper(new ReflectionObjectMapperMetadataFactory(), $accessor))->map(new PromotedPropertiesWithInstanceHookPlainSource(), PromotedPropertiesWithInstanceHookTargetWithOwnTransform::class);

        $this->assertSame('Ana', $target->name);
        $this->assertSame('ana@example.com', $target->email);
    }

    #[DataProvider('provideAccessor')]
    public function testPromotedPropertyRejectedByTheSourceKeepsTheValueOfTheClassTransform(?PropertyAccessorInterface $accessor)
    {
        $target = (new ObjectMapper(new ReflectionObjectMapperMetadataFactory(), $accessor))->map(new PromotedPropertiesWithInstanceHookSource(), PromotedPropertiesWithInstanceHookTarget::class);

        $this->assertSame('factory-role', $target->role);
    }

    #[DataProvider('provideAccessor')]
    public function testConstructorParameterOfAnotherTypeThanItsPropertyIsLeftToTheClassTransform(?PropertyAccessorInterface $accessor)
    {
        $event = (new ObjectMapper(new ReflectionObjectMapperMetadataFactory(), $accessor))->map(new PromotedPropertiesWithInstanceHookEventSource());

        $this->assertInstanceOf(PromotedPropertiesWithInstanceHookEvent::class, $event);
        $this->assertSame('2026-01-01', $event->startsAt->format('Y-m-d'));
        $this->assertSame('Launch', $event->title);
    }

    #[DataProvider('provideAccessor')]
    public function testConstructorParameterOfTheSameTypeAsItsPropertyIsMappedOnATargetCreatedByAClassTransform(?PropertyAccessorInterface $accessor)
    {
        $profile = (new ObjectMapper(new ReflectionObjectMapperMetadataFactory(), $accessor))->map(new PromotedPropertiesWithInstanceHookProfileSource());

        $this->assertInstanceOf(PromotedPropertiesWithInstanceHookProfile::class, $profile);
        $this->assertSame('Ana', $profile->fullName);
    }

    #[DataProvider('provideAccessor')]
    public function testNullableConstructorParameterOfANonNullablePropertyIsLeftToTheClassTransform(?PropertyAccessorInterface $accessor)
    {
        $profile = (new ObjectMapper(new ReflectionObjectMapperMetadataFactory(), $accessor))->map(new PromotedPropertiesWithInstanceHookProfileSource());

        $this->assertSame('none', $profile->nickname);
    }

    public function testPromotedPropertyWithASetterIsMappedOnATargetCreatedByAClassTransform()
    {
        $target = (new ObjectMapper(new ReflectionObjectMapperMetadataFactory(), PropertyAccess::createPropertyAccessor()))->map(new PromotedPropertiesWithInstanceHookSource(), PromotedPropertiesWithInstanceHookTargetWithSetter::class);

        $this->assertSame('ana', $target->getNickname());
    }

    public function testPromotedPropertyGetsAGetterValueOfTheSourceOnATargetCreatedByAClassTransform()
    {
        $contact = (new ObjectMapper(new ReflectionObjectMapperMetadataFactory(), PropertyAccess::createPropertyAccessor()))->map(new GetterOnlySourcePerson());

        $this->assertSame('Ana Novak', $contact->fullName);
    }

    public function testPrivatePromotedPropertyOfAParentClassGetsAGetterValueOfTheSourceOnATargetCreatedByAClassTransform()
    {
        $contact = (new ObjectMapper(new ReflectionObjectMapperMetadataFactory(), PropertyAccess::createPropertyAccessor()))->map(new GetterOnlySourceChildPerson());

        $this->assertSame('Ana Novak', $contact->getFullName());
    }

    public function testPromotedPropertyGetsAGetterValueOfAnUninitializedPropertyOfTheSourceOnATargetCreatedByAClassTransform()
    {
        $contact = (new ObjectMapper(new ReflectionObjectMapperMetadataFactory(), PropertyAccess::createPropertyAccessor()))->map(new GetterOnlySourceUninitializedPerson());

        $this->assertSame('Ana Novak', $contact->fullName);
    }

    public function testGetterOfTheSourceIsNotReadWithoutAPropertyAccessorOnATargetCreatedByAClassTransform()
    {
        $contact = (new ObjectMapper(new ReflectionObjectMapperMetadataFactory()))->map(new GetterOnlySourcePerson());

        $this->assertSame('unknown', $contact->fullName);
    }

    public function testMappingOfAPromotedPropertyWinsOverAGetterValueOfTheSourceOnATargetCreatedByAClassTransform()
    {
        $mapper = new ObjectMapper(new ReflectionObjectMapperMetadataFactory(), PropertyAccess::createPropertyAccessor());

        $this->assertSame('Ana Smith', $mapper->map(new GetterOnlySourceNamedPerson())->fullName);
        $this->assertSame('unknown', $mapper->map(new GetterOnlySourceAnonymousPerson())->fullName);
        $this->assertSame('unknown', $mapper->map(new GetterOnlySourceSecretPerson(), GetterOnlySourceSecretContact::class)->fullName);
    }

    public function testGetterOfTheSourceIsNotCalledForAPromotedPropertyThatCannotBeWrittenOnATargetCreatedByAClassTransform()
    {
        $account = (new ObjectMapper(new ReflectionObjectMapperMetadataFactory(), PropertyAccess::createPropertyAccessor()))->map(new GetterOnlySourceUnsavedAccount());

        $this->assertSame(42, $account->id);
        $this->assertSame('ACC-42', $account->getReference());
        $this->assertSame('Ana', $account->name);
    }

    public function testMagicPropertyOfTheSourceIsNotReadForAPromotedPropertyThatCannotBeWrittenWithoutAPropertyAccessor()
    {
        $account = (new ObjectMapper(new ReflectionObjectMapperMetadataFactory()))->map(new GetterOnlySourceMagicAccount());

        $this->assertSame('ACC-42', $account->getReference());
        $this->assertSame('Ana', $account->name);
    }

    public function testNestedGetterValueOfTheSourceKeepsItsMappingOnATargetDeclaringAClassTransform()
    {
        $card = (new ObjectMapper(new ReflectionObjectMapperMetadataFactory(), PropertyAccess::createPropertyAccessor()))->map(new GetterOnlySourceOwner(), GetterOnlySourceCard::class);

        $this->assertInstanceOf(GetterOnlySourceContact::class, $card->contact);
    }

    #[DataProvider('provideSourcesWithGetterValues')]
    public function testGetterValueOfTheSourceIsMappedLikeADeclaredProperty(object $source)
    {
        $customer = (new ObjectMapper(new ReflectionObjectMapperMetadataFactory(), PropertyAccess::createPropertyAccessor()))->map($source);

        $this->assertInstanceOf(GetterOnlySourceAddress::class, $customer->address);
        $this->assertSame('Paris', $customer->address->city);
        $this->assertSame('ANA', $customer->name);
    }

    public static function provideSourcesWithGetterValues(): iterable
    {
        yield 'constructor' => [new GetterOnlySourceShopper()];
        yield 'class transform' => [new GetterOnlySourceShopperWithTransform()];
        yield 'non-promoted constructor parameters' => [new GetterOnlySourceNonPromotedShopper()];
    }

    public function testGetterValueOfTheSourceIsPassedAsIsToAConstructorParameterOfAnotherTypeThanItsProperty()
    {
        $delivery = (new ObjectMapper(new ReflectionObjectMapperMetadataFactory(), PropertyAccess::createPropertyAccessor()))->map(new GetterOnlySourceDeliverySource());

        $this->assertSame('Paris', $delivery->address->city);
    }

    #[DataProvider('provideAccessor')]
    public function testPromotedPropertiesAreMappedOnTheInstanceAClassTransformReturnsAsIs(?PropertyAccessorInterface $accessor)
    {
        $target = (new ObjectMapper(new ReflectionObjectMapperMetadataFactory(), $accessor))->map(new PromotedPropertiesWithInstanceHookSource(), PromotedPropertiesWithInstanceHookTargetReturnedAsIs::class);

        $this->assertSame('Ana', $target->name);
    }

    #[DataProvider('provideAccessor')]
    public function testPromotedPropertiesGetTheirConstructorValuesWhenAClassTransformReturnsTheTargetAsIs(?PropertyAccessorInterface $accessor)
    {
        $mapper = new ObjectMapper(new ReflectionObjectMapperMetadataFactory(), $accessor);

        foreach ([$mapper->map(new PassThroughTransformOrderInput()), $mapper->map(new PassThroughTransformPlainOrderInput(), PassThroughTransformOrder::class)] as $order) {
            $this->assertInstanceOf(PassThroughTransformOrder::class, $order);
            $this->assertSame('Ana', $order->customer);
            $this->assertSame(1, $order->quantity);
            $this->assertSame('new', $order->status);
            $this->assertSame('FR', $order->country);
        }
    }

    #[DataProvider('provideAccessor')]
    public function testConstructorRunsWhenAClassTransformReturnsTheTargetAsIs(?PropertyAccessorInterface $accessor)
    {
        $event = (new ObjectMapper(new ReflectionObjectMapperMetadataFactory(), $accessor))->map(new PassThroughTransformEventInput());

        $this->assertInstanceOf(PassThroughTransformEvent::class, $event);
        $this->assertSame('2026-12-24', $event->startsAt->format('Y-m-d'));
    }

    #[DataProvider('provideAccessor')]
    public function testConstructorIsNotCalledWhenAClassTransformChangesTheTargetItReceives(?PropertyAccessorInterface $accessor)
    {
        $order = (new ObjectMapper(new ReflectionObjectMapperMetadataFactory(), $accessor))->map(new PassThroughTransformPreparedOrderInput());

        $this->assertSame('Ana', $order->customer);
        $this->assertSame(5, $order->quantity);
    }

    #[DataProvider('provideAccessor')]
    public function testPrivateConstructorIsNotCalledWhenAClassTransformReturnsTheTargetAsIs(?PropertyAccessorInterface $accessor)
    {
        $invoice = (new ObjectMapper(new ReflectionObjectMapperMetadataFactory(), $accessor))->map(new PassThroughTransformInvoiceInput());

        $this->assertSame('INV-1', $invoice->number);
        $this->assertFalse($invoice->paid);
    }

    public function testMapStruct()
    {
        $a = new Source('a', 'b', 'c');
        $metadata = new MapStructMapperMetadataFactory(AToBMapper::class);
        $mapper = new ObjectMapper($metadata);
        $aToBMapper = new AToBMapper($mapper);
        $b = $aToBMapper->map($a);
        $this->assertInstanceOf(Target::class, $b);
        $this->assertSame($b->propertyD, 'a');
        $this->assertSame($b->propertyC, 'c');
    }

    public function testMultipleMapProperty()
    {
        $u = new User(email: 'hello@example.com', profile: new UserProfile(firstName: 'soyuka', lastName: 'arakusa'));
        $mapper = new ObjectMapper();
        $b = $mapper->map($u);
        $this->assertInstanceOf(TargetUser::class, $b);
        $this->assertSame($b->firstName, 'soyuka');
        $this->assertSame($b->lastName, 'arakusa');
    }

    public function testServiceLocator()
    {
        $a = new ServiceLocatorA();
        $a->foo = 'nok';

        $mapper = new ObjectMapper(
            conditionCallableLocator: $this->getServiceLocator([ConditionCallable::class => new ConditionCallable()]),
            transformCallableLocator: $this->getServiceLocator([TransformCallable::class => new TransformCallable()])
        );

        $b = $mapper->map($a);
        $this->assertSame($b->bar, 'notmapped');
        $this->assertInstanceOf(ServiceLocatorB::class, $b);

        $a->foo = 'ok';
        $b = $mapper->map($a);
        $this->assertInstanceOf(ServiceLocatorB::class, $b);
        $this->assertSame($b->bar, 'transformedok');
    }

    protected function getServiceLocator(array $factories): ContainerInterface
    {
        return new class($factories) implements ContainerInterface {
            public function __construct(private array $factories)
            {
            }

            public function has(string $id): bool
            {
                return isset($this->factories[$id]);
            }

            public function get(string $id): mixed
            {
                return $this->factories[$id];
            }
        };
    }

    public function testSourceOnly()
    {
        $a = new \stdClass();
        $a->name = 'test';
        $mapper = new ObjectMapper();
        $mapped = $mapper->map($a, SourceOnly::class);
        $this->assertInstanceOf(SourceOnly::class, $mapped);
        $this->assertSame('test', $mapped->mappedName);
    }

    public function testSourceOnlyWithMagicMethods()
    {
        $mapper = new ObjectMapper();
        $a = new class {
            public function __isset($key): bool
            {
                return 'name' === $key;
            }

            public function __get(string $key): string
            {
                return match ($key) {
                    'name' => 'test',
                    default => throw new \LogicException($key),
                };
            }
        };

        $mapped = $mapper->map($a, SourceOnly::class);
        $this->assertInstanceOf(SourceOnly::class, $mapped);
        $this->assertSame('test', $mapped->mappedName);
    }

    public function testTransformToWrongValueType()
    {
        $this->expectException(MappingTransformException::class);
        $this->expectExceptionMessage('Cannot map "stdClass" to a non-object target of type "string".');

        $u = new \stdClass();
        $u->foo = 'bar';

        $metadata = $this->createMock(ObjectMapperMetadataFactoryInterface::class);
        $metadata->expects($this->once())->method('create')->with($u)->willReturn([new Mapping(\stdClass::class, null, null, static fn () => 'str')]);
        $mapper = new ObjectMapper($metadata);
        $mapper->map($u);
    }

    public function testTransformToWrongObject()
    {
        $this->expectException(MappingException::class);
        $this->expectExceptionMessage(\sprintf('Expected the mapped object to be an instance of "%s" but got "stdClass".', ClassWithoutTarget::class));

        $u = new \stdClass();
        $u->foo = 'bar';

        $metadata = $this->createMock(ObjectMapperMetadataFactoryInterface::class);
        $metadata->expects($this->once())->method('create')->with($u)->willReturn([new Mapping(ClassWithoutTarget::class, null, null, static fn () => new \stdClass())]);
        $mapper = new ObjectMapper($metadata);
        $mapper->map($u);
    }

    public function testMapTargetToSource()
    {
        $a = new MapTargetToSourceA('str');
        $mapper = new ObjectMapper();
        $b = $mapper->map($a, MapTargetToSourceB::class);
        $this->assertInstanceOf(MapTargetToSourceB::class, $b);
        $this->assertSame('str', $b->target);
    }

    public function testMapTargetToSourceIsIgnoredWhenMappingFromTheSource()
    {
        $b = new MapTargetToSourceB('str');
        $mapper = new ObjectMapper();
        $c = $mapper->map($b, MapTargetToSourceC::class);
        $this->assertInstanceOf(MapTargetToSourceC::class, $c);
        $this->assertSame('str', $c->target);
    }

    public function testExplicitSourceTakesPrecedenceOverSameNamedProperty()
    {
        $mapper = new ObjectMapper();
        $target = $mapper->map(new ExplicitSource(), ExplicitSourceTarget::class);
        $this->assertSame('from-reasonText', $target->reason);
    }

    public function testExplicitSourceSupportsPropertyPath()
    {
        $mapper = new ObjectMapper(new ReflectionObjectMapperMetadataFactory(), PropertyAccess::createPropertyAccessor());
        $target = $mapper->map(new ExplicitSourceNestedSource(), ExplicitSourceNestedTarget::class);
        $this->assertSame('from-nested-description', $target->reason);
    }

    public function testMultipleTargetMapProperty()
    {
        $u = new MultipleTargetPropertyA();

        $mapper = new ObjectMapper();
        $b = $mapper->map($u, MultipleTargetPropertyB::class);
        $this->assertInstanceOf(MultipleTargetPropertyB::class, $b);
        $this->assertEquals('TEST', $b->foo);
        $c = $mapper->map($u, MultipleTargetPropertyC::class);
        $this->assertInstanceOf(MultipleTargetPropertyC::class, $c);
        $this->assertEquals('test', $c->bar);
        $this->assertEquals('donotmap', $c->foo);
        $this->assertEquals('foo', $c->doesNotExistInTargetB);
    }

    public function testDefaultValueStdClass()
    {
        $this->expectException(NoSuchPropertyException::class);
        $u = new \stdClass();
        $u->id = 'abc';
        $mapper = new ObjectMapper();
        $b = $mapper->map($u, TargetDto::class);
    }

    public function testDefaultValueStdClassWithPropertyInfo()
    {
        $u = new \stdClass();
        $u->id = 'abc';
        $mapper = new ObjectMapper(new ReflectionObjectMapperMetadataFactory(), PropertyAccess::createPropertyAccessorBuilder()->disableExceptionOnInvalidPropertyPath()->getPropertyAccessor());
        $b = $mapper->map($u, TargetDto::class);
        $this->assertInstanceOf(TargetDto::class, $b);
        $this->assertSame('abc', $b->id);
        $this->assertNull($b->optional);
    }

    #[DataProvider('objectMapperProvider')]
    public function testUpdateObjectWithConstructorPromotedProperties(ObjectMapperInterface $mapper)
    {
        $a = new PromotedConstructorSource(1, 'foo');
        $b = new PromotedConstructorTarget(1, 'bar');
        $v = $mapper->map($a, $b);
        $this->assertSame($v->name, 'foo');
    }

    #[DataProvider('objectMapperProvider')]
    public function testUpdateMappedObjectWithAdditionalConstructorPromotedProperties(ObjectMapperInterface $mapper)
    {
        $a = new PromotedConstructorWithMetadataSource(3, 'foo-will-get-updated');
        $b = new PromotedConstructorWithMetadataTarget('notOnSourceButRequired', 1, 'bar');

        $v = $mapper->map($a, $b);

        $this->assertSame($v->name, $a->name);
        $this->assertSame($v->number, $a->number);
    }

    /**
     * @return iterable<array{0: ObjectMapperInterface}>
     */
    public static function objectMapperProvider(): iterable
    {
        yield [new ObjectMapper()];
        yield [new ObjectMapper(new ReflectionObjectMapperMetadataFactory(), PropertyAccess::createPropertyAccessor())];
    }

    public function testMapInitializesLazyObject()
    {
        $lazy = new LazyFoo();
        $mapper = new ObjectMapper();
        $mapper->map($lazy, \stdClass::class);
        $this->assertTrue($lazy->isLazyObjectInitialized());
    }

    #[RequiresPhp('>=8.4.0')]
    public function testMapInitializesNativePhp84LazyObject()
    {
        $initialized = false;
        $initializer = static function () use (&$initialized) {
            $initialized = true;

            $p = new MyProxy();
            $p->name = 'test';

            return $p;
        };

        $r = new \ReflectionClass(MyProxy::class);
        $lazyObj = $r->newLazyProxy($initializer);
        $this->assertFalse($initialized);
        $mapper = new ObjectMapper();
        $d = $mapper->map($lazyObj, MyProxy::class);
        $this->assertSame('test', $d->name);
        $this->assertTrue($initialized);
    }

    public function testMapReadsClassMetadataOfTheProxiedClass()
    {
        if (!interface_exists(Proxy::class)) {
            $this->markTestSkipped('"doctrine/persistence" is not installed.');
        }

        $mapper = new ObjectMapper();

        $this->assertInstanceOf(CountryDto::class, $mapper->map(new CountryDoctrineProxy()));

        $address = $mapper->map(new ProxiedSourceAddress(new CountryDoctrineProxy()));

        $this->assertInstanceOf(ProxiedSourceAddressDto::class, $address);
        $this->assertInstanceOf(CountryDto::class, $address->country);
        $this->assertSame('France', $address->country->name);
    }

    public function testMapVirtualProxyToAnExplicitTarget()
    {
        $country = (new ObjectMapper())->map(new CountryVirtualProxy(), CountryDto::class);

        $this->assertSame('France', $country->name);
    }

    #[DataProvider('objectMapperProvider')]
    public function testMapVirtualProxyCopiesSameNameProperties(ObjectMapperInterface $mapper)
    {
        $country = $mapper->map(new VirtualProxySourceCountryProxy(), VirtualProxySourceCountryDto::class);

        $this->assertSame('France', $country->label);
        $this->assertSame('FR', $country->code);
        $this->assertSame('Europe', $country->region);
    }

    public function testMapDoesNotReadClassMetadataOfTheParentClass()
    {
        $this->expectException(MappingException::class);
        $this->expectExceptionMessage(\sprintf('Mapping target not found for source "%s".', CountrySubclass::class));

        (new ObjectMapper())->map(new CountrySubclass());
    }

    public function testDecorateObjectMapper()
    {
        $mapper = new ObjectMapper();
        $myMapper = new class($mapper) implements ObjectMapperInterface {
            public function __construct(private ObjectMapperInterface $mapper)
            {
                $this->mapper = $mapper->withObjectMapper($this);
            }

            public function map(object $source, object|string|null $target = null): object
            {
                $mapped = $this->mapper->map($source, $target);

                if ($source instanceof C) {
                    $mapped->baz = 'got decorated';
                }

                return $mapped;
            }
        };

        $d = new D(baz: 'foo', bat: 'bar');
        $c = new C(foo: 'foo', bar: 'bar');
        $myNewD = $myMapper->map($c);
        $this->assertSame('got decorated', $myNewD->baz);

        $a = new A();
        $a->foo = 'test';
        $a->transform = 'test';
        $a->baz = 'me';
        $a->notinb = 'test';
        $a->relation = $c;
        $a->relationNotMapped = $d;

        $b = $myMapper->map($a);
        $this->assertSame('got decorated', $b->relation->baz);
    }

    #[DataProvider('validPartialInputProvider')]
    public function testMapPartially(PartialInput $actual, FinalInput $expected)
    {
        $mapper = new ObjectMapper();
        $this->assertEquals($expected, $mapper->map($actual));
    }

    public static function validPartialInputProvider(): iterable
    {
        $p = new PartialInput();
        $p->uuid = '6a9eb6dd-c4dc-4746-bb99-f6bad716acb2';
        $p->website = 'https://updated.website.com';

        $f = new FinalInput();
        $f->uuid = $p->uuid;
        $f->website = $p->website;

        yield [$p, $f];

        $p = new PartialInput();
        $p->uuid = '6a9eb6dd-c4dc-4746-bb99-f6bad716acb2';
        $p->website = null;

        $f = new FinalInput();
        $f->uuid = $p->uuid;

        yield [$p, $f];

        $p = new PartialInput();
        $p->uuid = '6a9eb6dd-c4dc-4746-bb99-f6bad716acb2';
        $p->website = 'https://updated.website.com';
        $p->email = 'updated@email.com';

        $f = new FinalInput();
        $f->uuid = $p->uuid;
        $f->website = $p->website;
        $f->email = $p->email;

        yield [$p, $f];
    }

    public function testMapWithSourceTransform()
    {
        $source = new SourceEntity();
        $source->name = 'test';

        $mapper = new ObjectMapper();
        $target = $mapper->map($source, TargetTransformTargetDto::class);

        $this->assertInstanceOf(TargetTransformTargetDto::class, $target);
        $this->assertTrue($target->transformed);
        $this->assertSame('test', $target->name);
    }

    public function testTransformCollection()
    {
        $u = new TransformCollectionA();
        $u->foo = [new TransformCollectionC('a'), new TransformCollectionC('b')];
        $mapper = new ObjectMapper();

        $transformed = $mapper->map($u, TransformCollectionB::class);

        $this->assertEquals([new TransformCollectionD('a'), new TransformCollectionD('b')], $transformed->foo);
    }

    #[RequiresPhp('>=8.4.0')]
    public function testEmbedsAreLazyLoadedByDefault()
    {
        $mapper = new ObjectMapper();
        $source = new OrderSource();
        $source->id = 123;
        $source->user = new UserSource();
        $source->user->name = 'Test User';
        $target = $mapper->map($source, OrderTarget::class);
        $this->assertInstanceOf(OrderTarget::class, $target);
        $this->assertSame(123, $target->id);
        $this->assertInstanceOf(UserTarget::class, $target->user);
        $refl = new \ReflectionClass(UserTarget::class);
        $this->assertTrue($refl->isUninitializedLazyObject($target->user));
        $this->assertSame('Test User', $target->user->name);
        $this->assertFalse($refl->isUninitializedLazyObject($target->user));
    }

    public function testSkipLazyGhostWithClassTransform()
    {
        $service = new LoadedValueService();
        $service->load();

        $metadataFactory = new ReflectionObjectMapperMetadataFactory();
        $mapper = new ObjectMapper(
            metadataFactory: $metadataFactory,
            transformCallableLocator: $this->getServiceLocator([ServiceLoadedValueTransformer::class => new ServiceLoadedValueTransformer($service, $metadataFactory)])
        );

        $value = new ValueToMap();
        $value->relation = new ValueToMapRelation('test');

        $result = $mapper->map($value);
        if (\PHP_VERSION_ID >= 80400) {
            $refl = new \ReflectionClass($result->relation);
            $this->assertFalse($refl->isUninitializedLazyObject($result->relation));
        }

        $this->assertSame($result->relation, $service->get());
        $this->assertSame($result->relation->name, 'loaded');
    }

    public function testMapEmbeddedProperties()
    {
        $dto = new UserDto(
            userAddressZipcode: '12345',
            userAddressCity: 'Test City',
            name: 'John Doe'
        );

        $mapper = new ObjectMapper(new ReflectionObjectMapperMetadataFactory(), PropertyAccess::createPropertyAccessor());
        $user = $mapper->map($dto, UserEmbeddedMapping::class);

        $this->assertInstanceOf(UserEmbeddedMapping::class, $user);
        $this->assertSame('John Doe', $user->name);
        $this->assertInstanceOf(Address::class, $user->address);
        $this->assertSame('12345', $user->address->zipcode);
        $this->assertSame('Test City', $user->address->city);
    }

    public function testConditionalMapSource()
    {
        $dto = new ConditionalSourceMapUserDto(
            userAddressZipcode: '12345',
            userAddressCity: 'Test City',
            name: 'John Doe'
        );

        $mapper = new ObjectMapper(new ReflectionObjectMapperMetadataFactory(), PropertyAccess::createPropertyAccessor());
        $mappedUser = $mapper->map($dto, ConditionalSourceMapUser::class);
        $reverseMappedUserDTO = $mapper->map($mappedUser, $dto);

        $this->assertInstanceOf(ConditionalSourceMapUser::class, $mappedUser);
        $this->assertSame('John Doe', $mappedUser->name);

        $this->assertInstanceOf(ConditionalSourceMapAddress::class, $mappedUser->address);
        $this->assertSame('12345', $mappedUser->address->zipcode);
        $this->assertSame('Test City', $mappedUser->address->city);

        $this->assertInstanceOf(ConditionalSourceMapUserDto::class, $reverseMappedUserDTO);
        $this->assertSame('John Doe', $reverseMappedUserDTO->name);
        $this->assertSame('12345', $reverseMappedUserDTO->userAddressZipcode);
        $this->assertSame('Test City', $reverseMappedUserDTO->userAddressCity);
    }

    public function testBugReportLazyLoadingPromotedReadonlyProperty()
    {
        $source = new ReadOnlyPromotedPropertyA(
            b: new ReadOnlyPromotedPropertyB(
                var2: 'bar',
            ),
            var1: 'foo',
        );

        $mapper = new ObjectMapper();
        $out = $mapper->map($source);

        $this->assertInstanceOf(ReadOnlyPromotedPropertyAMapped::class, $out);
        $this->assertInstanceOf(ReadOnlyPromotedPropertyBMapped::class, $out->b);
        $this->assertSame('foo', $out->var1);
        $this->assertSame('bar', $out->b->var2);
    }

    #[DataProvider('provideAccessor')]
    public function testNonPublicSourcePropertyWithoutMagicGetIsIgnored(?PropertyAccessorInterface $accessor)
    {
        $mapper = new ObjectMapper(new ReflectionObjectMapperMetadataFactory(), $accessor);

        $view = $mapper->map(new Order());

        $this->assertInstanceOf(OrderView::class, $view);
        $this->assertSame('o1', $view->ref);
        $this->assertNull($view->auditTrail);
    }

    #[DataProvider('provideAccessor')]
    public function testNonPublicSourcePropertyExposedByMagicGetIsMapped(?PropertyAccessorInterface $accessor)
    {
        $mapper = new ObjectMapper(new ReflectionObjectMapperMetadataFactory(), $accessor);

        $view = $mapper->map(new MagicGetUser());

        $this->assertInstanceOf(MagicGetUserView::class, $view);
        $this->assertSame(1, $view->id);
        $this->assertSame('magic-value', $view->name);
    }

    public function testStaticSourcePropertyFallsBackToConstructorDefaultWithoutAPropertyAccessor()
    {
        $label = (new ObjectMapper(new ReflectionObjectMapperMetadataFactory()))->map(new StaticPropertyLabelInput());

        $this->assertInstanceOf(StaticPropertyLabel::class, $label);
        $this->assertSame('none', $label->prefix);
    }

    public function testStaticSourcePropertyIsIgnoredByAMappingOfTheTargetWithoutAPropertyAccessor()
    {
        $tag = (new ObjectMapper(new ReflectionObjectMapperMetadataFactory()))->map(new StaticPropertyTagInput(), StaticPropertyTag::class);

        $this->assertSame('none', $tag->name);
    }

    public function testStaticSourcePropertyExposedByMagicGetIsMappedWithoutAPropertyAccessor()
    {
        $label = (new ObjectMapper(new ReflectionObjectMapperMetadataFactory()))->map(new StaticPropertyMagicLabelInput());

        $this->assertSame('from-magic', $label->prefix);
    }

    public function testStaticTargetPropertyIsNotWrittenWithoutAPropertyAccessor()
    {
        $settings = (new ObjectMapper(new ReflectionObjectMapperMetadataFactory()))->map(new StaticPropertySettingsInput());

        $this->assertSame('app', $settings->name);
        $this->assertSame('v1', StaticPropertySettings::$version);
        $this->assertArrayNotHasKey('version', get_object_vars($settings));
    }

    #[DataProvider('provideAccessor')]
    public function testUninitializedSourcePropertyFallsBackToConstructorDefault(?PropertyAccessorInterface $accessor)
    {
        $mapper = new ObjectMapper(new ReflectionObjectMapperMetadataFactory(), $accessor);

        $view = $mapper->map(new Post());

        $this->assertInstanceOf(PostView::class, $view);
        $this->assertSame('hello', $view->title);
        $this->assertSame('none', $view->summary);
    }

    public static function provideAccessor(): iterable
    {
        yield 'with property accessor' => [PropertyAccess::createPropertyAccessor()];
        yield 'without property accessor' => [null];
    }

    public function testMissingSourcePropertiesAreIgnored()
    {
        $mapper = new ObjectMapper();
        $source = new class {
            public string $name = 'test';
        };
        $target = $mapper->map($source, new class {
            public string $name;
            public bool $withDefault = true;
            public string $withoutDefault;
        });

        $this->assertSame('test', $target->name);
        $this->assertTrue($target->withDefault);

        $this->assertFalse(
            (new \ReflectionProperty($target, 'withoutDefault'))->isInitialized($target),
            'Property without default value should remain uninitialized'
        );
    }

    public function testMultipleTargetsWithoutConditionThrowsExceptionWhenNoTargetProvided()
    {
        $this->expectException(MappingException::class);
        $this->expectExceptionMessage('Ambiguous mapping');

        $source = new MultipleTargetPropertyA();
        $mapper = new ObjectMapper();
        $mapper->map($source);
    }

    public function testClassMappingWithFalseConditionIsSkipped()
    {
        $target = (new ObjectMapper())->map(new FalseConditionSource());

        $this->assertInstanceOf(FalseConditionOtherTarget::class, $target);
        $this->assertSame('test', $target->name);
    }

    public function testClassMappingWithFalseConditionIsNotATarget()
    {
        $this->expectException(MappingException::class);
        $this->expectExceptionMessage(\sprintf('Mapping target not found for source "%s".', FalseConditionDisabledSource::class));

        (new ObjectMapper())->map(new FalseConditionDisabledSource());
    }

    public function testExplicitTargetIsNotMappedWithTheTransformOfAnotherTarget()
    {
        $mapper = new ObjectMapper();

        $target = $mapper->map(new MultipleTargetsWithTransformSource(), MultipleTargetsWithTransformPlainTarget::class);

        $this->assertInstanceOf(MultipleTargetsWithTransformPlainTarget::class, $target);
        $this->assertSame('test', $target->name);
        $this->assertSame('constructed', $target->label);
    }

    public function testExplicitTargetIsMappedWithTheTransformOfOneOfItsSubclasses()
    {
        $mapper = new ObjectMapper();

        $target = $mapper->map(new SubclassTargetWithTransformSource(), SubclassTargetWithTransformParentTarget::class);

        $this->assertInstanceOf(SubclassTargetWithTransformChildTarget::class, $target);
        $this->assertSame('test', $target->name);
    }

    public function testTargetIsNotMappedWithTheTransformOfAnotherSource()
    {
        $mapper = new ObjectMapper();

        $this->assertSame('api', $mapper->map(new MultipleSourcesWithTransformApiSource(), MultipleSourcesWithTransformTarget::class)->origin);
        $this->assertSame('api', $mapper->map(new MultipleSourcesWithTransformLegacyApiSource(), MultipleSourcesWithTransformTarget::class)->origin);
        $this->assertSame('form', $mapper->map(new MultipleSourcesWithTransformFormSource(), MultipleSourcesWithTransformTarget::class)->origin);
    }

    public function testTargetIsNotMappedWithTheTransformOfItsOwnMappingToAnotherClass()
    {
        $target = (new ObjectMapper())->map(new OutgoingTransformSource(), OutgoingTransformTarget::class);

        $this->assertInstanceOf(OutgoingTransformTarget::class, $target);
        $this->assertSame('test', $target->name);
        $this->assertSame('constructed', $target->label);
    }

    public function testNestedPropertyWithSeveralMapTargetsIsResolvedByItsDeclaredType()
    {
        $mapper = new ObjectMapper();

        $target = $mapper->map(new MultiTargetOuterSource(), MultiTargetOuterTarget::class);

        $this->assertInstanceOf(InnerTargetA::class, $target->inner);
        $this->assertSame('inner-value', $target->inner->value);
    }

    public function testNestedRenamedPropertyWithSeveralMapTargetsIsResolvedByItsDeclaredType()
    {
        $mapper = new ObjectMapper();

        $target = $mapper->map(new OuterSourceWithRenamedProperty());

        $this->assertInstanceOf(OuterTargetWithRenamedProperty::class, $target);
        $this->assertInstanceOf(InnerTargetA::class, $target->nested);
        $this->assertSame('inner-value', $target->nested->value);
    }

    public function testNestedPropertyWithSeveralMapTargetsThrowsWhenUntyped()
    {
        $mapper = new ObjectMapper();

        $this->expectException(MappingException::class);
        $this->expectExceptionMessage('Ambiguous mapping');

        $mapper->map(new MultiTargetOuterSource(), OuterTargetWithUntypedProperty::class);
    }

    public function testNestedPropertyWithSeveralMapTargetsThrowsWhenTypedWithAnInterfaceBothTargetsImplement()
    {
        $mapper = new ObjectMapper();

        $this->expectException(MappingException::class);
        $this->expectExceptionMessage('Ambiguous mapping');

        $mapper->map(new MultiTargetOuterSource(), OuterTargetWithInterfaceProperty::class);
    }

    public function testNestedPropertyWithSeveralMapTargetsIsLeftAloneWhenNoneMatchesItsDeclaredType()
    {
        $mapper = new ObjectMapper();

        $source = new MultiTargetOuterSource();
        $target = $mapper->map($source, OuterTargetWithInnerSourceProperty::class);

        $this->assertSame($source->inner, $target->inner);
    }

    public function testNestedPropertyWithASingleMapTargetIsLeftAloneWhenItDoesNotMatchItsDeclaredType()
    {
        $mapper = new ObjectMapper();

        $source = new PropertyTypeOuterSource();
        $target = $mapper->map($source, PropertyTypeOuterTarget::class);

        $this->assertSame($source->inner, $target->inner);
    }

    public function testNestedPropertyWithAClassTransformIsMappedWhenOnlyTheTransformMatchesItsDeclaredType()
    {
        $mapper = new ObjectMapper();

        $target = $mapper->map(new KennelSource(), KennelTarget::class);

        $this->assertInstanceOf(Dog::class, $target->pet);
        $this->assertSame('rex', $target->pet->name);
    }

    public function testNestedPropertyTypedWithSelfIsMappedToTheDeclaringClass()
    {
        $mapper = new ObjectMapper();

        $target = $mapper->map(new SelfTypedPropertySource('copy', new SelfTypedPropertySource('original')), SelfTypedPropertyTarget::class);

        $this->assertInstanceOf(SelfTypedPropertyTarget::class, $target->derivedFrom);
        $this->assertSame('original', $target->derivedFrom->name);
    }

    public function testNestedPropertyTypedWithParentIsMappedToTheParentClass()
    {
        $mapper = new ObjectMapper();

        $target = $mapper->map(new SelfTypedPropertyChildSource('child', new SelfTypedPropertyRelatedSource('related')), SelfTypedPropertyChildTarget::class);

        $this->assertInstanceOf(SelfTypedPropertyParentTarget::class, $target->related);
        $this->assertSame('related', $target->related->name);
    }

    public function testInheritedNestedPropertyTypedWithSelfIsMappedToTheDeclaringClass()
    {
        $mapper = new ObjectMapper();

        $target = $mapper->map(new SelfTypedPropertyChildSource('child', null, new SelfTypedPropertyRelatedSource('original')), SelfTypedPropertyChildTarget::class);

        $this->assertInstanceOf(SelfTypedPropertyParentTarget::class, $target->derivedFrom);
        $this->assertSame('original', $target->derivedFrom->name);
    }

    public function testNestedPropertyTypedWithParentInAClassWithoutParentIsWrittenAsIs()
    {
        $mapper = new ObjectMapper();

        $this->expectException(\TypeError::class);
        $this->expectExceptionMessage('of type ?parent');

        $mapper->map(new SelfTypedPropertyChildSource('child', new SelfTypedPropertyRelatedSource('related')), SelfTypedPropertyParentlessTarget::class);
    }

    #[DataProvider('provideSourcesOfANestedConstructorArgumentTypedWithItsOwnClass')]
    public function testNestedConstructorArgumentIsLeftAloneWhenItsParameterIsTypedWithItsOwnClass(object $source, string $targetClass, ?PropertyAccessorInterface $accessor)
    {
        $shipment = (new ObjectMapper(new ReflectionObjectMapperMetadataFactory(), $accessor))->map($source, $targetClass);

        $this->assertSame('PARIS', $shipment->address->city);
    }

    public static function provideSourcesOfANestedConstructorArgumentTypedWithItsOwnClass(): iterable
    {
        yield 'declared property' => [new ConstructorParameterTypeShipmentInput(), ConstructorParameterTypeShipment::class, null];
        yield 'declared property, with a property accessor' => [new ConstructorParameterTypeShipmentInput(), ConstructorParameterTypeShipment::class, PropertyAccess::createPropertyAccessor()];
        yield 'explicit mapping' => [new ConstructorParameterTypeShipmentRenamedInput(), ConstructorParameterTypeShipment::class, null];
        yield 'metadata read from the target' => [new ConstructorParameterTypeShipmentPlainInput(), ConstructorParameterTypeShipment::class, null];
        yield 'untyped property' => [new ConstructorParameterTypeShipmentInput(), ConstructorParameterTypeShipmentWithUntypedAddress::class, null];
    }

    public function testNestedConstructorArgumentWithoutASameNamePropertyIsLeftAloneWhenItsParameterIsTypedWithItsOwnClass()
    {
        $delivery = (new ObjectMapper())->map(new ConstructorParameterTypeDeliveryInput());

        $this->assertSame('PARIS', $delivery->destination->city);
    }

    public function testNestedConstructorArgumentIsOnlyMappedToATargetThatFitsBothItsParameterAndItsProperty()
    {
        $pin = (new ObjectMapper())->map(new ConstructorParameterTypePinInput());

        $this->assertInstanceOf(ConstructorParameterTypeCoordinatesInput::class, $pin->coordinates);
    }

    public function testNestedConstructorArgumentReadFromAGetterIsMappedToItsParameterType()
    {
        $parcel = (new ObjectMapper(new ReflectionObjectMapperMetadataFactory(), PropertyAccess::createPropertyAccessor()))->map(new ConstructorParameterTypeParcelInput());

        $this->assertInstanceOf(ConstructorParameterTypeAddress::class, $parcel->address);
        $this->assertSame('Paris', $parcel->address->city);
    }

    #[DataProvider('provideGetterSourcesOfANestedConstructorArgumentThatFitsItsDeclaredTypes')]
    public function testNestedConstructorArgumentReadFromAGetterIsPassedAsIsWhenItFitsItsDeclaredTypes(object $source, string $targetClass, string $expectedClass)
    {
        $target = (new ObjectMapper(new ReflectionObjectMapperMetadataFactory(), PropertyAccess::createPropertyAccessor()))->map($source, $targetClass);

        $this->assertInstanceOf($expectedClass, $target->address);
    }

    public static function provideGetterSourcesOfANestedConstructorArgumentThatFitsItsDeclaredTypes(): iterable
    {
        yield 'untyped, one target' => [new ConstructorParameterTypeParcelInput(), ConstructorParameterTypeUntypedParcel::class, ConstructorParameterTypeAddressInput::class];
        yield 'untyped, two targets' => [new #[Map(target: ConstructorParameterTypeUntypedParcel::class)] class {
            public function getAddress(): InnerSource
            {
                return new InnerSource();
            }
        }, ConstructorParameterTypeUntypedParcel::class, InnerSource::class];
        yield 'interface implemented by the value' => [new #[Map(target: ConstructorParameterTypeLocatableParcel::class)] class {
            public function getAddress(): ConstructorParameterTypeCoordinatesInput
            {
                return new ConstructorParameterTypeCoordinatesInput();
            }
        }, ConstructorParameterTypeLocatableParcel::class, ConstructorParameterTypeCoordinatesInput::class];
    }

    public function testNestedConstructorArgumentReadFromAGetterIgnoresTheTransformOfAPropertyOfAnotherType()
    {
        $shipment = (new ObjectMapper(new ReflectionObjectMapperMetadataFactory(), PropertyAccess::createPropertyAccessor()))->map(new ConstructorParameterTypeParcelInput(), ConstructorParameterTypeShipmentWithAddressTransform::class);

        $this->assertSame('PARIS', $shipment->address->city);
    }

    public function testExplicitMappingTakesPriorityOverImplicitSameNameProperty()
    {
        $mapper = new ObjectMapper();

        $target = $mapper->map(new ExplicitTargetPrioritySource());
        $this->assertSame('from-customerEmail', $target->email);
    }

    public function testExplicitMappingTakesPriorityRegardlessOfDeclarationOrder()
    {
        $mapper = new ObjectMapper();

        $target = $mapper->map(new ExplicitTargetPriorityReversedSource());
        $this->assertSame('from-customerEmail', $target->email);
    }

    public function testSkippedConditionalMappingKeepsImplicitValue()
    {
        $mapper = new ObjectMapper();

        $target = $mapper->map(new ExplicitTargetPriorityConditionalSource());
        $this->assertSame('from-email', $target->email);
    }

    public function testExplicitMappingTakesPriorityOverInheritedImplicitProperty()
    {
        $mapper = new ObjectMapper();

        $target = $mapper->map(new ExplicitTargetPriorityChildSource());

        $this->assertSame('from-customerEmail', $target->email);
    }

    #[DataProvider('providePropertiesWithMappingsAndTheOptionalConstructorArgumentOfTheirName')]
    public function testPropertyWithMappingsDoesNotProvideTheOptionalConstructorArgumentOfItsName(object $source, string $targetClass)
    {
        $mapper = new ObjectMapper();

        $target = $mapper->map($source, $targetClass);
        $this->assertSame('default', $target->secret);
    }

    public static function providePropertiesWithMappingsAndTheOptionalConstructorArgumentOfTheirName(): iterable
    {
        yield 'source property mapped to another name' => [new RenamedConstructorArgumentSource(), RenamedConstructorArgumentOptionalArgumentsTarget::class];
        yield 'target property mapped from another name' => [new RenamedConstructorArgumentSourceWithoutMetadata(), RenamedConstructorArgumentMappedFromAnotherPropertyTarget::class];
    }

    public function testPropertyWithMappingsStillProvidesTheRequiredConstructorArgumentOfItsName()
    {
        $mapper = new ObjectMapper();

        $target = $mapper->map(new RenamedConstructorArgumentSource(), RenamedConstructorArgumentRequiredArgumentsTarget::class);
        $this->assertSame('source', $target->alias);
        $this->assertSame('source', $target->secret);
    }

    #[DataProvider('provideTargetsWithASkippedSecondMapOfAPromotedProperty')]
    public function testSkippedMapKeepsTheValueOfAnEarlierMapOfAPromotedProperty(string $targetClass)
    {
        $mapper = new ObjectMapper();

        $target = $mapper->map(new SkippedPromotedMapSource(), $targetClass);
        $this->assertSame('one', $target->value);
    }

    public static function provideTargetsWithASkippedSecondMapOfAPromotedProperty(): iterable
    {
        yield 'if false' => [SkippedPromotedMapMappedThenSkippedTarget::class];
        yield 'failing condition' => [SkippedPromotedMapMappedThenRejectedTarget::class];
    }

    public function testSkippedMapOfAPromotedPropertyFallsBackToTheConstructorDefault()
    {
        $mapper = new ObjectMapper();

        $target = $mapper->map(new SkippedPromotedMapSource(), SkippedPromotedMapSkippedTarget::class);
        $this->assertSame('default', $target->one);
    }

    #[DataProvider('provideSkippedMapsFollowedByAnotherMapOfAReadonlyPromotedProperty')]
    public function testSkippedMapKeepsTheValueOfALaterMapOfAReadonlyPromotedProperty(object $source, string $targetClass)
    {
        $mapper = new ObjectMapper();

        $target = $mapper->map($source, $targetClass);
        $this->assertSame('one', $target->value);
    }

    public static function provideSkippedMapsFollowedByAnotherMapOfAReadonlyPromotedProperty(): iterable
    {
        yield 'if false' => [new SkippedPromotedMapSource(), SkippedPromotedMapSkippedThenMappedReadonlyTarget::class];
        yield 'failing condition' => [new SkippedPromotedMapSource(), SkippedPromotedMapRejectedThenMappedReadonlyTarget::class];
        yield 'same-name property' => [new SkippedPromotedMapSkippedThenSameNameSource(), SkippedPromotedMapReadonlyTarget::class];
    }

    public function testConditionalMappingAppliedToConstructorArguments()
    {
        $mapper = new ObjectMapper();

        $sourceWithNull = new InputSource();
        $targetWithNull = $mapper->map($sourceWithNull);
        $this->assertFalse((new \ReflectionProperty($targetWithNull, 'name'))->isInitialized($targetWithNull));

        $sourceWithValue = new InputSource();
        $sourceWithValue->name = 'test';
        $targetWithValue = $mapper->map($sourceWithValue);
        $this->assertSame('test', $targetWithValue->name);
    }

    #[DataProvider('objectMapperProvider')]
    public function testTargetClassConditionAppliedToConstructorArguments(ObjectMapperInterface $mapper)
    {
        $this->assertSame('default', $mapper->map(new TargetClassConstructorArgumentSource(), TargetClassConstructorArgumentGuardedTarget::class)->value);
        $this->assertSame('source', $mapper->map(new TargetClassConstructorArgumentSource(), TargetClassConstructorArgumentAllowedTarget::class)->value);
    }

    #[DataProvider('objectMapperProvider')]
    public function testTargetClassConditionKeepsTheConstructorArgumentOfAnotherMapping(ObjectMapperInterface $mapper)
    {
        $this->assertSame('source', $mapper->map(new TargetClassConstructorArgumentPerTargetSource(), TargetClassConstructorArgumentAllowedTarget::class)->value);
        $this->assertSame('SOURCE', $mapper->map(new TargetClassConstructorArgumentPerTargetSource(), TargetClassConstructorArgumentGuardedTarget::class)->value);
    }

    public function testNestedMappingWithClassTransform()
    {
        $target = (new ObjectMapper())->map(new ParentSource());

        $this->assertInstanceOf(ParentTarget::class, $target);
        $this->assertTrue($target->transformed);
        $this->assertInstanceOf(ChildWithClassTransformTarget::class, $target->childWithClassTransformer);
        $this->assertSame('ChildWithClassTransformSource', $target->childWithClassTransformer->name);
        $this->assertTrue($target->childWithClassTransformer->classTransformed);
    }

    public function testNestedMappingWithPropertyTransform()
    {
        $target = (new ObjectMapper())->map(new ParentSource());

        $this->assertInstanceOf(ChildWithoutClassTransformerTarget::class, $target->childWithoutClassTransformer);
        $this->assertSame('child', $target->childWithoutClassTransformer->name);
        $this->assertTrue($target->childWithoutClassTransformer->propertyTransformed);
    }

    public function testNestedMappingWithBothPropertyAndClassTransforms()
    {
        $target = (new ObjectMapper())->map(new ParentSource());

        $this->assertInstanceOf(ChildWithClassTransformTarget::class, $target->childWithBothTransformers);
        $this->assertSame('both', $target->childWithBothTransformers->name);
        $this->assertTrue($target->childWithBothTransformers->classTransformed);
    }

    public function testMapsPrivatePropertyFromParentClassWithPropertyAccessor()
    {
        $mapper = new ObjectMapper(propertyAccessor: PropertyAccess::createPropertyAccessor());

        $source = new ChildEntity(id: 42, name: 'Test');
        $target = $mapper->map($source);

        $this->assertInstanceOf(ChildEntityDto::class, $target);
        $this->assertSame(42, $target->id);
        $this->assertSame('Test', $target->name);
    }

    public function testPrivatePropertyFromParentClassIsIgnoredWithoutPropertyAccessor()
    {
        $mapper = new ObjectMapper();

        $source = new ChildEntity(id: 42, name: 'Test');
        $target = $mapper->map($source);

        $this->assertInstanceOf(ChildEntityDto::class, $target);
        // without a property accessor, getId() is not discoverable and a non-public property is only readable through magic __get()
        $this->assertNull($target->id);
        $this->assertSame('Test', $target->name);
    }

    public function testRedeclaredPrivateParentPropertyResolvesToChildVersion()
    {
        $mapper = new ObjectMapper();

        $source = new RedeclaredChildEntity(tag: 'overridden');
        $target = $mapper->map($source);

        $this->assertInstanceOf(RedeclaredChildEntityDto::class, $target);
        $this->assertSame('overridden', $target->tag);
    }

    public function testMapsPrivateParentPropertyToConstructorlessTarget()
    {
        $mapper = new ObjectMapper(propertyAccessor: PropertyAccess::createPropertyAccessor());

        $source = new ChildEntity(id: 42, name: 'Test');
        $target = $mapper->map($source, ConstructorlessChildEntityDto::class);

        // the target has no constructor, so the value cannot come through the constructor-arguments path:
        // the private parent $id is mapped only because it is now discovered as a source property
        $this->assertSame(42, $target->id);
        $this->assertSame('Test', $target->name);
    }

    public function testMappedPrivateParentPropertyWithoutAccessorIsSkippedWithoutWarning()
    {
        $mapper = new ObjectMapper();

        $source = new MappedChildEntity(name: 'Test');
        $target = $mapper->map($source);

        // the parent's private property carries a #[Map] but is unreadable without an accessor or magic __get(),
        // so it is skipped rather than read (which would emit an "Undefined property" warning)
        $this->assertInstanceOf(MappedChildEntityDto::class, $target);
        $this->assertSame('Test', $target->name);
        $this->assertNull($target->secret);
    }

    public function testMapsToPrivatePropertyOfParentClassWithPropertyAccessor()
    {
        $mapper = new ObjectMapper(new ReflectionObjectMapperMetadataFactory(), PropertyAccess::createPropertyAccessor());

        $this->assertSame('inactive', $mapper->map(new StatusSource(), SetterChildEntity::class)->getStatus());
        $this->assertSame('inactive', $mapper->map(new MappedStatusSource())->getStatus());
    }

    public function testPrivatePropertyOfParentClassIsNotWrittenWithoutPropertyAccessor()
    {
        $target = (new ObjectMapper())->map(new StatusSource(), SetterChildEntity::class);

        $this->assertSame('default', $target->getStatus());
        $this->assertFalse(property_exists($target, 'status'));
    }

    public function testMapsNestedObjectToPrivatePromotedPropertyOfParentConstructor()
    {
        $target = (new ObjectMapper())->map(new PromotedEntitySource(new ChildEntity(42, 'Test')), PromotedChildEntity::class);

        $this->assertInstanceOf(ChildEntityDto::class, $target->getEntity());
        $this->assertSame('Test', $target->getEntity()->name);
    }

    public function testTransformReceivesMappedSourceValueWithNonThrowingPropertyAccessor()
    {
        $mapper = new ObjectMapper(propertyAccessor: PropertyAccess::createPropertyAccessorBuilder()->disableExceptionOnInvalidPropertyPath()->getPropertyAccessor());

        $target = $mapper->map(new TransformSourcePropertySource(), TransformSourcePropertyTarget::class);

        // a non-throwing property accessor must not make the unrelated target property name look readable on the
        // source, otherwise the #[Map(source: ...)] property is read as null and the transform receives null
        $this->assertInstanceOf(TransformSourcePropertyTarget::class, $target);
        $this->assertSame('ABC', $target->targetProperty);
    }

    public function testNestedTargetIsConstructed()
    {
        $mapper = new ObjectMapper();
        $mapped = $mapper->map(new Outer(new Inner('bar')));

        $this->assertInstanceOf(InnerMapped::class, $mapped->inner);
        $this->assertSame('bar', $mapped->inner->name);
        // computed by the constructor, so it can only be set if the constructor ran
        $this->assertSame('slug-of-bar', $mapped->inner->slug);
    }

    public function testNestedTargetIsConstructedWithDecoratedMapper()
    {
        $mapper = new class(new ObjectMapper()) implements ObjectMapperInterface {
            public function __construct(private ObjectMapperInterface $mapper)
            {
                $this->mapper = $mapper->withObjectMapper($this);
            }

            public function map(object $source, object|string|null $target = null): object
            {
                return $this->mapper->map($source, $target);
            }
        };

        $mapped = $mapper->map(new Outer(new Inner('bar')));

        $this->assertInstanceOf(InnerMapped::class, $mapped->inner);
        $this->assertSame('bar', $mapped->inner->name);
        $this->assertSame('slug-of-bar', $mapped->inner->slug);
    }

    public function testSameNameTargetPropertyMappingIsHonoredWhenSourceCarriesMetadata()
    {
        // Lead carries a class-level #[Map] to an unrelated view, so ObjectMapper reads metadata from
        // the source side. The #[Map(transform)] declared on LeadDto::$type must still be applied to the
        // same-name copy; otherwise the raw Type reaches the typed constructor argument and throws.
        $dto = (new ObjectMapper())->map(new SourceCarriesMetadataLead(), SourceCarriesMetadataLeadDto::class);

        $this->assertInstanceOf(SourceCarriesMetadataTypeDto::class, $dto->type);
        $this->assertSame(7, $dto->type->id);
        $this->assertSame('moving', $dto->type->name);
    }

    public function testDirectionlessTargetTransformIsNotAppliedToTheSameNameCopy()
    {
        $product = (new ObjectMapper())->map(new DirectionlessTransformProductInput(), DirectionlessTransformProduct::class);

        $this->assertSame('sf-1', $product->reference);
    }

    public function testDirectionlessTransformIsAppliedWhenItsOwnClassIsTheSource()
    {
        $input = (new ObjectMapper())->map(new DirectionlessTransformProduct(), DirectionlessTransformProductInput::class);

        $this->assertSame('SF-1', $input->reference);
    }

    public function testTargetPropertyMapThatRenamesThePropertyDoesNotDropTheValueMappedToIt()
    {
        $mapper = new ObjectMapper();

        $target = $mapper->map(new OutgoingRenameSource(), OutgoingRenameTarget::class);

        $this->assertSame('john', $target->firstName);
        $this->assertSame('john', $mapper->map($target)->name);
    }

    public function testPropertyMetadataDoesNotLeakIntoAClassWhoseNameStartsWithTheSameClass()
    {
        $mapper = new ObjectMapper();

        $this->assertSame('foo', $mapper->map(new CacheKeyCollisionFoo(), CacheKeyCollisionTarget::class)->name);
        $this->assertSame('foobar', $mapper->map(new CacheKeyCollisionFoobar())->name);
    }

    #[DataProvider('provideAccessor')]
    public function testReadonlyTargetPropertiesAreSkipped(?PropertyAccessorInterface $accessor)
    {
        $mapper = new ObjectMapper(new ReflectionObjectMapperMetadataFactory(), $accessor);
        $source = (object) ['uninitialized' => 'source', 'initialized' => 'source', 'name' => 'source'];

        $target = $mapper->map($source, ReadonlyPropertyTarget::class);

        $this->assertFalse((new \ReflectionProperty($target, 'uninitialized'))->isInitialized($target));
        $this->assertSame('target', $target->initialized);
        $this->assertSame('source', $target->name);

        $target = $mapper->map($source, new ReadonlyPropertyTarget());

        $this->assertSame('target', $target->initialized);
        $this->assertSame('source', $target->name);
    }

    #[RequiresPhp('>=8.4.0')]
    public function testSetVisibilityOfTargetPropertiesIsHonored()
    {
        $source = (object) ['privateSet' => 'source', 'protectedSet' => 'source', 'uninitialized' => 'source', 'initialized' => 'source', 'virtual' => 'source'];

        $target = (new ObjectMapper())->map($source, AsymmetricVisibilityTarget::class);

        $this->assertSame('target', $target->privateSet);
        $this->assertSame('target', $target->protectedSet);
        $this->assertSame('source', $target->uninitialized);
        $this->assertSame('target', $target->initialized);
        $this->assertSame('target', $target->virtual);
    }

    #[RequiresPhp('>=8.4.0')]
    public function testWriteOnlyVirtualSourcePropertyIsSkippedWithoutPropertyAccessor()
    {
        $mapper = new ObjectMapper();

        $this->assertSame('none', $mapper->map(new WriteOnlyVirtualPropertySource())->nickname);
        $this->assertSame('none', $mapper->map(new WriteOnlyVirtualPropertySource(), WriteOnlyVirtualPropertyConstructorTarget::class)->nickname);
    }

    #[RequiresPhp('>=8.4.0')]
    public function testNestedTargetExtendingAnInternalClassIsMappedEagerly()
    {
        $target = (new ObjectMapper())->map(new NestedLazyGhostParentSource());

        $this->assertInstanceOf(NestedLazyGhostArrayObjectTarget::class, $target->arrayObject);
        $this->assertSame('array object', $target->arrayObject->name);
        $this->assertTrue((new \ReflectionClass(NestedLazyGhostStdClassTarget::class))->isUninitializedLazyObject($target->stdClass));
        $this->assertSame('std class', $target->stdClass->name);
    }

    public function testNestedObjectReferencedTwiceIsMappedOnce()
    {
        $source = new MemberSource('Ann');
        $source->mainTeam = $source->otherTeam = new TeamSource('Admins');

        $member = (new ObjectMapper())->map($source);

        $this->assertSame($member->mainTeam, $member->otherTeam);
        $this->assertSame('Admins', $member->mainTeam->name);
    }

    public function testNestedObjectIsNotReusedForAPropertyOfAnotherClass()
    {
        $source = new class {
            public InnerSource $a;
            public InnerSource $b;
        };
        $source->a = $source->b = new InnerSource();

        $target = new class {
            public InnerTargetA $a;
            public InnerTargetB $b;
        };

        $mapped = (new ObjectMapper())->map($source, $target);

        $this->assertSame('inner-value', $mapped->a->value);
        $this->assertSame('inner-value', $mapped->b->value);
    }

    public function testSelfReferenceIsNotReusedForADifferentTarget()
    {
        $source = new RecursionCacheSelfSource();
        $source->self = $source;

        $mapped = (new ObjectMapper())->map($source, RecursionCacheSelfTarget::class);

        $this->assertInstanceOf(RecursionCacheSelfSummaryTarget::class, $mapped->self);
        $this->assertSame(1, $mapped->self->id);
    }

    public function testTransformMappingAnAlreadyMappedObjectToAnotherClassGetsANewObject()
    {
        $source = new class {
            public InnerSource $a;
            #[Map(transform: new MapToInnerTargetB())]
            public InnerSource $b;
        };
        $source->a = $source->b = new InnerSource();

        $target = new class {
            public InnerTargetA $a;
            public InnerTargetB $b;
        };

        $mapped = (new ObjectMapper())->map($source, $target);

        $this->assertSame('inner-value', $mapped->a->value);
        $this->assertSame('inner-value', $mapped->b->value);
    }

    public function testCollectionReusesTheObjectsThatAreAlreadyMapped()
    {
        $source = new MemberSource('Ann');
        $source->mainTeam = new TeamSource('Admins');
        $source->teams = [$source->mainTeam, new TeamSource('Admins'), $source->mainTeam];

        $member = (new ObjectMapper())->map($source);

        $this->assertSame($member->mainTeam, $member->teams[0]);
        $this->assertSame($member->mainTeam, $member->teams[2]);
        $this->assertNotSame($member->mainTeam, $member->teams[1]);
        $this->assertSame('Admins', $member->teams[1]->name);
    }

    public function testCollectionsCanReferenceEachOther()
    {
        $ann = new MemberSource('Ann');
        $bob = new MemberSource('Bob');
        $ann->teams = $bob->teams = [$team = new TeamSource('Admins')];
        $team->members = [$ann, $bob];

        $member = (new ObjectMapper())->map($ann);

        $this->assertSame('Admins', $member->teams[0]->name);
        $this->assertSame($member, $member->teams[0]->members[0]);
        $this->assertSame('Bob', $member->teams[0]->members[1]->name);
        $this->assertSame($member->teams[0], $member->teams[0]->members[1]->teams[0]);
    }

    public function testMappingTheSameSourceTwiceReturnsDifferentObjects()
    {
        $mapper = new ObjectMapper();
        $source = new MemberSource('Ann');

        $this->assertNotSame($mapper->map($source), $mapper->map($source));
    }
}
