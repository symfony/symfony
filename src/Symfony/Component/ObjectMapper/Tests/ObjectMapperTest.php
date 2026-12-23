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
use PHPUnit\Framework\Attributes\RunInSeparateProcess;
use PHPUnit\Framework\TestCase;
use Psr\Container\ContainerInterface;
use Symfony\Bridge\PhpUnit\ClassExistsMock;
use Symfony\Component\ObjectMapper\Attribute\Map;
use Symfony\Component\ObjectMapper\Condition\ClassRule;
use Symfony\Component\ObjectMapper\Condition\ClassRuleList;
use Symfony\Component\ObjectMapper\Exception\InvalidArgumentException;
use Symfony\Component\ObjectMapper\Exception\LogicException;
use Symfony\Component\ObjectMapper\Exception\MappingException;
use Symfony\Component\ObjectMapper\Exception\MappingTransformException;
use Symfony\Component\ObjectMapper\Exception\NoSuchCallableException;
use Symfony\Component\ObjectMapper\Exception\NoSuchPropertyException;
use Symfony\Component\ObjectMapper\Metadata\Mapping;
use Symfony\Component\ObjectMapper\Metadata\ObjectMapperMetadataFactoryInterface;
use Symfony\Component\ObjectMapper\Metadata\ReflectionObjectMapperMetadataFactory;
use Symfony\Component\ObjectMapper\Metadata\ReverseClassObjectMapperMetadataFactory;
use Symfony\Component\ObjectMapper\ObjectMapper;
use Symfony\Component\ObjectMapper\ObjectMapperInterface;
use Symfony\Component\ObjectMapper\Tests\Fixtures\A;
use Symfony\Component\ObjectMapper\Tests\Fixtures\AbstractTarget\AmbiguousVehicleSource;
use Symfony\Component\ObjectMapper\Tests\Fixtures\AbstractTarget\Car;
use Symfony\Component\ObjectMapper\Tests\Fixtures\AbstractTarget\CarFromRecord;
use Symfony\Component\ObjectMapper\Tests\Fixtures\AbstractTarget\Drivable;
use Symfony\Component\ObjectMapper\Tests\Fixtures\AbstractTarget\ElectricTruckRecord;
use Symfony\Component\ObjectMapper\Tests\Fixtures\AbstractTarget\FleetVehicleSource;
use Symfony\Component\ObjectMapper\Tests\Fixtures\AbstractTarget\LabeledTruckFromRecord;
use Symfony\Component\ObjectMapper\Tests\Fixtures\AbstractTarget\LorryFromRecord;
use Symfony\Component\ObjectMapper\Tests\Fixtures\AbstractTarget\NamedTruckFromRecord;
use Symfony\Component\ObjectMapper\Tests\Fixtures\AbstractTarget\Truck;
use Symfony\Component\ObjectMapper\Tests\Fixtures\AbstractTarget\TruckFromRecord;
use Symfony\Component\ObjectMapper\Tests\Fixtures\AbstractTarget\TruckRecord;
use Symfony\Component\ObjectMapper\Tests\Fixtures\AbstractTarget\UnmappedVehicleSource;
use Symfony\Component\ObjectMapper\Tests\Fixtures\AbstractTarget\Vehicle;
use Symfony\Component\ObjectMapper\Tests\Fixtures\AbstractTarget\VehicleRecord;
use Symfony\Component\ObjectMapper\Tests\Fixtures\AbstractTarget\VehicleSource;
use Symfony\Component\ObjectMapper\Tests\Fixtures\AbstractTarget\VehicleSummary;
use Symfony\Component\ObjectMapper\Tests\Fixtures\B;
use Symfony\Component\ObjectMapper\Tests\Fixtures\Bundle\NestedEntity;
use Symfony\Component\ObjectMapper\Tests\Fixtures\Bundle\NestedEntityResource;
use Symfony\Component\ObjectMapper\Tests\Fixtures\Bundle\ParentEntity;
use Symfony\Component\ObjectMapper\Tests\Fixtures\Bundle\ParentEntityResource;
use Symfony\Component\ObjectMapper\Tests\Fixtures\C;
use Symfony\Component\ObjectMapper\Tests\Fixtures\CacheKeyCollision\Foo as CacheKeyCollisionFoo;
use Symfony\Component\ObjectMapper\Tests\Fixtures\CacheKeyCollision\Foobar as CacheKeyCollisionFoobar;
use Symfony\Component\ObjectMapper\Tests\Fixtures\CacheKeyCollision\Target as CacheKeyCollisionTarget;
use Symfony\Component\ObjectMapper\Tests\Fixtures\ClassMap\Amount;
use Symfony\Component\ObjectMapper\Tests\Fixtures\ClassMap\Article;
use Symfony\Component\ObjectMapper\Tests\Fixtures\ClassMap\ArticleTeaser;
use Symfony\Component\ObjectMapper\Tests\Fixtures\ClassMap\ArticleView;
use Symfony\Component\ObjectMapper\Tests\Fixtures\ClassMap\Author;
use Symfony\Component\ObjectMapper\Tests\Fixtures\ClassMap\AuthorView;
use Symfony\Component\ObjectMapper\Tests\Fixtures\ClassMap\AutoNestedFlatTarget;
use Symfony\Component\ObjectMapper\Tests\Fixtures\ClassMap\AutoNestedInnerSource;
use Symfony\Component\ObjectMapper\Tests\Fixtures\ClassMap\AutoNestedOtherTarget;
use Symfony\Component\ObjectMapper\Tests\Fixtures\ClassMap\AutoNestedOuterSource;
use Symfony\Component\ObjectMapper\Tests\Fixtures\ClassMap\BankAccount;
use Symfony\Component\ObjectMapper\Tests\Fixtures\ClassMap\BankAccountInput;
use Symfony\Component\ObjectMapper\Tests\Fixtures\ClassMap\BankAccountView;
use Symfony\Component\ObjectMapper\Tests\Fixtures\ClassMap\BasePaymentView;
use Symfony\Component\ObjectMapper\Tests\Fixtures\ClassMap\Cost;
use Symfony\Component\ObjectMapper\Tests\Fixtures\ClassMap\CostRequestView;
use Symfony\Component\ObjectMapper\Tests\Fixtures\ClassMap\CostRequestWithSourceAndAutoMappedView;
use Symfony\Component\ObjectMapper\Tests\Fixtures\ClassMap\CostRequestWithSourceView;
use Symfony\Component\ObjectMapper\Tests\Fixtures\ClassMap\Event;
use Symfony\Component\ObjectMapper\Tests\Fixtures\ClassMap\EventView;
use Symfony\Component\ObjectMapper\Tests\Fixtures\ClassMap\EventWithSourceView;
use Symfony\Component\ObjectMapper\Tests\Fixtures\ClassMap\ExtensibleTargetChild;
use Symfony\Component\ObjectMapper\Tests\Fixtures\ClassMap\ExtensibleTargetParent;
use Symfony\Component\ObjectMapper\Tests\Fixtures\ClassMap\Invoice;
use Symfony\Component\ObjectMapper\Tests\Fixtures\ClassMap\InvoiceView;
use Symfony\Component\ObjectMapper\Tests\Fixtures\ClassMap\Parcel;
use Symfony\Component\ObjectMapper\Tests\Fixtures\ClassMap\ParcelSummary;
use Symfony\Component\ObjectMapper\Tests\Fixtures\ClassMap\ParcelView;
use Symfony\Component\ObjectMapper\Tests\Fixtures\ClassMap\Payment;
use Symfony\Component\ObjectMapper\Tests\Fixtures\ClassMap\PaymentView;
use Symfony\Component\ObjectMapper\Tests\Fixtures\ClassMap\PreMappedSource;
use Symfony\Component\ObjectMapper\Tests\Fixtures\ClassMap\PreMappedTarget;
use Symfony\Component\ObjectMapper\Tests\Fixtures\ClassMap\PrivateMappedChildView;
use Symfony\Component\ObjectMapper\Tests\Fixtures\ClassMap\Profile;
use Symfony\Component\ObjectMapper\Tests\Fixtures\ClassMap\ProfileInput;
use Symfony\Component\ObjectMapper\Tests\Fixtures\ClassMap\Quote;
use Symfony\Component\ObjectMapper\Tests\Fixtures\ClassMap\QuoteRequestView;
use Symfony\Component\ObjectMapper\Tests\Fixtures\ClassMap\RefundPayment;
use Symfony\Component\ObjectMapper\Tests\Fixtures\ClassMap\RichDomainUser;
use Symfony\Component\ObjectMapper\Tests\Fixtures\ClassMap\RichDomainUserView;
use Symfony\Component\ObjectMapper\Tests\Fixtures\ClassMap\SharedSource;
use Symfony\Component\ObjectMapper\Tests\Fixtures\ClassMap\SharedTargetWithoutTransform;
use Symfony\Component\ObjectMapper\Tests\Fixtures\ClassMap\SharedTargetWithTransform;
use Symfony\Component\ObjectMapper\Tests\Fixtures\ClassMap\Talk;
use Symfony\Component\ObjectMapper\Tests\Fixtures\ClassMap\TalkView;
use Symfony\Component\ObjectMapper\Tests\Fixtures\ClassRule\A as ClassRuleA;
use Symfony\Component\ObjectMapper\Tests\Fixtures\ClassRule\B as ClassRuleB;
use Symfony\Component\ObjectMapper\Tests\Fixtures\ClassRule\C as ClassRuleC;
use Symfony\Component\ObjectMapper\Tests\Fixtures\ClassWithoutTarget;
use Symfony\Component\ObjectMapper\Tests\Fixtures\ClosureCallable\Source as ClosureCallableSource;
use Symfony\Component\ObjectMapper\Tests\Fixtures\ClosureCallable\Target as ClosureCallableTarget;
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
use Symfony\Component\ObjectMapper\Tests\Fixtures\DirectAccess\PlainTarget as DirectAccessPlainTarget;
use Symfony\Component\ObjectMapper\Tests\Fixtures\DirectionlessTargetTransform\Product as DirectionlessTransformProduct;
use Symfony\Component\ObjectMapper\Tests\Fixtures\DirectionlessTargetTransform\ProductInput as DirectionlessTransformProductInput;
use Symfony\Component\ObjectMapper\Tests\Fixtures\EmbeddedMapping\Address;
use Symfony\Component\ObjectMapper\Tests\Fixtures\EmbeddedMapping\User as UserEmbeddedMapping;
use Symfony\Component\ObjectMapper\Tests\Fixtures\EmbeddedMapping\UserDto;
use Symfony\Component\ObjectMapper\Tests\Fixtures\ExplicitSource\NestedSource as ExplicitSourceNestedSource;
use Symfony\Component\ObjectMapper\Tests\Fixtures\ExplicitSource\NestedTarget as ExplicitSourceNestedTarget;
use Symfony\Component\ObjectMapper\Tests\Fixtures\ExplicitSource\NullsafeNestedTarget as ExplicitSourceNullsafeNestedTarget;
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
use Symfony\Component\ObjectMapper\Tests\Fixtures\InferredFromPropertyType\AbstractTagDto;
use Symfony\Component\ObjectMapper\Tests\Fixtures\InferredFromPropertyType\AbstractTagHolder;
use Symfony\Component\ObjectMapper\Tests\Fixtures\InferredFromPropertyType\AmbiguousTagHolder;
use Symfony\Component\ObjectMapper\Tests\Fixtures\InferredFromPropertyType\AmbiguousTagHolderWithPrivateProperty;
use Symfony\Component\ObjectMapper\Tests\Fixtures\InferredFromPropertyType\ChildFriendDto;
use Symfony\Component\ObjectMapper\Tests\Fixtures\InferredFromPropertyType\ChildNameAndFriendDto;
use Symfony\Component\ObjectMapper\Tests\Fixtures\InferredFromPropertyType\FriendDto;
use Symfony\Component\ObjectMapper\Tests\Fixtures\InferredFromPropertyType\InterfaceTagHolder;
use Symfony\Component\ObjectMapper\Tests\Fixtures\InferredFromPropertyType\NameDto;
use Symfony\Component\ObjectMapper\Tests\Fixtures\InferredFromPropertyType\Person;
use Symfony\Component\ObjectMapper\Tests\Fixtures\InferredFromPropertyType\PersonDto;
use Symfony\Component\ObjectMapper\Tests\Fixtures\InferredFromPropertyType\PropertyOnlyMetadataFactory;
use Symfony\Component\ObjectMapper\Tests\Fixtures\InferredFromPropertyType\Tag as InferredTag;
use Symfony\Component\ObjectMapper\Tests\Fixtures\InferredFromPropertyType\TagDtoInterface;
use Symfony\Component\ObjectMapper\Tests\Fixtures\InferredFromPropertyType\TagHolder;
use Symfony\Component\ObjectMapper\Tests\Fixtures\InitializedConstructor\A as InitializedConstructorA;
use Symfony\Component\ObjectMapper\Tests\Fixtures\InitializedConstructor\B as InitializedConstructorB;
use Symfony\Component\ObjectMapper\Tests\Fixtures\InitializedConstructor\C as InitializedConstructorC;
use Symfony\Component\ObjectMapper\Tests\Fixtures\InitializedConstructor\D as InitializedConstructorD;
use Symfony\Component\ObjectMapper\Tests\Fixtures\InitializedConstructor\VariadicTarget;
use Symfony\Component\ObjectMapper\Tests\Fixtures\InstanceCallback\A as InstanceCallbackA;
use Symfony\Component\ObjectMapper\Tests\Fixtures\InstanceCallback\B as InstanceCallbackB;
use Symfony\Component\ObjectMapper\Tests\Fixtures\InstanceCallbackWithArguments\A as InstanceCallbackWithArgumentsA;
use Symfony\Component\ObjectMapper\Tests\Fixtures\InstanceCallbackWithArguments\B as InstanceCallbackWithArgumentsB;
use Symfony\Component\ObjectMapper\Tests\Fixtures\InvalidConfiguration;
use Symfony\Component\ObjectMapper\Tests\Fixtures\IsNotNullCondition\IsNotNullSource;
use Symfony\Component\ObjectMapper\Tests\Fixtures\IsNotNullCondition\IsNotNullSourceMapping;
use Symfony\Component\ObjectMapper\Tests\Fixtures\IsNotNullCondition\IsNotNullTarget;
use Symfony\Component\ObjectMapper\Tests\Fixtures\IsNotNullCondition\IsNotNullTargetMapping;
use Symfony\Component\ObjectMapper\Tests\Fixtures\LazyConstructorTarget\Source as LazyConstructorSource;
use Symfony\Component\ObjectMapper\Tests\Fixtures\LazyConstructorTarget\Target as LazyConstructorTarget;
use Symfony\Component\ObjectMapper\Tests\Fixtures\LazyFoo;
use Symfony\Component\ObjectMapper\Tests\Fixtures\MagicGet\MagicGetUser;
use Symfony\Component\ObjectMapper\Tests\Fixtures\MagicGet\MagicGetUserView;
use Symfony\Component\ObjectMapper\Tests\Fixtures\MapExistingObject\ExistingObjectWithPublicProperty;
use Symfony\Component\ObjectMapper\Tests\Fixtures\MapExistingObject\ExistingObjectWithSetter;
use Symfony\Component\ObjectMapper\Tests\Fixtures\MapExistingObject\NestedExistingTagTransformer;
use Symfony\Component\ObjectMapper\Tests\Fixtures\MapExistingObject\Post as MapExistingObjectPost;
use Symfony\Component\ObjectMapper\Tests\Fixtures\MapExistingObject\PostDto;
use Symfony\Component\ObjectMapper\Tests\Fixtures\MapExistingObject\Tag;
use Symfony\Component\ObjectMapper\Tests\Fixtures\MappingAware\A as MappingAwareA;
use Symfony\Component\ObjectMapper\Tests\Fixtures\MappingAware\B as MappingAwareB;
use Symfony\Component\ObjectMapper\Tests\Fixtures\MappingAware\C as MappingAwareC;
use Symfony\Component\ObjectMapper\Tests\Fixtures\MappingAware\D as MappingAwareD;
use Symfony\Component\ObjectMapper\Tests\Fixtures\MappingAware\E as MappingAwareE;
use Symfony\Component\ObjectMapper\Tests\Fixtures\MappingAware\F as MappingAwareF;
use Symfony\Component\ObjectMapper\Tests\Fixtures\MappingAware\MappingAwareTransformer;
use Symfony\Component\ObjectMapper\Tests\Fixtures\MapStruct\AToBMapper;
use Symfony\Component\ObjectMapper\Tests\Fixtures\MapStruct\MapStructMapperMetadataFactory;
use Symfony\Component\ObjectMapper\Tests\Fixtures\MapStruct\Source;
use Symfony\Component\ObjectMapper\Tests\Fixtures\MapStruct\Target;
use Symfony\Component\ObjectMapper\Tests\Fixtures\MapTargetToSource\A as MapTargetToSourceA;
use Symfony\Component\ObjectMapper\Tests\Fixtures\MapTargetToSource\B as MapTargetToSourceB;
use Symfony\Component\ObjectMapper\Tests\Fixtures\MapTargetToSource\C as MapTargetToSourceC;
use Symfony\Component\ObjectMapper\Tests\Fixtures\MultipleSourceProperty\A as MultipleSourcePropertyA;
use Symfony\Component\ObjectMapper\Tests\Fixtures\MultipleSourceProperty\B as MultipleSourcePropertyB;
use Symfony\Component\ObjectMapper\Tests\Fixtures\MultipleSourceProperty\C as MultipleSourcePropertyC;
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
use Symfony\Component\ObjectMapper\Tests\Fixtures\NestedCollectionMapping\LineItemSource;
use Symfony\Component\ObjectMapper\Tests\Fixtures\NestedCollectionMapping\LineItemTarget;
use Symfony\Component\ObjectMapper\Tests\Fixtures\NestedCollectionMapping\OrderSource as NestedCollectionOrderSource;
use Symfony\Component\ObjectMapper\Tests\Fixtures\NestedCollectionMapping\OrderTarget as NestedCollectionOrderTarget;
use Symfony\Component\ObjectMapper\Tests\Fixtures\NestedConstructedTarget\Inner;
use Symfony\Component\ObjectMapper\Tests\Fixtures\NestedConstructedTarget\InnerMapped;
use Symfony\Component\ObjectMapper\Tests\Fixtures\NestedConstructedTarget\Outer;
use Symfony\Component\ObjectMapper\Tests\Fixtures\NestedLazyGhost\ArrayObjectTarget as NestedLazyGhostArrayObjectTarget;
use Symfony\Component\ObjectMapper\Tests\Fixtures\NestedLazyGhost\ParentSource as NestedLazyGhostParentSource;
use Symfony\Component\ObjectMapper\Tests\Fixtures\NestedLazyGhost\StdClassTarget as NestedLazyGhostStdClassTarget;
use Symfony\Component\ObjectMapper\Tests\Fixtures\NestedMapping\NestedBankDataDto;
use Symfony\Component\ObjectMapper\Tests\Fixtures\NestedMapping\NestedBankDataResource;
use Symfony\Component\ObjectMapper\Tests\Fixtures\NestedMapping\NestedBankDto;
use Symfony\Component\ObjectMapper\Tests\Fixtures\NestedMappingWithClassTransformer\ChildWithClassTransformTarget;
use Symfony\Component\ObjectMapper\Tests\Fixtures\NestedMappingWithClassTransformer\ChildWithoutClassTransformerTarget;
use Symfony\Component\ObjectMapper\Tests\Fixtures\NestedMappingWithClassTransformer\ParentSource;
use Symfony\Component\ObjectMapper\Tests\Fixtures\NestedMappingWithClassTransformer\ParentTarget;
use Symfony\Component\ObjectMapper\Tests\Fixtures\NestedMergeConstructor\ChildDeliverySource;
use Symfony\Component\ObjectMapper\Tests\Fixtures\NestedMergeConstructor\DeliverySource;
use Symfony\Component\ObjectMapper\Tests\Fixtures\NestedMergeConstructor\DeliveryWithCitySource;
use Symfony\Component\ObjectMapper\Tests\Fixtures\NestedMergeConstructor\DeliveryWrapperSource;
use Symfony\Component\ObjectMapper\Tests\Fixtures\NestedMergeConstructor\GetHookDeliverySource;
use Symfony\Component\ObjectMapper\Tests\Fixtures\NestedMergeConstructor\RedeclaredSetHookDelivery;
use Symfony\Component\ObjectMapper\Tests\Fixtures\NestedMergeConstructor\RejectedCityDeliverySource;
use Symfony\Component\ObjectMapper\Tests\Fixtures\NestedMergeConstructor\RenamedCityDeliverySource;
use Symfony\Component\ObjectMapper\Tests\Fixtures\NestedMergeConstructor\RequiredCityDeliverySource;
use Symfony\Component\ObjectMapper\Tests\Fixtures\NestedMergeConstructor\ScheduleSource;
use Symfony\Component\ObjectMapper\Tests\Fixtures\NestedMergeConstructor\SetHookDeliverySource;
use Symfony\Component\ObjectMapper\Tests\Fixtures\NestedMergeMultiTarget\AddressSource as NestedMergeMultiTargetAddressSource;
use Symfony\Component\ObjectMapper\Tests\Fixtures\NestedMergeMultiTarget\Order as NestedMergeMultiTargetOrder;
use Symfony\Component\ObjectMapper\Tests\Fixtures\NestedMergeMultiTarget\OrderSource as NestedMergeMultiTargetOrderSource;
use Symfony\Component\ObjectMapper\Tests\Fixtures\NestedMergeRead\Address as NestedMergeReadAddress;
use Symfony\Component\ObjectMapper\Tests\Fixtures\NestedMergeRead\DublinAddress;
use Symfony\Component\ObjectMapper\Tests\Fixtures\NestedMergeRead\ExpensiveSource;
use Symfony\Component\ObjectMapper\Tests\Fixtures\NestedMergeRead\HookSource;
use Symfony\Component\ObjectMapper\Tests\Fixtures\NestedMergeRead\InterfaceMapped;
use Symfony\Component\ObjectMapper\Tests\Fixtures\NestedMergeRead\NestedSource;
use Symfony\Component\ObjectMapper\Tests\Fixtures\NestedMergeRead\Other as NestedMergeReadOther;
use Symfony\Component\ObjectMapper\Tests\Fixtures\NestedMergeRead\ParentTypedSource;
use Symfony\Component\ObjectMapper\Tests\Fixtures\NestedMergeRead\Plain;
use Symfony\Component\ObjectMapper\Tests\Fixtures\NestedMergeRead\ReverseSource;
use Symfony\Component\ObjectMapper\Tests\Fixtures\NestedMergeRead\SubAddress;
use Symfony\Component\ObjectMapper\Tests\Fixtures\NestedMergeRead\Target as NestedMergeReadTarget;
use Symfony\Component\ObjectMapper\Tests\Fixtures\NestedMergeRead\WithPrivateProperty;
use Symfony\Component\ObjectMapper\Tests\Fixtures\NestedMergeRecursion\Source as NestedMergeRecursionSource;
use Symfony\Component\ObjectMapper\Tests\Fixtures\NestedMergeRecursion\Target as NestedMergeRecursionTarget;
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
use Symfony\Component\ObjectMapper\Tests\Fixtures\NewInInitializer\OrderInput;
use Symfony\Component\ObjectMapper\Tests\Fixtures\NewInInitializer\OrderStatus;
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
use Symfony\Component\ObjectMapper\Tests\Fixtures\RecursionCacheMultiTarget\ChildSource as RecursionCacheChildSource;
use Symfony\Component\ObjectMapper\Tests\Fixtures\RecursionCacheMultiTarget\ItemSource as RecursionCacheItemSource;
use Symfony\Component\ObjectMapper\Tests\Fixtures\RecursionCacheMultiTarget\ItemSummaryTarget as RecursionCacheItemSummaryTarget;
use Symfony\Component\ObjectMapper\Tests\Fixtures\RecursionCacheMultiTarget\ItemTarget as RecursionCacheItemTarget;
use Symfony\Component\ObjectMapper\Tests\Fixtures\RecursionCacheMultiTarget\NodeChildSource as RecursionCacheNodeChildSource;
use Symfony\Component\ObjectMapper\Tests\Fixtures\RecursionCacheMultiTarget\NodeSource as RecursionCacheNodeSource;
use Symfony\Component\ObjectMapper\Tests\Fixtures\RecursionCacheMultiTarget\NodeTarget as RecursionCacheNodeTarget;
use Symfony\Component\ObjectMapper\Tests\Fixtures\RecursionCacheMultiTarget\SelfSource as RecursionCacheSelfSource;
use Symfony\Component\ObjectMapper\Tests\Fixtures\RecursionCacheMultiTarget\SelfSummaryTarget as RecursionCacheSelfSummaryTarget;
use Symfony\Component\ObjectMapper\Tests\Fixtures\RecursionCacheMultiTarget\SelfTarget as RecursionCacheSelfTarget;
use Symfony\Component\ObjectMapper\Tests\Fixtures\RenamedConstructorArgument\CopiedPropertyTarget as RenamedConstructorArgumentCopiedPropertyTarget;
use Symfony\Component\ObjectMapper\Tests\Fixtures\RenamedConstructorArgument\MappedFromAnotherPropertyTarget as RenamedConstructorArgumentMappedFromAnotherPropertyTarget;
use Symfony\Component\ObjectMapper\Tests\Fixtures\RenamedConstructorArgument\OptionalArgumentsTarget as RenamedConstructorArgumentOptionalArgumentsTarget;
use Symfony\Component\ObjectMapper\Tests\Fixtures\RenamedConstructorArgument\RequiredArgumentsTarget as RenamedConstructorArgumentRequiredArgumentsTarget;
use Symfony\Component\ObjectMapper\Tests\Fixtures\RenamedConstructorArgument\Source as RenamedConstructorArgumentSource;
use Symfony\Component\ObjectMapper\Tests\Fixtures\RenamedConstructorArgument\SourceWithoutMetadata as RenamedConstructorArgumentSourceWithoutMetadata;
use Symfony\Component\ObjectMapper\Tests\Fixtures\RepeatedMap\CopiedObjectTarget as RepeatedMapCopiedObjectTarget;
use Symfony\Component\ObjectMapper\Tests\Fixtures\RepeatedMap\InheritedReadonlyTarget as RepeatedMapInheritedReadonlyTarget;
use Symfony\Component\ObjectMapper\Tests\Fixtures\RepeatedMap\LastWinsTarget as RepeatedMapLastWinsTarget;
use Symfony\Component\ObjectMapper\Tests\Fixtures\RepeatedMap\NestedTarget as RepeatedMapNestedTarget;
use Symfony\Component\ObjectMapper\Tests\Fixtures\RepeatedMap\Profile as RepeatedMapProfile;
use Symfony\Component\ObjectMapper\Tests\Fixtures\RepeatedMap\PromotedTarget as RepeatedMapPromotedTarget;
use Symfony\Component\ObjectMapper\Tests\Fixtures\RepeatedMap\ReadonlyTarget as RepeatedMapReadonlyTarget;
use Symfony\Component\ObjectMapper\Tests\Fixtures\RepeatedMap\ReplacingTransformTarget as RepeatedMapReplacingTransformTarget;
use Symfony\Component\ObjectMapper\Tests\Fixtures\RepeatedMap\SkippedTarget as RepeatedMapSkippedTarget;
use Symfony\Component\ObjectMapper\Tests\Fixtures\RepeatedMap\Source as RepeatedMapSource;
use Symfony\Component\ObjectMapper\Tests\Fixtures\RepeatedMap\Target as RepeatedMapTarget;
use Symfony\Component\ObjectMapper\Tests\Fixtures\RepeatedMap\ThreeSourcesTarget as RepeatedMapThreeSourcesTarget;
use Symfony\Component\ObjectMapper\Tests\Fixtures\RepeatedMap\TransformTarget as RepeatedMapTransformTarget;
use Symfony\Component\ObjectMapper\Tests\Fixtures\ReverseProxiedSource\Country as ReverseProxiedSourceCountry;
use Symfony\Component\ObjectMapper\Tests\Fixtures\ReverseProxiedSource\CountryDoctrineProxy as ReverseProxiedSourceCountryDoctrineProxy;
use Symfony\Component\ObjectMapper\Tests\Fixtures\ReverseProxiedSource\CountryDto as ReverseProxiedSourceCountryDto;
use Symfony\Component\ObjectMapper\Tests\Fixtures\SelfReferencing\Category;
use Symfony\Component\ObjectMapper\Tests\Fixtures\SelfReferencing\CategoryDto;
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
use Symfony\Component\ObjectMapper\Tests\Fixtures\TargetDeclaredMapping\CopiedPropertyTarget as TargetDeclaredMappingCopiedPropertyTarget;
use Symfony\Component\ObjectMapper\Tests\Fixtures\TargetDeclaredMapping\MappedFromAnotherPropertyAndCopiedTarget as TargetDeclaredMappingMappedFromAnotherPropertyAndCopiedTarget;
use Symfony\Component\ObjectMapper\Tests\Fixtures\TargetDeclaredMapping\MappedFromAnotherPropertyConstructorTarget as TargetDeclaredMappingMappedFromAnotherPropertyConstructorTarget;
use Symfony\Component\ObjectMapper\Tests\Fixtures\TargetDeclaredMapping\MappedFromAnotherPropertyTarget as TargetDeclaredMappingMappedFromAnotherPropertyTarget;
use Symfony\Component\ObjectMapper\Tests\Fixtures\TargetDeclaredMapping\SkippedAndCopiedTarget as TargetDeclaredMappingSkippedAndCopiedTarget;
use Symfony\Component\ObjectMapper\Tests\Fixtures\TargetDeclaredMapping\Source as TargetDeclaredMappingSource;
use Symfony\Component\ObjectMapper\Tests\Fixtures\TargetDeclaredMapping\TransformedTarget as TargetDeclaredMappingTransformedTarget;
use Symfony\Component\ObjectMapper\Tests\Fixtures\TargetInClassMap\OtherView as TargetInClassMapOtherView;
use Symfony\Component\ObjectMapper\Tests\Fixtures\TargetInClassMap\Source as TargetInClassMapSource;
use Symfony\Component\ObjectMapper\Tests\Fixtures\TargetInClassMap\Target as TargetInClassMapTarget;
use Symfony\Component\ObjectMapper\Tests\Fixtures\TargetTransform\SourceEntity;
use Symfony\Component\ObjectMapper\Tests\Fixtures\TargetTransform\TargetDto as TargetTransformTargetDto;
use Symfony\Component\ObjectMapper\Tests\Fixtures\Transform\TransformToStdClass;
use Symfony\Component\ObjectMapper\Tests\Fixtures\Transform\TransformToString;
use Symfony\Component\ObjectMapper\Tests\Fixtures\TransformCollection\TransformCollectionA;
use Symfony\Component\ObjectMapper\Tests\Fixtures\TransformCollection\TransformCollectionB;
use Symfony\Component\ObjectMapper\Tests\Fixtures\TransformCollection\TransformCollectionC;
use Symfony\Component\ObjectMapper\Tests\Fixtures\TransformCollection\TransformCollectionD;
use Symfony\Component\ObjectMapper\Tests\Fixtures\TransformSourceProperty\Source as TransformSourcePropertySource;
use Symfony\Component\ObjectMapper\Tests\Fixtures\TransformSourceProperty\Target as TransformSourcePropertyTarget;
use Symfony\Component\ObjectMapper\Tests\Fixtures\TrueCondition\Source as TrueConditionSource;
use Symfony\Component\ObjectMapper\Tests\Fixtures\TrueCondition\Target as TrueConditionTarget;
use Symfony\Component\ObjectMapper\Tests\Fixtures\Uninitialized\Draft;
use Symfony\Component\ObjectMapper\Tests\Fixtures\Uninitialized\DraftView;
use Symfony\Component\ObjectMapper\Tests\Fixtures\Uninitialized\Post;
use Symfony\Component\ObjectMapper\Tests\Fixtures\Uninitialized\PostView;
use Symfony\Component\ObjectMapper\Tests\Fixtures\Unreadable\Order;
use Symfony\Component\ObjectMapper\Tests\Fixtures\Unreadable\OrderView;
use Symfony\Component\ObjectMapper\Tests\Fixtures\UnwritableTargetProperty\AsymmetricVisibilityTarget;
use Symfony\Component\ObjectMapper\Tests\Fixtures\UnwritableTargetProperty\ReadonlyPropertyTarget;
use Symfony\Component\ObjectMapper\Tests\Fixtures\VirtualProxySource\CountryDto as VirtualProxySourceCountryDto;
use Symfony\Component\ObjectMapper\Tests\Fixtures\VirtualProxySource\CountryProxy as VirtualProxySourceCountryProxy;
use Symfony\Component\ObjectMapper\Tests\Fixtures\WriteBySetter\Activity as WriteBySetterActivity;
use Symfony\Component\ObjectMapper\Tests\Fixtures\WriteBySetter\ActivityInput as WriteBySetterActivityInput;
use Symfony\Component\ObjectMapper\Tests\Fixtures\WriteBySetter\PrivateSetActivity as WriteBySetterPrivateSetActivity;
use Symfony\Component\ObjectMapper\Tests\Fixtures\WriteBySetter\PromotedActivity as WriteBySetterPromotedActivity;
use Symfony\Component\ObjectMapper\Tests\Fixtures\WriteBySetter\RenamedActivityInput as WriteBySetterRenamedActivityInput;
use Symfony\Component\ObjectMapper\Tests\Fixtures\WriteOnlyVirtualProperty\ConstructorTarget as WriteOnlyVirtualPropertyConstructorTarget;
use Symfony\Component\ObjectMapper\Tests\Fixtures\WriteOnlyVirtualProperty\Source as WriteOnlyVirtualPropertySource;
use Symfony\Component\PropertyAccess\PropertyAccess;
use Symfony\Component\PropertyAccess\PropertyAccessor;
use Symfony\Component\PropertyAccess\PropertyAccessorInterface;

final class ObjectMapperTest extends TestCase
{
    #[DataProvider('mapProvider')]
    public function testMap($expect, $args, array $deps = [])
    {
        $mapper = new ObjectMapper(...$deps);
        $mapped = $mapper->map(...$args);

        if (isset($mapped->relation) && $mapped->relation instanceof D) {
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

        $metadata = $this->createStub(ObjectMapperMetadataFactoryInterface::class);
        $metadata->method('create')->willReturn([new Mapping(target: \stdClass::class, transform: new TransformToString())]);
        $mapper = new ObjectMapper($metadata);
        $mapper->map($u);
    }

    public function testHasInvalidTransformValue()
    {
        $this->expectException(NoSuchCallableException::class);
        $this->expectExceptionMessage('"wrongMethod" is not a valid callable. If you use a class, make sure it implements "Symfony\Component\ObjectMapper\TransformCallableInterface".');

        (new ObjectMapper())->map(new InvalidConfiguration('foo', 'bar'));
    }

    public function testInvokableWithoutTransformCallableInterfaceIsRejected()
    {
        $metadata = $this->createStub(ObjectMapperMetadataFactoryInterface::class);
        $metadata->method('create')->willReturn([new Mapping(\stdClass::class, null, null, new class {
            public function __invoke(mixed $value): mixed
            {
                return $value;
            }
        })]);

        $this->expectException(NoSuchCallableException::class);
        $this->expectExceptionMessage('"class@anonymous" is not a valid callable. Make sure it implements "Symfony\Component\ObjectMapper\TransformCallableInterface".');

        (new ObjectMapper($metadata))->map(new \stdClass());
    }

    #[RequiresPhp('>=8.5.0')]
    public function testClosuresCanBeUsedAsConditionsAndTransforms()
    {
        $target = (new ObjectMapper())->map(new ClosureCallableSource());

        $this->assertInstanceOf(ClosureCallableTarget::class, $target);
        $this->assertSame('ALICE', $target->name);
        $this->assertSame('unchanged', $target->nickname);
    }

    public function testTransformToWrongObject()
    {
        $this->expectException(MappingException::class);
        $this->expectExceptionMessage(\sprintf('Expected the mapped object to be an instance of "%s" but got "stdClass".', ClassWithoutTarget::class));

        $u = new \stdClass();
        $u->foo = 'bar';

        $metadata = $this->createStub(ObjectMapperMetadataFactoryInterface::class);
        $metadata->method('create')->willReturn([new Mapping(target: ClassWithoutTarget::class, transform: new TransformToStdClass())]);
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
        $this->assertEquals('testother', $b->otherFoo);

        $c = $mapper->map($u, MultipleTargetPropertyC::class);
        $this->assertInstanceOf(MultipleTargetPropertyC::class, $c);
        $this->assertEquals('test', $c->bar);
        $this->assertEquals('donotmap', $c->foo);
        $this->assertEquals('testother', $c->otherFoo);
        $this->assertEquals('foo', $c->doesNotExistInTargetB);
    }

    public function testMultipleSourceMapProperty()
    {
        $b = new MultipleSourcePropertyB();
        $c = new MultipleSourcePropertyC();
        $mapper = new ObjectMapper();

        $a1 = $mapper->map($b, MultipleSourcePropertyA::class);
        $this->assertInstanceOf(MultipleSourcePropertyA::class, $a1);
        $this->assertEquals('test', $a1->something);
        $this->assertEquals('TEST', $a1->somethingOther);

        $a2 = $mapper->map($c, MultipleSourcePropertyA::class);
        $this->assertInstanceOf(MultipleSourcePropertyA::class, $a2);
        $this->assertEquals('TEST', $a2->something);
        $this->assertEquals('DONOTMAP', $a2->somethingOther);
        $this->assertEquals('foo', $a2->doesNotExistInSourceB);
    }

    public function testMultipleClassRuleMapProperty()
    {
        $a = new ClassRuleA();

        $mapper = new ObjectMapper();
        $b = $mapper->map($a, ClassRuleB::class);
        $this->assertInstanceOf(ClassRuleB::class, $b);
        $this->assertEquals('TESTTARGETED', $b->foo);

        $c = $mapper->map($a, ClassRuleC::class);
        $this->assertInstanceOf(ClassRuleC::class, $c);
        $this->assertEquals('testTargeted', $c->bar);
        $this->assertEquals('donotmap', $c->foo);

        $b = new ClassRuleB();
        $c = new ClassRuleC();
        $mapper = new ObjectMapper();

        $a1 = $mapper->map($b, ClassRuleA::class);
        $this->assertInstanceOf(ClassRuleA::class, $a1);
        $this->assertEquals('testsourced', $a1->somethingSourced);
        $this->assertEquals('testTargeted', $a1->somethingTargeted);

        $a2 = $mapper->map($c, ClassRuleA::class);
        $this->assertInstanceOf(ClassRuleA::class, $a2);
        $this->assertEquals('TESTSOURCED', $a2->somethingSourced);
        $this->assertEquals('testTargeted', $a2->somethingTargeted);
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

    public function testMapLazySourceToAConstructorTargetReadsNullValues()
    {
        $lazy = new \ReflectionClass(LazyConstructorSource::class)->newLazyGhost(static function (LazyConstructorSource $source): void {
            $source->name = null;
        });

        $this->assertNull(new ObjectMapper()->map($lazy, LazyConstructorTarget::class)->name);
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

    public function testReverseClassMapAppliesToDoctrineProxies()
    {
        if (!interface_exists(Proxy::class)) {
            $this->markTestSkipped('"doctrine/persistence" is not installed.');
        }

        $mapper = new ObjectMapper(new ReverseClassObjectMapperMetadataFactory(new ReflectionObjectMapperMetadataFactory(), [ReverseProxiedSourceCountry::class => ReverseProxiedSourceCountryDto::class]));
        $country = $mapper->map(new ReverseProxiedSourceCountryDoctrineProxy());

        $this->assertInstanceOf(ReverseProxiedSourceCountryDto::class, $country);
        $this->assertSame('France', $country->label);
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

    public function testMappingAwareTransformCallable()
    {
        $mapper = new ObjectMapper(
            transformCallableLocator: $this->getServiceLocator([MappingAwareTransformer::class => new MappingAwareTransformer()]),
        );
        $b = $mapper->map(new MappingAwareA());

        $this->assertInstanceOf(MappingAwareB::class, $b);
        $this->assertSame('foo->bar', $b->bar);
        $this->assertSame('baz->baz', $b->baz);
    }

    public function testMappingAwareTransformCallableWithTargetSideMapping()
    {
        $mapper = new ObjectMapper(
            transformCallableLocator: $this->getServiceLocator([MappingAwareTransformer::class => new MappingAwareTransformer()]),
        );
        $d = $mapper->map(new MappingAwareC());

        $this->assertInstanceOf(MappingAwareD::class, $d);
        $this->assertSame('foo->foo', $d->foo);
    }

    public function testMappingAwareTransformCallableWithMetadataReadFromTarget()
    {
        $mapper = new ObjectMapper(
            transformCallableLocator: $this->getServiceLocator([MappingAwareTransformer::class => new MappingAwareTransformer()]),
        );
        $f = $mapper->map(new MappingAwareE(), MappingAwareF::class);

        $this->assertSame('foo->bar', $f->bar);
        $this->assertSame('baz->baz', $f->baz);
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

    public function testMapCollectionWithTargetClass()
    {
        $source = new NestedCollectionOrderSource();
        $source->items = [
            new LineItemSource('Product A', 2, 19.99),
            new LineItemSource('Product B', 1, 49.99),
        ];

        $mapper = new ObjectMapper();
        $target = $mapper->map($source);

        $this->assertInstanceOf(NestedCollectionOrderTarget::class, $target);
        $this->assertCount(2, $target->items);
        $this->assertInstanceOf(LineItemTarget::class, $target->items[0]);
        $this->assertInstanceOf(LineItemTarget::class, $target->items[1]);
        $this->assertSame('Product A', $target->items[0]->productName);
        $this->assertSame(2, $target->items[0]->quantity);
        $this->assertSame(19.99, $target->items[0]->amount);
        $this->assertSame('Product B', $target->items[1]->productName);
        $this->assertSame(1, $target->items[1]->quantity);
        $this->assertSame(49.99, $target->items[1]->amount);
    }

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
        $refl = new \ReflectionClass($result->relation);
        $this->assertFalse($refl->isUninitializedLazyObject($result->relation));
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

    public function testClassMap()
    {
        $classMap = [
            Quote::class => QuoteRequestView::class,
            Cost::class => CostRequestView::class,
        ];

        $quote = new Quote('foo', new Cost(10, 20));

        $mapper = new ObjectMapper(new ReverseClassObjectMapperMetadataFactory(new ReflectionObjectMapperMetadataFactory(), $classMap));

        $quoteRequestView = $mapper->map($quote);

        $this->assertInstanceOf(QuoteRequestView::class, $quoteRequestView);
        $this->assertInstanceOf(CostRequestView::class, $quoteRequestView->cost);
        $this->assertEquals(10, $quoteRequestView->cost->amount);
        $this->assertEquals(20, $quoteRequestView->cost->tax);
    }

    public function testClassMapWithSourceAttribute()
    {
        $classMap = [
            Cost::class => CostRequestWithSourceView::class,
        ];

        $cost = new Cost(10, 20, 'bar');

        $mapper = new ObjectMapper(new ReverseClassObjectMapperMetadataFactory(new ReflectionObjectMapperMetadataFactory(), $classMap));

        $costRequestView = $mapper->map($cost);

        $this->assertInstanceOf(CostRequestWithSourceView::class, $costRequestView);
        $this->assertEquals('bar', $costRequestView->foo);
    }

    public function testClassMapWithSourceAttributeOnPrivateParentProperty()
    {
        $classMap = [
            Cost::class => PrivateMappedChildView::class,
        ];

        $cost = new Cost(10, 20, 'bar');

        $mapper = new ObjectMapper(
            new ReverseClassObjectMapperMetadataFactory(new ReflectionObjectMapperMetadataFactory(), $classMap),
            PropertyAccess::createPropertyAccessor(),
        );

        $view = $mapper->map($cost);

        // The "#[Map(source: 'bar')]" attribute sits on a private property
        // inherited from the parent class and must still be discovered.
        $this->assertInstanceOf(PrivateMappedChildView::class, $view);
        $this->assertSame('bar', $view->getFoo());
    }

    public function testClassMapWithSourceAttributeDoesNotBreakAutoMapping()
    {
        $classMap = [
            Cost::class => CostRequestWithSourceAndAutoMappedView::class,
        ];

        $cost = new Cost(10, 20, 'bar');

        $mapper = new ObjectMapper(new ReverseClassObjectMapperMetadataFactory(new ReflectionObjectMapperMetadataFactory(), $classMap));

        $costRequestView = $mapper->map($cost);

        $this->assertInstanceOf(CostRequestWithSourceAndAutoMappedView::class, $costRequestView);
        $this->assertEquals('bar', $costRequestView->foo, 'Explicit mapping should work');
        $this->assertEquals(10, $costRequestView->amount, 'Auto-mapping should also work for properties with the same name');
        $this->assertEquals(20, $costRequestView->tax);
    }

    #[DataProvider('provideSourcePropertyPathTargets')]
    public function testClassMapWithSourcePropertyPath(string $targetClass)
    {
        $classMap = [
            ExplicitSourceNestedSource::class => $targetClass,
        ];

        $mapper = new ObjectMapper(
            new ReverseClassObjectMapperMetadataFactory(new ReflectionObjectMapperMetadataFactory(), $classMap),
            PropertyAccess::createPropertyAccessor(),
        );

        $target = $mapper->map(new ExplicitSourceNestedSource());

        $this->assertInstanceOf($targetClass, $target);
        $this->assertSame('from-nested-description', $target->reason);
    }

    public static function provideSourcePropertyPathTargets(): iterable
    {
        yield 'property path' => [ExplicitSourceNestedTarget::class];
        yield 'nullsafe property path' => [ExplicitSourceNullsafeNestedTarget::class];
    }

    #[DataProvider('provideEventViews')]
    public function testClassMapAppliesOnlyTheSourceTransformWhenBothSidesDeclareOne(string $viewClass)
    {
        $mapper = new ObjectMapper(new ReverseClassObjectMapperMetadataFactory(new ReflectionObjectMapperMetadataFactory(), [
            Event::class => $viewClass,
            $viewClass => Event::class,
        ]));

        $event = new Event();
        $event->date = new \DateTimeImmutable('2024-01-15');

        $view = $mapper->map($event, $viewClass);

        $this->assertSame('2024-01-15', $view->date);

        $event = $mapper->map($view, Event::class);

        $this->assertEquals(new \DateTimeImmutable('2024-01-15'), $event->date);
    }

    public static function provideEventViews(): iterable
    {
        yield 'target transform without source' => [EventView::class];
        yield 'target transform with explicit source' => [EventWithSourceView::class];
    }

    public function testClassMapGivesPrecedenceToTheSourceMappingOfTheSameTargetProperty()
    {
        $mapper = new ObjectMapper(
            new ReverseClassObjectMapperMetadataFactory(new ReflectionObjectMapperMetadataFactory(), [Article::class => [ArticleView::class, ArticleTeaser::class]]),
            PropertyAccess::createPropertyAccessor(),
        );

        $view = $mapper->map(new Article(), ArticleView::class);

        $this->assertSame('HELLO', $view->headline);
        $this->assertSame('PARIS', $view->city);
        $this->assertNull($view->note);
        $this->assertSame('news', $view->slug);
        $this->assertSame('NEWS', $view->name);
        $this->assertSame('lorem ipsum', $view->excerpt);
        $this->assertSame('LOREM IPSUM', $mapper->map(new Article(), ArticleTeaser::class)->excerpt);
    }

    #[DataProvider('provideAccessor')]
    public function testClassMapIgnoresUnreadableSourcePropertyAbsentFromTarget(?PropertyAccessorInterface $accessor)
    {
        $mapper = new ObjectMapper(
            new ReverseClassObjectMapperMetadataFactory(
                new ReflectionObjectMapperMetadataFactory(),
                [RichDomainUser::class => RichDomainUserView::class],
            ),
            $accessor,
        );

        $view = $mapper->map(new RichDomainUser());

        $this->assertInstanceOf(RichDomainUserView::class, $view);
        $this->assertSame(1, $view->id);
        $this->assertSame('john', $view->username);
    }

    public static function provideAccessor(): iterable
    {
        yield 'with property accessor' => [PropertyAccess::createPropertyAccessor()];
        yield 'without property accessor' => [null];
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
    public function testUninitializedSourcePropertyAbsentFromTargetIsIgnored(?PropertyAccessorInterface $accessor)
    {
        $mapper = new ObjectMapper(new ReflectionObjectMapperMetadataFactory(), $accessor);

        $view = $mapper->map(new Draft());

        $this->assertInstanceOf(DraftView::class, $view);
        $this->assertSame('hello', $view->title);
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

    public function testClassMapWithMultipleTargetsSharingOneSourceAppliesEachTargetsTransform()
    {
        $classMap = [
            SharedSource::class => [
                SharedTargetWithTransform::class,
                SharedTargetWithoutTransform::class,
            ],
        ];

        $mapper = new ObjectMapper(new ReverseClassObjectMapperMetadataFactory(new ReflectionObjectMapperMetadataFactory(), $classMap));

        $withTransform = $mapper->map(new SharedSource(), SharedTargetWithTransform::class);
        $this->assertInstanceOf(SharedTargetWithTransform::class, $withTransform);
        $this->assertSame(42, $withTransform->value);

        $withoutTransform = $mapper->map(new SharedSource(), SharedTargetWithoutTransform::class);
        $this->assertInstanceOf(SharedTargetWithoutTransform::class, $withoutTransform);
        $this->assertSame(21, $withoutTransform->value);
    }

    public function testClassMapKeepsClassLevelTransformDeclaredOnTarget()
    {
        $mapper = new ObjectMapper(new ReverseClassObjectMapperMetadataFactory(
            new ReflectionObjectMapperMetadataFactory(),
            [Payment::class => PaymentView::class],
        ));

        $view = $mapper->map(new Payment(new Amount(4200)));

        $this->assertInstanceOf(PaymentView::class, $view);
        $this->assertSame(4200, $view->amountCents);

        $view = $mapper->map(new Payment(new Amount(100)), PaymentView::class);

        $this->assertInstanceOf(PaymentView::class, $view);
        $this->assertSame(100, $view->amountCents);
    }

    public function testClassMapKeepsClassLevelTransformDeclaredForAParentSourceClass()
    {
        $mapper = new ObjectMapper(new ReverseClassObjectMapperMetadataFactory(
            new ReflectionObjectMapperMetadataFactory(),
            [RefundPayment::class => BasePaymentView::class],
        ));

        $view = $mapper->map(new RefundPayment(new Amount(500)));

        $this->assertInstanceOf(BasePaymentView::class, $view);
        $this->assertSame(500, $view->amountCents);
    }

    #[DataProvider('sourceDeclaredSubclassOfAbstractTargetProvider')]
    public function testMapToAbstractTargetResolvesSubclassDeclaredBySource(object $source, string $target, string $expected)
    {
        $mapped = (new ObjectMapper())->map($source, $target);

        $this->assertInstanceOf($expected, $mapped);
        $this->assertSame($source->name, $mapped->name);
    }

    public static function sourceDeclaredSubclassOfAbstractTargetProvider(): iterable
    {
        yield 'abstract class' => [new VehicleSource('Clio', 4), Vehicle::class, Car::class];
        yield 'interface' => [new VehicleSource('Clio', 4), Drivable::class, Car::class];
        yield 'condition' => [new VehicleSource('Actros', 18), Vehicle::class, Truck::class];
    }

    #[DataProvider('reverseSubclassOfAbstractTargetProvider')]
    public function testMapToAbstractTargetResolvesSubclassMappedFromClosestSourceAncestor(VehicleRecord $source, string $expected)
    {
        $classMap = [
            VehicleRecord::class => [CarFromRecord::class],
            TruckRecord::class => [TruckFromRecord::class],
        ];
        $mapper = new ObjectMapper(new ReverseClassObjectMapperMetadataFactory(new ReflectionObjectMapperMetadataFactory(), $classMap));

        $mapped = $mapper->map($source, Vehicle::class);

        $this->assertInstanceOf($expected, $mapped);
        $this->assertSame($source->name, $mapped->name);
    }

    public static function reverseSubclassOfAbstractTargetProvider(): iterable
    {
        yield 'declared source' => [new VehicleRecord('Clio'), CarFromRecord::class];
        yield 'declared subclass source' => [new TruckRecord('Actros'), TruckFromRecord::class];
        yield 'closest ancestor' => [new ElectricTruckRecord('eActros'), TruckFromRecord::class];
    }

    #[DataProvider('conditionalReverseSubclassOfAbstractTargetProvider')]
    public function testMapToAbstractTargetSkipsReverseSubclassExcludedByCondition(VehicleRecord $source, string $expected)
    {
        $classMap = [
            VehicleRecord::class => [CarFromRecord::class],
            TruckRecord::class => [NamedTruckFromRecord::class],
        ];
        $mapper = new ObjectMapper(new ReverseClassObjectMapperMetadataFactory(new ReflectionObjectMapperMetadataFactory(), $classMap));

        $this->assertInstanceOf($expected, $mapper->map($source, Vehicle::class));
    }

    public static function conditionalReverseSubclassOfAbstractTargetProvider(): iterable
    {
        yield 'condition met' => [new ElectricTruckRecord('eActros'), NamedTruckFromRecord::class];
    }

    public function testMapToAbstractTargetIgnoresFartherSourceAncestorWhenClosestOneIsExcludedByCondition()
    {
        $classMap = [
            VehicleRecord::class => [CarFromRecord::class],
            TruckRecord::class => [NamedTruckFromRecord::class],
        ];
        $mapper = new ObjectMapper(new ReverseClassObjectMapperMetadataFactory(new ReflectionObjectMapperMetadataFactory(), $classMap));

        $this->expectException(MappingException::class);
        $this->expectExceptionMessage(\sprintf('Cannot map "%1$s" to "%2$s": no subclass of "%2$s" maps from it.', ElectricTruckRecord::class, Vehicle::class));

        $mapper->map(new ElectricTruckRecord(), Vehicle::class);
    }

    public function testMapResolvesReverseTargetDeclaredForClosestSourceAncestor()
    {
        $classMap = [
            VehicleRecord::class => [CarFromRecord::class],
            TruckRecord::class => [TruckFromRecord::class],
        ];
        $mapper = new ObjectMapper(new ReverseClassObjectMapperMetadataFactory(new ReflectionObjectMapperMetadataFactory(), $classMap));

        $mapped = $mapper->map(new ElectricTruckRecord('eActros'));

        $this->assertInstanceOf(TruckFromRecord::class, $mapped);
        $this->assertSame('eActros', $mapped->name);
    }

    #[DataProvider('targetOfClosestSourceAncestorProvider')]
    public function testMapAppliesTargetPropertyMappingsDeclaredForClosestSourceAncestor(string $target)
    {
        $mapper = new ObjectMapper(new ReverseClassObjectMapperMetadataFactory(new ReflectionObjectMapperMetadataFactory(), [TruckRecord::class => [LabeledTruckFromRecord::class]]));

        $mapped = $mapper->map(new ElectricTruckRecord('eActros'), $target);

        $this->assertInstanceOf(LabeledTruckFromRecord::class, $mapped);
        $this->assertSame('eActros', $mapped->label);
    }

    public static function targetOfClosestSourceAncestorProvider(): iterable
    {
        yield 'concrete target' => [LabeledTruckFromRecord::class];
        yield 'abstract target' => [Vehicle::class];
    }

    #[DataProvider('targetOfSubclassSourceProvider')]
    public function testSubclassSourceIgnoresClassMapEntriesDeclaredByItsParent(?string $target, string $message)
    {
        // the class map as ReverseMappingPass builds it from the #[Map] attributes of VehicleSource
        $classMap = [VehicleSource::class => [Car::class, Truck::class, VehicleSummary::class]];
        $mapper = new ObjectMapper(new ReverseClassObjectMapperMetadataFactory(new ReflectionObjectMapperMetadataFactory(), $classMap));

        $this->expectException(MappingException::class);
        $this->expectExceptionMessage($message);

        $mapper->map(new FleetVehicleSource('Actros', 18), $target);
    }

    public static function targetOfSubclassSourceProvider(): iterable
    {
        yield 'no target' => [null, \sprintf('Mapping target not found for source "%s".', FleetVehicleSource::class)];
        yield 'abstract target' => [Vehicle::class, \sprintf('Cannot map "%1$s" to "%2$s": no subclass of "%2$s" maps from it.', FleetVehicleSource::class, Vehicle::class)];
    }

    #[DataProvider('ambiguousSubclassOfAbstractTargetProvider')]
    public function testMapToAbstractTargetThrowsWhenSeveralSubclassesMatch(ObjectMapper $mapper, object $source, string $message)
    {
        $this->expectException(MappingException::class);
        $this->expectExceptionMessage($message);

        $mapper->map($source, Vehicle::class);
    }

    public static function ambiguousSubclassOfAbstractTargetProvider(): iterable
    {
        yield 'source-declared' => [
            new ObjectMapper(),
            new AmbiguousVehicleSource(),
            \sprintf('Ambiguous mapping for "%s" to "%s": "%s", "%s" match.', AmbiguousVehicleSource::class, Vehicle::class, Car::class, Truck::class),
        ];

        $classMap = [TruckRecord::class => [TruckFromRecord::class, LorryFromRecord::class]];

        yield 'reverse' => [
            new ObjectMapper(new ReverseClassObjectMapperMetadataFactory(new ReflectionObjectMapperMetadataFactory(), $classMap)),
            new ElectricTruckRecord(),
            \sprintf('Ambiguous mapping for "%s" to "%s": "%s", "%s" match.', ElectricTruckRecord::class, Vehicle::class, TruckFromRecord::class, LorryFromRecord::class),
        ];
    }

    #[DataProvider('unmappedAbstractTargetProvider')]
    public function testMapToAbstractTargetThrowsWhenNoSubclassMapsFromSource(string $target)
    {
        $this->expectException(MappingException::class);
        $this->expectExceptionMessage(\sprintf('Cannot map "%1$s" to "%2$s": no subclass of "%2$s" maps from it.', UnmappedVehicleSource::class, $target));

        (new ObjectMapper())->map(new UnmappedVehicleSource(), $target);
    }

    public static function unmappedAbstractTargetProvider(): iterable
    {
        yield 'abstract class' => [Vehicle::class];
        yield 'interface' => [Drivable::class];
    }

    public function testClassMapKeepsEveryConditionalClassLevelMapDeclaredOnTarget()
    {
        $mapper = new ObjectMapper(new ReverseClassObjectMapperMetadataFactory(
            new ReflectionObjectMapperMetadataFactory(),
            [Invoice::class => InvoiceView::class],
        ));

        $view = $mapper->map(new Invoice(100, 'EUR'));

        $this->assertInstanceOf(InvoiceView::class, $view);
        $this->assertSame('100 EUR', $view->label);

        $view = $mapper->map(new Invoice(50, 'USD'));

        $this->assertInstanceOf(InvoiceView::class, $view);
        $this->assertSame('50 USD', $view->label);
    }

    public function testClassMapWithMultipleTargetsSharingOneSourceRequiresAnExplicitTarget()
    {
        $classMap = [
            SharedSource::class => [
                SharedTargetWithTransform::class,
                SharedTargetWithoutTransform::class,
            ],
        ];

        $mapper = new ObjectMapper(new ReverseClassObjectMapperMetadataFactory(new ReflectionObjectMapperMetadataFactory(), $classMap));

        $this->expectException(MappingException::class);
        $this->expectExceptionMessage('Ambiguous mapping for "'.SharedSource::class.'".');

        $mapper->map(new SharedSource());
    }

    public function testClassMapEntryDuplicatingSourceTargetAttributeDoesNotRaiseAmbiguity()
    {
        $mapper = new ObjectMapper(new ReverseClassObjectMapperMetadataFactory(
            new ReflectionObjectMapperMetadataFactory(),
            [PreMappedSource::class => PreMappedTarget::class],
        ));

        $result = $mapper->map(new PreMappedSource());

        $this->assertInstanceOf(PreMappedTarget::class, $result);
        $this->assertSame(1, $result->value);
    }

    public function testClassMapFilterAcceptsSubclassTarget()
    {
        $classMap = [SharedSource::class => ExtensibleTargetParent::class];

        $mapper = new ObjectMapper(new ReverseClassObjectMapperMetadataFactory(new ReflectionObjectMapperMetadataFactory(), $classMap));
        $result = $mapper->map(new SharedSource(), ExtensibleTargetChild::class);

        $this->assertInstanceOf(ExtensibleTargetChild::class, $result);
        $this->assertSame(42, $result->value);
    }

    public function testNestedAutoMapPicksMatchingTargetFromMultiTargetClassMap()
    {
        $classMap = [
            AutoNestedInnerSource::class => [
                AutoNestedFlatTarget::class,
                AutoNestedOtherTarget::class,
            ],
        ];

        $mapper = new ObjectMapper(new ReverseClassObjectMapperMetadataFactory(new ReflectionObjectMapperMetadataFactory(), $classMap));
        $result = $mapper->map(new AutoNestedOuterSource(), AutoNestedFlatTarget::class);

        $this->assertInstanceOf(AutoNestedFlatTarget::class, $result);
        $this->assertSame('from outer', $result->outer);
        $this->assertSame('from inner', $result->inner);
    }

    #[DataProvider('provideBankAccountMappers')]
    public function testTargetPropertyMapWithoutSourceIsNotAppliedWhenTheSourceDeclaresTheMapping(ObjectMapper $mapper)
    {
        $account = $mapper->map(new BankAccountInput('DE89370400440532013000'));

        $this->assertInstanceOf(BankAccount::class, $account);
        $this->assertSame('DE89370400440532013000', $account->iban);
        $this->assertSame('******************3000', $mapper->map($account, BankAccountView::class)->iban);
    }

    #[DataProvider('provideBankAccountMappers')]
    public function testTargetPropertyMapWithoutSourceDoesNotDropTheValueWhenTheSourceDeclaresTheMapping(ObjectMapper $mapper)
    {
        $account = $mapper->map(new BankAccountInput('DE89370400440532013000', '', 'Alice'));

        $this->assertSame('Alice', $account->holder);
        $this->assertSame('ALICE', $mapper->map($account, BankAccountView::class)->holder);
    }

    #[DataProvider('provideBankAccountMappers')]
    public function testTargetPropertyMapWithSourceIsAppliedWhenTheSourceDeclaresTheMapping(ObjectMapper $mapper)
    {
        $this->assertSame('COBADEFFXXX', $mapper->map(new BankAccountInput('DE89370400440532013000', 'cobadeffxxx'))->bic);
    }

    public static function provideBankAccountMappers(): iterable
    {
        yield 'metadata read from the source' => [new ObjectMapper()];
        yield 'class map' => [new ObjectMapper(new ReverseClassObjectMapperMetadataFactory(new ReflectionObjectMapperMetadataFactory(), [BankAccountInput::class => BankAccount::class, BankAccount::class => BankAccountView::class]))];
    }

    public function testTargetPropertyMapWithoutSourceIsAppliedWhenTheTargetDeclaresTheMapping()
    {
        $mapper = new ObjectMapper(new ReverseClassObjectMapperMetadataFactory(new ReflectionObjectMapperMetadataFactory(), [Author::class => AuthorView::class]));

        $this->assertSame('ALICE', $mapper->map(new Author('Alice'), AuthorView::class)->name);
    }

    #[DataProvider('provideTalkMappers')]
    public function testTargetPropertyMapWithoutSourceAppliesItsTransform(ObjectMapper $mapper)
    {
        $view = $mapper->map(new Talk('Symfony', new \ArrayIterator(['Alice', 'Bob']), 'draft'), TalkView::class);

        $this->assertSame('Symfony', $view->title);
        $this->assertSame(['Alice', 'Bob'], $view->speakers);
    }

    #[DataProvider('provideTalkMappers')]
    public function testTargetPropertyMapWithoutSourceAppliesItsCondition(ObjectMapper $mapper)
    {
        $view = $mapper->map(new Talk('Symfony', ['Alice', 'Bob'], 'draft'), TalkView::class);

        $this->assertSame(['Alice', 'Bob'], $view->speakers);
        $this->assertNull($view->notes);
    }

    public static function provideTalkMappers(): iterable
    {
        yield 'metadata read from the target' => [new ObjectMapper()];
        yield 'class map' => [new ObjectMapper(new ReverseClassObjectMapperMetadataFactory(new ReflectionObjectMapperMetadataFactory(), [Talk::class => TalkView::class]))];
    }

    public function testTargetPropertyMapThatRenamesThePropertyIsNotAppliedWhenMappingToItsClass()
    {
        $mapper = new ObjectMapper(new ReverseClassObjectMapperMetadataFactory(new ReflectionObjectMapperMetadataFactory(), [ProfileInput::class => Profile::class]));

        $profile = $mapper->map(new ProfileInput('john'));

        $this->assertInstanceOf(Profile::class, $profile);
        $this->assertSame('john', $profile->firstName);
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

    public function testNestedObjectIsMappedFromTheClassTypingTheDestinationProperty()
    {
        $mapped = (new ObjectMapper())->map(new ParentEntity('Laptop', new NestedEntity('Electronics')), ParentEntityResource::class);

        $this->assertSame('Laptop', $mapped->name);
        $this->assertInstanceOf(NestedEntityResource::class, $mapped->nested);
        $this->assertSame('Electronics', $mapped->nested->name);
    }

    public function testAMetadataFactoryReportingNoClassMappingIsNotOverruled()
    {
        $mapper = new ObjectMapper(new PropertyOnlyMetadataFactory());

        $this->expectException(\TypeError::class);

        $mapper->map(new ParentEntity('Laptop', new NestedEntity('Electronics')), ParentEntityResource::class);
    }

    public function testNestedObjectIsLeftAloneWhenTheDestinationPropertyIsNotPublic()
    {
        $mapped = (new ObjectMapper())->map(new TagHolder(), AmbiguousTagHolderWithPrivateProperty::class);

        $this->assertNull($mapped->getTag());
    }

    public function testDestinationPropertyTypeMatchingSeveralSourcesIsAmbiguous()
    {
        $this->expectException(MappingException::class);
        $this->expectExceptionMessage(\sprintf('Ambiguous mapping for "%s".', InferredTag::class));

        (new ObjectMapper())->map(new TagHolder(), AmbiguousTagHolder::class);
    }

    public function testDestinationPropertyTypedWithAnAbstractClassIsRefused()
    {
        $this->expectException(MappingException::class);
        $this->expectExceptionMessage(\sprintf('Cannot infer a mapping target for "%s" from property "%s::$tag": class "%s" is not instantiable.', InferredTag::class, AbstractTagHolder::class, AbstractTagDto::class));

        (new ObjectMapper())->map(new TagHolder(), AbstractTagHolder::class);
    }

    public function testDestinationPropertyTypedWithAnInterfaceIsRefused()
    {
        $this->expectException(MappingException::class);
        $this->expectExceptionMessage(\sprintf('Cannot infer a mapping target for "%s" from property "%s::$tag": class "%s" is not instantiable.', InferredTag::class, InterfaceTagHolder::class, TagDtoInterface::class));

        (new ObjectMapper())->map(new TagHolder(), InterfaceTagHolder::class);
    }

    public function testNullNestedValueIsKept()
    {
        $mapped = (new ObjectMapper())->map(new Person(), PersonDto::class);

        $this->assertSame('alice', $mapped->name);
        $this->assertNull($mapped->friend);
    }

    public function testSelfReferencingNestedObjectIsMappedIntoTheSameTarget()
    {
        $person = new Person();
        $person->friend = $person;

        $mapped = (new ObjectMapper())->map($person, PersonDto::class);

        $this->assertSame('alice', $mapped->name);
        $this->assertSame($mapped, $mapped->friend);
    }

    public function testDestinationPropertyTypedWithSelfInfersItsDeclaringClass()
    {
        $person = new Person();
        $person->friend = new Person('bob');

        $mapped = (new ObjectMapper())->map($person, ChildFriendDto::class);

        $this->assertInstanceOf(FriendDto::class, $mapped->friend);
        $this->assertSame('bob', $mapped->friend->name);
    }

    public function testDestinationPropertyTypedWithParentInfersTheParentOfItsDeclaringClass()
    {
        $person = new Person();
        $person->friend = new Person('bob');

        $mapped = (new ObjectMapper())->map($person, ChildNameAndFriendDto::class);

        $this->assertInstanceOf(NameDto::class, $mapped->friend);
        $this->assertSame('bob', $mapped->friend->name);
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

    public function testImplicitCopyPreservesNonObjectValues()
    {
        $source = new class {
            public bool $enabled = false;
            public ?string $label = null;
            public array $tags = ['priority' => 0];
        };
        $target = new class {
            public bool $enabled = true;
            public ?string $label = 'default';
            public array $tags = [];
        };

        $this->assertSame($target, new ObjectMapper()->map($source, $target));
        $this->assertFalse($target->enabled);
        $this->assertNull($target->label);
        $this->assertSame(['priority' => 0], $target->tags);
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

    public function testExplicitScalarRenamesKeepTransformsAndConditions()
    {
        $source = new class {
            #[Map(target: 'label')]
            public string $externalLabel = 'warehouse';

            #[Map(target: 'code', transform: 'strtoupper')]
            public string $externalCode = 'sku';

            #[Map(target: 'note', if: false)]
            public string $externalNote = 'excluded';
        };
        $target = new class {
            public string $label;
            public string $code;
            public string $note = 'default';
        };

        new ObjectMapper()->map($source, $target);

        $this->assertSame('warehouse', $target->label);
        $this->assertSame('SKU', $target->code);
        $this->assertSame('default', $target->note);
    }

    public function testExplicitMappingTakesPriorityRegardlessOfDeclarationOrder()
    {
        $mapper = new ObjectMapper();

        $target = $mapper->map(new ExplicitTargetPriorityReversedSource());
        $this->assertSame('from-customerEmail', $target->email);
    }

    public function testRejectedTargetMappingDoesNotPassAnImplicitValueToTheConstructor()
    {
        $source = new class {
            public string $value = 'implicit';
            public string $replacement = 'explicit';
        };
        $targetClass = (new class('original') {
            public function __construct(public string $value)
            {
            }
        })::class;

        $metadata = $this->createStub(ObjectMapperMetadataFactoryInterface::class);
        $metadata->method('create')->willReturnCallback(static function (object $object, ?string $property = null) use ($source, $targetClass): array {
            if ($source !== $object) {
                return [];
            }

            return match ($property) {
                null => [new Mapping($targetClass)],
                'replacement' => [new Mapping('value', null, false, null, $targetClass)],
                default => [],
            };
        });

        $target = new ObjectMapper($metadata)->map($source, $targetClass);

        $this->assertFalse(isset($target->value));
    }

    public function testRejectedSourceRuleStillSuppressesSameNameCopy()
    {
        $source = new class {
            #[Map(target: 'alias', if: false)]
            public string $value = 'source';
        };
        $target = new class {
            public string $value = 'untouched';
            public string $alias = 'untouched';
        };

        new ObjectMapper()->map($source, $target);

        $this->assertSame('untouched', $target->value);
        $this->assertSame('untouched', $target->alias);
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

    public function testMappingDeclaredByTheTargetClassDoesNotRemoveTheOptionalConstructorArgumentOfItsSource()
    {
        $mapper = new ObjectMapper(new ReverseClassObjectMapperMetadataFactory(new ReflectionObjectMapperMetadataFactory(), [RenamedConstructorArgumentSourceWithoutMetadata::class => [RenamedConstructorArgumentCopiedPropertyTarget::class]]));

        $target = $mapper->map(new RenamedConstructorArgumentSourceWithoutMetadata(), RenamedConstructorArgumentCopiedPropertyTarget::class);
        $this->assertSame('source', $target->secret);
        $this->assertSame('source', $target->copy);
    }

    #[DataProvider('provideAccessor')]
    public function testMappingDeclaredByTheTargetClassDoesNotPreventCopyingItsSourcePropertyByName(?PropertyAccessorInterface $accessor)
    {
        $mapper = new ObjectMapper(new ReverseClassObjectMapperMetadataFactory(new ReflectionObjectMapperMetadataFactory(), [TargetDeclaredMappingSource::class => [TargetDeclaredMappingCopiedPropertyTarget::class]]), $accessor);

        $target = $mapper->map(new TargetDeclaredMappingSource(), TargetDeclaredMappingCopiedPropertyTarget::class);
        $this->assertSame('source', $target->value);
        $this->assertSame('source', $target->copy);
    }

    #[DataProvider('provideTargetPropertiesWithMappingsOfTheirOwn')]
    public function testTargetPropertyWithMappingsIsNotCopiedByNameWithTheReverseClassMap(string $targetClass)
    {
        $mapper = new ObjectMapper(new ReverseClassObjectMapperMetadataFactory(new ReflectionObjectMapperMetadataFactory(), [TargetDeclaredMappingSource::class => [$targetClass]]));

        $this->assertSame('default', $mapper->map(new TargetDeclaredMappingSource(), $targetClass)->value);
    }

    public static function provideTargetPropertiesWithMappingsOfTheirOwn(): iterable
    {
        yield 'mapped from an unreadable property' => [TargetDeclaredMappingMappedFromAnotherPropertyTarget::class];
        yield 'promoted, mapped from an unreadable property' => [TargetDeclaredMappingMappedFromAnotherPropertyConstructorTarget::class];
        yield 'mapped from an unreadable property, another property reads its source' => [TargetDeclaredMappingMappedFromAnotherPropertyAndCopiedTarget::class];
        yield 'skipped, another property reads its source' => [TargetDeclaredMappingSkippedAndCopiedTarget::class];
    }

    public function testMappingDeclaredByTheTargetClassForAPropertyOfTheSameNameTransformsOnce()
    {
        TargetDeclaredMappingTransformedTarget::$transforms = 0;
        $mapper = new ObjectMapper(new ReverseClassObjectMapperMetadataFactory(new ReflectionObjectMapperMetadataFactory(), [TargetDeclaredMappingSource::class => [TargetDeclaredMappingTransformedTarget::class]]));

        $this->assertSame('SOURCE', $mapper->map(new TargetDeclaredMappingSource(), TargetDeclaredMappingTransformedTarget::class)->value);
        $this->assertSame(1, TargetDeclaredMappingTransformedTarget::$transforms);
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

    public function testNestedBankDataMapping()
    {
        $bankDto = new NestedBankDto();
        $bankDto->bic = 'BIC123';
        $bankDto->code = 'BANK001';
        $bankDto->name = 'Test Bank';

        $bankDataDto = new NestedBankDataDto();
        $bankDataDto->iban = 'IBAN12345';
        $bankDataDto->bank = $bankDto;

        $mapper = new ObjectMapper();
        $bankDataResource = $mapper->map($bankDataDto, NestedBankDataResource::class);

        $this->assertInstanceOf(NestedBankDataResource::class, $bankDataResource);
        $this->assertSame('IBAN12345', $bankDataResource->iban);
        $this->assertSame('BIC123', $bankDataResource->bic);
        $this->assertSame('BANK001', $bankDataResource->bankCode);
        $this->assertSame('Test Bank', $bankDataResource->bankName);
    }

    public function testNestedMergeWithCyclicSource()
    {
        $source = new NestedMergeRecursionSource();
        $source->name = 'root';
        $source->child = $source;

        $mapper = new ObjectMapper();
        $mapped = $mapper->map($source);

        $this->assertInstanceOf(NestedMergeRecursionTarget::class, $mapped);
        $this->assertSame('root', $mapped->name);
    }

    #[DataProvider('provideAccessor')]
    public function testUnmappedSourcePropertiesAreNotRead(?PropertyAccessorInterface $accessor)
    {
        ExpensiveSource::$reads = 0;

        $mapped = (new ObjectMapper(new ReflectionObjectMapperMetadataFactory(), $accessor))->map(new ExpensiveSource());

        $this->assertInstanceOf(NestedMergeReadTarget::class, $mapped);
        $this->assertSame('foo', $mapped->label);
        $this->assertSame(0, ExpensiveSource::$reads);
    }

    #[DataProvider('provideNestedMergeProperties')]
    public function testNestedMergeStillReadsPropertiesHoldingAMappedObject(?PropertyAccessorInterface $accessor, string $property)
    {
        $source = new NestedSource();
        $source->{$property} = new NestedMergeReadAddress();

        $mapped = (new ObjectMapper(new ReflectionObjectMapperMetadataFactory(), $accessor))->map($source);

        $this->assertSame('Dublin', $mapped->city);
    }

    public static function provideNestedMergeProperties(): iterable
    {
        foreach (['nullable', 'union', 'iface', 'untyped'] as $property) {
            foreach (self::provideAccessor() as $name => [$accessor]) {
                yield "{$property} {$name}" => [$accessor, $property];
            }
        }
    }

    #[DataProvider('provideAccessor')]
    public function testNestedMergeThroughSelfTypedProperty(?PropertyAccessorInterface $accessor)
    {
        $child = new NestedSource();
        $child->nullable = new NestedMergeReadAddress();
        $source = new ParentTypedSource();
        $source->child = $child;

        $mapped = (new ObjectMapper(new ReflectionObjectMapperMetadataFactory(), $accessor))->map($source);

        $this->assertSame('Dublin', $mapped->city);
    }

    #[DataProvider('provideAdvancedNestedMergeProperties')]
    public function testNestedMergeThroughObjectMixedAbstractAndIntersectionTypes(string $property, object $value)
    {
        $source = new NestedSource();
        $source->{$property} = $value;

        $mapped = (new ObjectMapper(new ReflectionObjectMapperMetadataFactory(), PropertyAccess::createPropertyAccessor()))->map($source);

        $this->assertSame('Dublin', $mapped->city);
    }

    public static function provideAdvancedNestedMergeProperties(): iterable
    {
        yield 'object' => ['object', new NestedMergeReadAddress()];
        yield 'mixed' => ['mixed', new NestedMergeReadAddress()];
        yield 'concrete class holding a mapped subclass' => ['base', new SubAddress()];
        yield 'mapped to an interface of the target' => ['viaInterface', new InterfaceMapped()];
        yield 'abstract' => ['abstract', new DublinAddress()];
        yield 'intersection' => ['intersection', new NestedMergeReadAddress()];
    }

    public function testNestedMergeThroughParentTypedProperty()
    {
        $inner = new NestedSource();
        $inner->nullable = new NestedMergeReadAddress();
        $source = new ParentTypedSource();
        $source->parentValue = $inner;

        $mapped = (new ObjectMapper(new ReflectionObjectMapperMetadataFactory(), PropertyAccess::createPropertyAccessor()))->map($source);

        $this->assertSame('Dublin', $mapped->city);
    }

    #[DataProvider('provideAccessor')]
    public function testNestedMergeWithReverseClassMapOnUnattributedClasses(?PropertyAccessorInterface $accessor)
    {
        $source = new ReverseSource();
        $source->nested = new Plain();

        $metadataFactory = new ReverseClassObjectMapperMetadataFactory(new ReflectionObjectMapperMetadataFactory(), [
            ReverseSource::class => NestedMergeReadTarget::class,
            Plain::class => NestedMergeReadTarget::class,
        ]);

        $this->assertSame('Paris', (new ObjectMapper($metadataFactory, $accessor))->map($source)->city);
    }

    public function testUnmappedSourcePropertiesAreReadOnlyForTheMatchingTarget()
    {
        ExpensiveSource::$reads = 0;
        $mapper = new ObjectMapper(new ReflectionObjectMapperMetadataFactory(), PropertyAccess::createPropertyAccessor());

        $mapper->map(new ExpensiveSource());
        $mapper->map(new ExpensiveSource());
        $this->assertSame(0, ExpensiveSource::$reads);

        $mapper->map(new ExpensiveSource(), NestedMergeReadOther::class);
        $this->assertGreaterThan(0, ExpensiveSource::$reads);

        ExpensiveSource::$reads = 0;
        $mapper->map(new ExpensiveSource());
        $this->assertSame(0, ExpensiveSource::$reads);
    }

    #[DataProvider('provideAccessor')]
    public function testNestedMergeThroughHookedProperty(?PropertyAccessorInterface $accessor)
    {
        $mapped = (new ObjectMapper(new ReflectionObjectMapperMetadataFactory(), $accessor))->map(new HookSource());

        $this->assertSame('Dublin', $mapped->city);
    }

    public function testNestedMergeOfAnObjectThatAPreviousPropertyMapsToAnotherClass()
    {
        $source = new NestedMergeMultiTargetOrderSource();
        $source->billing = $source->details = new NestedMergeMultiTargetAddressSource();

        $order = (new ObjectMapper())->map($source);

        $this->assertSame('Paris', $order->billing->city);
        $this->assertSame('Paris', $order->city);
    }

    public function testNestedMergeOfAnObjectReferencingTheSourceIntoALazyTarget()
    {
        $source = new NestedMergeMultiTargetOrderSource();
        $source->details = new NestedMergeMultiTargetAddressSource();
        $source->details->order = $source;
        $target = (new \ReflectionClass(NestedMergeMultiTargetOrder::class))->newLazyGhost(static function () {});

        $order = (new ObjectMapper())->map($source, $target);

        $this->assertSame('Paris', $order->city);
    }

    #[DataProvider('provideAccessor')]
    public function testNestedMergeKeepsTheConstructorPropertiesTheSourceDoesNotGive(?PropertyAccessorInterface $accessor)
    {
        $mapper = new ObjectMapper(new ReflectionObjectMapperMetadataFactory(), $accessor);
        $delivery = $mapper->map(new DeliverySource());

        $this->assertSame('42', $delivery->number);
        $this->assertSame('Paris', $delivery->city);
        $this->assertSame('75001', $delivery->zip);
        $this->assertSame('FR', $delivery->country);
        $this->assertSame('Lyon', $mapper->map(new DeliveryWithCitySource())->city);
        $this->assertSame('Lyon', $mapper->map(new RenamedCityDeliverySource())->city);
    }

    #[DataProvider('provideAccessor')]
    public function testNestedMergeIntoALazyTargetKeepsTheConstructorPropertiesTheSourceDoesNotGive(?PropertyAccessorInterface $accessor)
    {
        $wrapper = (new ObjectMapper(new ReflectionObjectMapperMetadataFactory(), $accessor))->map(new DeliveryWrapperSource());

        $this->assertSame('Paris', $wrapper->delivery->city);
    }

    #[DataProvider('provideAccessor')]
    public function testNestedMergeGivesItsValueToARequiredConstructorParameter(?PropertyAccessorInterface $accessor)
    {
        $delivery = (new ObjectMapper(new ReflectionObjectMapperMetadataFactory(), $accessor))->map(new RequiredCityDeliverySource());

        $this->assertSame('42', $delivery->number);
        $this->assertSame('Paris', $delivery->city);
    }

    #[DataProvider('provideAccessor')]
    public function testNestedMergeGivesItsValueToAConstructorPropertyThatTheSourceRejects(?PropertyAccessorInterface $accessor)
    {
        $delivery = (new ObjectMapper(new ReflectionObjectMapperMetadataFactory(), $accessor))->map(new RejectedCityDeliverySource());

        $this->assertSame('Paris', $delivery->city);
    }

    public function testNestedMergeKeepsAPrivateConstructorPropertyOfAParentClass()
    {
        $delivery = (new ObjectMapper(new ReflectionObjectMapperMetadataFactory(), PropertyAccess::createPropertyAccessor()))->map(new ChildDeliverySource());

        $this->assertSame('Paris', $delivery->getCity());
        $this->assertSame('75001', $delivery->zip);
    }

    #[DataProvider('provideAccessor')]
    public function testNestedMergeKeepsAPromotedPropertyWithAGetHook(?PropertyAccessorInterface $accessor)
    {
        $delivery = (new ObjectMapper(new ReflectionObjectMapperMetadataFactory(), $accessor))->map(new GetHookDeliverySource());

        $this->assertSame('City of Paris', $delivery->city);
    }

    #[DataProvider('provideAccessor')]
    public function testNestedMergeLeavesTheConstructorParametersThatAreNotPromotedToTheConstructor(?PropertyAccessorInterface $accessor)
    {
        $schedule = (new ObjectMapper(new ReflectionObjectMapperMetadataFactory(), $accessor))->map(new ScheduleSource());

        $this->assertSame('2026-01-01', $schedule->startsAt->format('Y-m-d'));
    }

    #[DataProvider('provideAccessor')]
    public function testNestedMergeLeavesAPromotedPropertyWithASetHookToTheConstructor(?PropertyAccessorInterface $accessor)
    {
        $mapper = new ObjectMapper(new ReflectionObjectMapperMetadataFactory(), $accessor);
        $delivery = $mapper->map(new SetHookDeliverySource());

        $this->assertSame('', $delivery->city);
        $this->assertSame('75001', $delivery->zip);

        $delivery = $mapper->map(new DeliverySource(), RedeclaredSetHookDelivery::class);

        $this->assertSame('', $delivery->city);
        $this->assertSame('75001', $delivery->zip);
    }

    #[DataProvider('provideAccessor')]
    public function testUnattributedSourceIgnoresPrivatePropertiesOfTheTargetParent(?PropertyAccessorInterface $accessor)
    {
        $target = new class extends WithPrivateProperty {
            public string $city;
        };

        $mapped = (new ObjectMapper(new ReflectionObjectMapperMetadataFactory(), $accessor))->map(new Plain(), $target);

        $this->assertSame('Paris', $mapped->city);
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

    public function testTrueConditionMapsUnconditionally()
    {
        $target = (new ObjectMapper())->map(new TrueConditionSource());

        $this->assertInstanceOf(TrueConditionTarget::class, $target);
        $this->assertSame('test', $target->name);
    }

    public function testIsNotNullConditionSkipsNullProperties()
    {
        $mapper = new ObjectMapper();

        $source = new IsNotNullSource(name: 'Alice');
        $target = $mapper->map($source);
        $this->assertInstanceOf(IsNotNullTarget::class, $target);
        $this->assertSame('Alice', $target->name);
        $this->assertNull($target->age);
    }

    public function testIsNotNullConditionPreservesExistingTargetValues()
    {
        $mapper = new ObjectMapper();

        $source = new IsNotNullSource(name: 'Bob');
        $target = new IsNotNullTarget();
        $target->age = 30;

        $mapped = $mapper->map($source, $target);
        $this->assertSame('Bob', $mapped->name);
        $this->assertSame(30, $mapped->age);
    }

    public function testIsNotNullConditionMapsAllNonNullValues()
    {
        $mapper = new ObjectMapper();

        $source = new IsNotNullSource(name: 'Charlie', age: 25);
        $target = $mapper->map($source);
        $this->assertSame('Charlie', $target->name);
        $this->assertSame(25, $target->age);
    }

    public function testIsNotNullConditionWithSourceMappingSkipsNullProperties()
    {
        $mapper = new ObjectMapper();

        $source = new IsNotNullSourceMapping(firstName: 'Alice');
        $target = $mapper->map($source, new IsNotNullTargetMapping());
        $this->assertSame('Alice', $target->name);
        $this->assertNull($target->points);
    }

    public function testIsNotNullConditionWithSourceMappingPreservesExistingTargetValues()
    {
        $mapper = new ObjectMapper();

        $source = new IsNotNullSourceMapping(firstName: 'Bob');
        $target = new IsNotNullTargetMapping();
        $target->points = 100;

        $mapped = $mapper->map($source, $target);
        $this->assertSame('Bob', $mapped->name);
        $this->assertSame(100, $mapped->points);
    }

    public function testIsNotNullConditionWithSourceMappingMapsAllNonNullValues()
    {
        $mapper = new ObjectMapper();

        $source = new IsNotNullSourceMapping(firstName: 'Charlie', score: 42);
        $target = $mapper->map($source, new IsNotNullTargetMapping());
        $this->assertSame('Charlie', $target->name);
        $this->assertSame(42, $target->points);
    }

    public function testClassRuleListRejectsEmptyArray()
    {
        $this->expectException(InvalidArgumentException::class);
        $this->expectExceptionMessage('A ClassRuleList needs at least one rule.');

        new ClassRuleList([]);
    }

    public function testClassRuleWithBothSourcesAndTargets()
    {
        $rule = new ClassRule(sources: [ClassRuleB::class], targets: [ClassRuleA::class]);

        $this->assertTrue($rule(null, new ClassRuleB(), new ClassRuleA()));
        $this->assertFalse($rule(null, new ClassRuleC(), new ClassRuleA()), 'wrong source rejects');
        $this->assertFalse($rule(null, new ClassRuleB(), new ClassRuleC()), 'wrong target rejects');
    }

    public function testClassRuleConditionInvokedOnce()
    {
        $calls = 0;
        $rule = new class($calls) implements \Symfony\Component\ObjectMapper\Condition\ClassRuleConditionCallableInterface {
            public function __construct(private int &$calls)
            {
            }

            public function __invoke(mixed $value, object $source, ?object $target): bool
            {
                ++$this->calls;

                return true;
            }
        };

        $source = new class {
            public string $foo = 'bar';
        };
        $target = new class {
            public string $foo = '';
        };

        $factory = $this->createStub(ObjectMapperMetadataFactoryInterface::class);
        $factory->method('create')->willReturnCallback(static function (object $o, ?string $property = null) use ($rule, $source) {
            if ($o === $source && 'foo' === $property) {
                return [new Mapping(target: 'foo', if: $rule::class)];
            }

            return [];
        });

        $locator = $this->createStub(ContainerInterface::class);
        $locator->method('has')->willReturnCallback(static fn ($id) => $id === $rule::class);
        $locator->method('get')->willReturnCallback(static fn ($id) => $id === $rule::class ? $rule : null);

        (new ObjectMapper($factory, null, null, $locator))->map($source, $target);

        $this->assertSame(1, $calls);
    }

    public function testReverseClassObjectMapperMetadataFactoryWithMissingTargetClass()
    {
        $source = new Cost(10, 20, 'bar');

        $factory = new ReverseClassObjectMapperMetadataFactory(
            new ReflectionObjectMapperMetadataFactory(),
            [Cost::class => 'Nonexistent\\Class\\ForReverseFactoryTest'],
        );

        $this->expectException(\ReflectionException::class);
        $factory->create($source, 'amount');
    }

    public function testSelfReferencingPropertyIsNotMergedIntoTarget()
    {
        $root = new Category(1, 'root');
        $child = new Category(2, 'child');
        $child->parent = $root;

        $mapper = new ObjectMapper();
        $dto = $mapper->map($child);

        $this->assertInstanceOf(CategoryDto::class, $dto);
        $this->assertSame(2, $dto->id);
        $this->assertSame('child', $dto->name);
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

    public function testPrivatePropertyOfParentClassWrittenBySetterRequiresAPropertyAccessor()
    {
        $this->expectException(LogicException::class);
        $this->expectExceptionMessage(\sprintf('The "%s::$status" property can only be written with "setStatus()", which requires a property accessor.', SetterChildEntity::class));

        (new ObjectMapper())->map(new StatusSource(), SetterChildEntity::class);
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

    public function testSameNameCopyIgnoresAMappingSynthesizedForAnotherTarget()
    {
        // Target is itself a source in the class map, so the reverse factory synthesizes a mapping
        // for its "label" property carrying OtherView as its target class. That transform belongs to
        // the Target to OtherView direction and must not be applied when mapping Source to Target.
        $mapper = new ObjectMapper(new ReverseClassObjectMapperMetadataFactory(
            new ReflectionObjectMapperMetadataFactory(),
            [TargetInClassMapTarget::class => TargetInClassMapOtherView::class],
        ));

        $this->assertSame('lower', $mapper->map(new TargetInClassMapSource(), TargetInClassMapTarget::class)->label);
    }

    public function testClassMapDoesNotApplyToAnotherTargetOfItsSource()
    {
        $mapper = new ObjectMapper(new ReverseClassObjectMapperMetadataFactory(new ReflectionObjectMapperMetadataFactory(), [Parcel::class => ParcelView::class]));

        $this->assertSame('fragile', $mapper->map(new Parcel())->name);

        $summary = $mapper->map(new Parcel(), ParcelSummary::class);

        $this->assertTrue($summary->created);
        $this->assertSame('fragile', $summary->title);
    }

    public function testClassMapDoesNotApplyWhenItsSourceIsTheTarget()
    {
        $mapper = new ObjectMapper(new ReverseClassObjectMapperMetadataFactory(new ReflectionObjectMapperMetadataFactory(), [Parcel::class => ParcelView::class]));

        $data = new \stdClass();
        $data->label = 'urgent';

        $parcel = $mapper->map($data, Parcel::class);

        $this->assertInstanceOf(Parcel::class, $parcel);
        $this->assertSame('urgent', $parcel->label);
    }

    public function testRecursionCacheIsNotReusedForADifferentTarget()
    {
        // mapping to ItemSummaryTarget caches it for $item, while the back-reference
        // ChildTarget::$item resolves to the other target ItemSource declares
        $item = new RecursionCacheItemSource();
        $child = new RecursionCacheChildSource();
        $child->label = 'child';
        $child->item = $item;
        $item->children = [$child];

        $mapped = (new ObjectMapper())->map($item, RecursionCacheItemSummaryTarget::class);

        $this->assertInstanceOf(RecursionCacheItemTarget::class, $mapped->children[0]->item);
    }

    public function testSelfReferenceIsNotReusedForADifferentTarget()
    {
        $source = new RecursionCacheSelfSource();
        $source->self = $source;

        $mapped = (new ObjectMapper())->map($source, RecursionCacheSelfTarget::class);

        $this->assertInstanceOf(RecursionCacheSelfSummaryTarget::class, $mapped->self);
        $this->assertSame(1, $mapped->self->id);
    }

    public function testAlreadyMappedObjectIsReusedAfterAPropertyMappedItToAnotherClass()
    {
        $source = new RecursionCacheNodeSource();
        $source->child = new RecursionCacheNodeChildSource();
        $source->child->parentSummary = $source->child->parent = $source;

        $mapped = (new ObjectMapper())->map($source, RecursionCacheNodeTarget::class);

        $this->assertSame('root', $mapped->child->parentSummary->name);
        $this->assertSame($mapped, $mapped->child->parent);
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
    public function testRepeatedMapsMergeTheirObjectsIntoTheSameProperty(?PropertyAccessorInterface $accessor)
    {
        $profile = (new ObjectMapper(new ReflectionObjectMapperMetadataFactory(), $accessor))->map(new RepeatedMapSource(), RepeatedMapTarget::class)->profile;

        $this->assertSame('Jane', $profile->name);
        $this->assertSame('jane@example.com', $profile->email);
    }

    public function testRepeatedMapsMergeThreeSources()
    {
        $profile = (new ObjectMapper())->map(new RepeatedMapSource(), RepeatedMapThreeSourcesTarget::class)->profile;

        $this->assertSame('Jane', $profile->name);
        $this->assertSame('jane@example.com', $profile->email);
        $this->assertSame('fr', $profile->locale);
    }

    public function testRepeatedMapSkippedByItsConditionDoesNotMerge()
    {
        $profile = (new ObjectMapper())->map(new RepeatedMapSource(), RepeatedMapSkippedTarget::class)->profile;

        $this->assertSame('Jane', $profile->name);
        $this->assertNull($profile->email);
    }

    public function testRepeatedMapsOfNonObjectValuesKeepTheLastOne()
    {
        $target = (new ObjectMapper())->map(new RepeatedMapSource(), RepeatedMapLastWinsTarget::class);

        $this->assertSame('jdoe', $target->username);
        $this->assertSame(['admin'], $target->permissions);
    }

    public function testRepeatedMapsMergeIntoAPromotedConstructorProperty()
    {
        $profile = (new ObjectMapper())->map(new RepeatedMapSource(), RepeatedMapPromotedTarget::class)->profile;

        $this->assertSame('Jane', $profile->name);
        $this->assertSame('jane@example.com', $profile->email);
    }

    public function testRepeatedMapMergesTheObjectReturnedByItsTransform()
    {
        $profile = (new ObjectMapper())->map(new RepeatedMapSource(), RepeatedMapTransformTarget::class)->profile;

        $this->assertSame('Jane', $profile->name);
        $this->assertSame('JANE@EXAMPLE.COM', $profile->email);
    }

    public function testRepeatedMapTransformReturningAnUnmappedObjectReplacesThePreviousOne()
    {
        $profile = (new ObjectMapper())->map(new RepeatedMapSource(), RepeatedMapReplacingTransformTarget::class)->profile;

        $this->assertNull($profile->name);
        $this->assertSame('jane@example.com', $profile->email);
    }

    public function testRepeatedMapsMergeNestedObjects()
    {
        $profile = (new ObjectMapper())->map(new RepeatedMapSource(), RepeatedMapNestedTarget::class)->profile;

        $this->assertSame('Jane', $profile->name);
        $this->assertSame('1 Main Street', $profile->address->street);
        $this->assertSame('Lyon', $profile->address->city);
    }

    #[DataProvider('provideAccessor')]
    public function testRepeatedMapsDoNotMergeIntoAnObjectWithReadonlyProperties(?PropertyAccessorInterface $accessor)
    {
        $profile = (new ObjectMapper(new ReflectionObjectMapperMetadataFactory(), $accessor))->map(new RepeatedMapSource(), RepeatedMapReadonlyTarget::class)->profile;

        $this->assertNull($profile->name);
        $this->assertSame('jane@example.com', $profile->email);
    }

    #[DataProvider('provideAccessor')]
    public function testRepeatedMapsDoNotMergeIntoAnObjectWithInheritedPrivateReadonlyProperties(?PropertyAccessorInterface $accessor)
    {
        $profile = (new ObjectMapper(new ReflectionObjectMapperMetadataFactory(), $accessor))->map(new RepeatedMapSource(), RepeatedMapInheritedReadonlyTarget::class)->profile;

        $this->assertNull($profile->getName());
        $this->assertSame('jane@example.com', $profile->getEmail());
    }

    public function testRepeatedMapsDoNotMergeIntoThePropertyValueOfAnExistingTarget()
    {
        $existing = new RepeatedMapProfile();
        $existing->locale = 'en';
        $target = new RepeatedMapTarget();
        $target->profile = $existing;

        (new ObjectMapper())->map(new RepeatedMapSource(), $target);

        $this->assertNotSame($existing, $target->profile);
        $this->assertNull($target->profile->locale);
        $this->assertSame('Jane', $target->profile->name);
        $this->assertSame('jane@example.com', $target->profile->email);
    }

    public function testRepeatedMapsDoNotMergeIntoAnObjectCopiedFromTheSource()
    {
        $source = new RepeatedMapSource();
        $source->current = new RepeatedMapProfile();
        $source->current->name = 'John';

        $profile = (new ObjectMapper())->map($source, RepeatedMapCopiedObjectTarget::class)->profile;

        $this->assertNotSame($source->current, $profile);
        $this->assertNull($source->current->email);
        $this->assertSame('jane@example.com', $profile->email);
    }

    public function testRepeatedMapsResolveAReferenceToAPreviousSourceToTheMergedObject()
    {
        $source = new RepeatedMapSource();
        $source->contact->owner = $source->identity;

        $profile = (new ObjectMapper())->map($source, RepeatedMapTarget::class)->profile;

        $this->assertSame('Jane', $profile->name);
        $this->assertSame($profile, $profile->owner);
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

    #[DataProvider('providePropertyWrittenBySetter')]
    public function testPropertyWrittenBySetterRequiresAPropertyAccessor(object $source, object|string|null $target)
    {
        $this->expectException(LogicException::class);
        $this->expectExceptionMessage(\sprintf('The "%s::$name" property can only be written with "setName()", which requires a property accessor. Pass a property accessor to the object mapper, or enable "property_access" in your configuration.', WriteBySetterActivity::class));

        (new ObjectMapper())->map($source, $target);
    }

    public static function providePropertyWrittenBySetter(): iterable
    {
        yield 'stdClass to a class' => [(object) ['name' => 'Keyboard'], WriteBySetterActivity::class];
        yield 'stdClass to an object' => [(object) ['name' => 'Keyboard'], new WriteBySetterActivity()];
        yield '#[Map] on the source class' => [new WriteBySetterActivityInput(), null];
        yield '#[Map] on the source property' => [new WriteBySetterRenamedActivityInput(), null];
    }

    public function testPrivateSetPropertyWrittenBySetterRequiresAPropertyAccessor()
    {
        $this->expectException(LogicException::class);
        $this->expectExceptionMessage(\sprintf('The "%s::$name" property can only be written with "setName()", which requires a property accessor.', WriteBySetterPrivateSetActivity::class));

        (new ObjectMapper())->map((object) ['name' => 'Keyboard'], WriteBySetterPrivateSetActivity::class);
    }

    #[RunInSeparateProcess]
    public function testPropertyWrittenBySetterSuggestsInstallingThePropertyAccessComponent()
    {
        ClassExistsMock::register(ObjectMapper::class);
        ClassExistsMock::withMockedClasses([PropertyAccessor::class => false]);

        $this->expectException(LogicException::class);
        $this->expectExceptionMessage(\sprintf('The "%s::$name" property can only be written with "setName()", which requires a property accessor. Try running "composer require symfony/property-access".', WriteBySetterActivity::class));

        (new ObjectMapper())->map((object) ['name' => 'Keyboard'], WriteBySetterActivity::class);
    }

    #[DataProvider('provideAccessor')]
    public function testPrivatePropertyWithoutSetterIsSkipped(?PropertyAccessorInterface $accessor)
    {
        $activity = (new ObjectMapper(new ReflectionObjectMapperMetadataFactory(), $accessor))->map((object) ['id' => 42], WriteBySetterActivity::class);

        $this->assertNull($activity->getId());
    }

    public function testPropertyWrittenBySetterIsPassedToTheConstructorWithoutPropertyAccessor()
    {
        $activity = (new ObjectMapper())->map((object) ['name' => 'Keyboard'], WriteBySetterPromotedActivity::class);

        $this->assertSame('Keyboard', $activity->getName());
    }

    #[DataProvider('provideAccessor')]
    public function testVirtualHookedSourcePropertiesAreMapped(?PropertyAccessorInterface $accessor)
    {
        $mapper = new ObjectMapper(new ReflectionObjectMapperMetadataFactory(), $accessor);

        $source = new #[Map(target: DirectAccessPlainTarget::class)] class {
            public string $first = 'Jane';
            public string $last = 'Doe';
            public string $name {
                get => $this->first.' '.$this->last;
            }
            public ?string $nickname {
                get => null;
            }
        };

        $mapped = $mapper->map($source);
        $this->assertInstanceOf(DirectAccessPlainTarget::class, $mapped);
        $this->assertSame('Jane Doe', $mapped->name);
        $this->assertNull($mapped->nickname);

        $plainSource = new class {
            public ?string $nickname {
                get => null;
            }
        };

        $this->assertNull($mapper->map($plainSource, DirectAccessPlainTarget::class)->nickname);
    }

    public function testWriteOnlyVirtualHookedSourcePropertyIsSkippedWithoutPropertyAccessor()
    {
        $source = new #[Map(target: DirectAccessPlainTarget::class)] class {
            private string $backing = '';
            public ?string $nickname {
                set {
                    $this->backing = $value ?? '';
                }
            }
        };

        $this->assertSame('none', (new ObjectMapper())->map($source)->nickname);
    }

    #[DataProvider('provideAccessor')]
    public function testArrayObjectSubclassPropertiesAreMapped(?PropertyAccessorInterface $accessor)
    {
        $mapper = new ObjectMapper(new ReflectionObjectMapperMetadataFactory(), $accessor);

        $source = new #[Map(target: DirectAccessPlainTarget::class)] class(['item']) extends \ArrayObject {
            public string $name = 'alice';
            public ?string $nickname = null;
            public int $count;
        };

        $mapped = $mapper->map($source);
        $this->assertInstanceOf(DirectAccessPlainTarget::class, $mapped);
        $this->assertSame('alice', $mapped->name);
        $this->assertNull($mapped->nickname);
        $this->assertSame(7, $mapped->count);

        $plainSource = new class(['item']) extends \ArrayObject {
            public ?string $nickname = null;
        };

        $this->assertNull($mapper->map($plainSource, DirectAccessPlainTarget::class)->nickname);
    }

    public function testWriteOnlyVirtualSourcePropertyIsSkippedWithoutPropertyAccessor()
    {
        $mapper = new ObjectMapper();

        $this->assertSame('none', $mapper->map(new WriteOnlyVirtualPropertySource())->nickname);
        $this->assertSame('none', $mapper->map(new WriteOnlyVirtualPropertySource(), WriteOnlyVirtualPropertyConstructorTarget::class)->nickname);
    }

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

    public function testEachTargetGetsItsOwnInstanceOfTheObjectsCreatedInConstructorDefaults()
    {
        $mapper = new ObjectMapper();
        $first = $mapper->map(new OrderInput());
        $second = $mapper->map(new OrderInput());

        $this->assertNotSame($first->options, $second->options);
        $this->assertNotSame($first->history['options'], $second->history['options']);
        $this->assertSame(OrderStatus::Pending, $second->status);
    }

    public function testMappingTheSameSourceTwiceReturnsDifferentObjects()
    {
        $mapper = new ObjectMapper();
        $source = new MemberSource('Ann');

        $this->assertNotSame($mapper->map($source), $mapper->map($source));
    }
}
