CHANGELOG
=========

8.3
---

 * Pass a `MapEntityContext` as third argument to the closures of `#[MapEntity]`, giving access to the current user
 * Deprecate the `getName()` methods of `UuidType`, `UlidType`, `DatePointType`, `DayPointType` and `TimePointType`, use their `NAME` constants instead
 * Deprecate `AbstractUidType::requiresSQLCommentHint()` without replacement, as it is not used by Doctrine DBAL 4
 * Add `DoctrineResetPasswordRequestStorage` and `ResetPasswordDoctrineSchemaListener` to store the reset password requests in a database table

8.2
---

 * Add the `IterableToArrayCollection` transform for the ObjectMapper component
 * Throw a `ConstraintDefinitionException` when a field checked by `UniqueEntity` holds an array or is a to-many association
 * Allow using closures with the `#[MapEntity]` attribute
 * Deprecate `DoctrineCloseConnectionMiddleware` and `DoctrineOpenTransactionLoggerMiddleware`, use `DoctrineDbalCloseConnectionMiddleware` and `DoctrineDbalOpenTransactionLoggerMiddleware` instead
 * Add `DoctrineDbalPingConnectionMiddleware` to ping DBAL connections without requiring the ORM
 * Add `DoctrineDbalTransactionMiddleware` to wrap all handlers in a single DBAL transaction without requiring the ORM
 * Map `DatePoint` properties to the `date_point` Doctrine type, so schema tools detect them without an explicit `type`
 * Load a list of entities into `array`-typed controller and command arguments with `#[MapEntity]`, using `findBy()`
 * Add the `EntityExists` constraint for validating that a value references an existing entity
 * Add `CollectionDenormalizer` to denormalize arrays into Doctrine collections
 * Add `before` and `after` to the `doctrine.event_listener` tag to order listeners
 * Add `MessengerInboxDoctrineSchemaListener` to add the tables of the Messenger inboxes to the Doctrine schema

8.1
---

 * Add option `uid_format` to `EntityType`
 * Deprecate setting an `$aliasMap` in `RegisterMappingsPass`; namespace aliases are no longer supported in Doctrine

8.0
---

 * Remove support for auto-mapping Doctrine entities to controller arguments; use explicit mapping instead
 * Make `ProxyCacheWarmer` class `final`
 * Remove `AbstractDoctrineExtension`, the code is incorporated into the extension classes of Doctrine bundles

7.4
---

 * Deprecate `UniqueEntity::getRequiredOptions()` and `UniqueEntity::getDefaultOption()`
 * Use a single table named `schema_subscriber_check_` in schema listeners to detect same database connections
 * Add support for `Symfony\Component\Clock\DatePoint` as `DayPointType` and `TimePointType` Doctrine type
 * Deprecate the `AbstractDoctrineExtension` class; its code is incorporated into the extension classes of Doctrine bundles

7.3
---

 * Reset the manager registry using native lazy objects when applicable
 * Deprecate the `DoctrineExtractor::getTypes()` method, use `DoctrineExtractor::getType()` instead
 * Add support for `Symfony\Component\Clock\DatePoint` as `DatePointType` Doctrine type
 * Improve exception message when `EntityValueResolver` gets no mapping information
 * Add type aliases support to `EntityValueResolver`

7.2
---

 * Accept `ReadableCollection` in `CollectionToArrayTransformer`

7.1
---

 * Allow `EntityValueResolver` to return a list of entities
 * Add support for auto-closing idle connections
 * Allow validating every class against `UniqueEntity` constraint
 * Deprecate auto-mapping of entities in favor of mapped route parameters

7.0
---

 * Remove `DoctrineDbalCacheAdapterSchemaSubscriber`, use `DoctrineDbalCacheAdapterSchemaListener` instead
 * Remove `MessengerTransportDoctrineSchemaSubscriber`, use `MessengerTransportDoctrineSchemaListener` instead
 * Remove `RememberMeTokenProviderDoctrineSchemaSubscriber`, use `RememberMeTokenProviderDoctrineSchemaListener` instead
 * Remove `DbalLogger`, use a middleware instead
 * Remove `DoctrineDataCollector::addLogger()`, use a `DebugDataHolder` instead
 * Remove `ContainerAwareLoader`, use dependency injection in your fixtures instead
 * `ContainerAwareEventManager::getListeners()` must be called with an event name
 * DoctrineBridge now requires `doctrine/event-manager:^2`
 * Add parameter `$isSameDatabase` to `DoctrineTokenProvider::configureSchema()`

6.4
---

 * [BC BREAK] Add argument `$buildDir` to `ProxyCacheWarmer::warmUp()`
 * [BC BREAK] Add return type-hints to `EntityFactory`
 * Deprecate `DbalLogger`, use a middleware instead
 * Deprecate not constructing `DoctrineDataCollector` with an instance of `DebugDataHolder`
 * Deprecate `DoctrineDataCollector::addLogger()`, use a `DebugDataHolder` instead
 * Deprecate `ContainerAwareLoader`, use dependency injection in your fixtures instead
 * Always pass the `Request` object to `EntityValueResolver`'s expression
 * [BC BREAK] Change argument `$lastUsed` of `DoctrineTokenProvider::updateToken()` to accept `DateTimeInterface`

6.3
---

 * Deprecate passing Doctrine subscribers to `ContainerAwareEventManager` class, use listeners instead
 * Add `AbstractSchemaListener`, `LockStoreSchemaListener` and `PdoSessionHandlerSchemaListener`
 * Deprecate `DoctrineDbalCacheAdapterSchemaSubscriber` in favor of `DoctrineDbalCacheAdapterSchemaListener`
 * Deprecate `MessengerTransportDoctrineSchemaSubscriber` in favor of `MessengerTransportDoctrineSchemaListener`
 * Deprecate `RememberMeTokenProviderDoctrineSchemaSubscriber` in favor of `RememberMeTokenProviderDoctrineSchemaListener`
 * Add optional parameter `$isSameDatabase` to `DoctrineTokenProvider::configureSchema()`

6.2
---

 * Add `#[MapEntity]` with its corresponding `EntityValueResolver`
 * Add `NAME` constant to `UlidType` and `UuidType`

6.0
---

 * Remove `DoctrineTestHelper` and `TestRepositoryFactory`

5.4
---

 * Add `DoctrineOpenTransactionLoggerMiddleware` to log when a transaction has been left open
 * Deprecate `PdoCacheAdapterDoctrineSchemaSubscriber` and add `DoctrineDbalCacheAdapterSchemaSubscriber` instead
 * `UniqueEntity` constraint retrieves a maximum of two entities if the default repository method is used.
 * Add support for the newer bundle structure to `AbstractDoctrineExtension::loadMappingInformation()`
 * Add argument `$bundleDir` to `AbstractDoctrineExtension::getMappingDriverBundleConfigDefaults()`
 * Add argument `$bundleDir` to `AbstractDoctrineExtension::getMappingResourceConfigDirectory()`

5.3
---

 * Deprecate `UserLoaderInterface::loadUserByUsername()` in favor of `UserLoaderInterface::loadUserByIdentifier()
 * Deprecate `DoctrineTestHelper` and `TestRepositoryFactory`
 * [BC BREAK] Remove `UuidV*Generator` classes
 * Add `UuidGenerator`
 * Add support for the new security-core `TokenVerifierInterface` in `DoctrineTokenProvider`, fixing parallel requests handling in remember-me

5.2.0
-----

 * added support for symfony/uid as `UlidType` and `UuidType` as Doctrine types
 * added `UlidGenerator`, `UuidV1Generator`, `UuidV4Generator` and `UuidV6Generator`

5.0.0
-----

 * the `getMetadataDriverClass()` method is abstract and must be implemented by class extending `AbstractDoctrineExtension`
 * passing an `IdReader` to the `DoctrineChoiceLoader` when the query cannot be optimized with single id field, throws an exception; pass `null` instead
 * not explicitly passing an instance of `IdReader` to `DoctrineChoiceLoader` when it can optimize single id field, will not apply any optimization
 * `DoctrineExtractor` now requires an `EntityManagerInterface` on instantiation

4.4.0
-----

 * [BC BREAK] using null as `$classValidatorRegexp` value in `DoctrineLoader::__construct` will not enable auto-mapping for all classes anymore, use `'{.*}'` instead.
 * added `DoctrineClearEntityManagerWorkerSubscriber`
 * deprecated `RegistryInterface`, use `Doctrine\Persistence\ManagerRegistry`
 * added support for invokable event listeners
 * added `getMetadataDriverClass` method to deprecate class parameters in service configuration files

4.3.0
-----

 * changed guessing of DECIMAL to set the `input` option of `NumberType` to string
 * deprecated not passing an `IdReader` to the `DoctrineChoiceLoader` when query can be optimized with a single id field
 * deprecated passing an `IdReader` to the `DoctrineChoiceLoader` when entities have a composite id
 * added two Messenger middleware: `DoctrinePingConnectionMiddleware` and `DoctrineCloseConnectionMiddleware`

4.2.0
-----

 * deprecated injecting `ClassMetadataFactory` in `DoctrineExtractor`,
   an instance of `EntityManagerInterface` should be injected instead
 * added support for `simple_array` type
 * the `DoctrineTransactionMiddlewareFactory` class has been removed

4.1.0
-----

 * added support for datetime immutable types in form type guesser

4.0.0
-----

 * the first constructor argument of the `DoctrineChoiceLoader` class must be
   an `ObjectManager` implementation
 * removed the `MergeDoctrineCollectionListener::onBind()` method
 * trying to reset a non-lazy manager service using the `ManagerRegistry::resetService()`
   method throws an exception
 * removed the `DoctrineParserCache` class

3.4.0
-----

 * added support for doctrine/dbal v2.6 types
 * added cause of UniqueEntity constraint violation
 * deprecated `DbalSessionHandler` and `DbalSessionHandlerSchema` in favor of
   `Symfony\Component\HttpFoundation\Session\Storage\Handler\PdoSessionHandler`

3.1.0
-----

 * added "{{ value }}" message placeholder to UniqueEntityValidator
 * deprecated `MergeDoctrineCollectionListener::onBind` in favor of
   `MergeDoctrineCollectionListener::onSubmit`
 * deprecated passing `ChoiceListFactoryInterface` as first argument of
   `DoctrineChoiceLoader`'s constructor

3.0.0
-----

 * removed `EntityChoiceList`
 * removed `$manager` (2nd) and `$class` (3th) arguments of `ORMQueryBuilderLoader`
 * removed passing a query builder closure to `ORMQueryBuilderLoader`
 * removed `loader` and `property` options of the `DoctrineType`

2.8.0
-----

 * deprecated using the entity provider with a Doctrine repository implementing UserProviderInterface
 * added UserLoaderInterface for loading users through Doctrine.

2.7.0
-----

 * added DoctrineChoiceLoader
 * deprecated EntityChoiceList
 * deprecated passing a query builder closure to ORMQueryBuilderLoader
 * deprecated $manager and $em arguments of ORMQueryBuilderLoader
 * added optional arguments $propertyAccessor and $choiceListFactory to DoctrineOrmExtension constructor
 * deprecated "loader" and "property" options of DoctrineType

2.4.0
-----

 * deprecated DoctrineOrmTestCase class

2.2.0
-----

 * added an optional PropertyAccessorInterface parameter to DoctrineType,
   EntityType and EntityChoiceList

2.1.0
-----

 * added a default implementation of the ManagerRegistry
 * added a session storage for Doctrine DBAL
 * DoctrineOrmTypeGuesser now guesses "collection" for array Doctrine type
 * DoctrineType now caches its choice lists in order to improve performance
 * DoctrineType now uses ManagerRegistry::getManagerForClass() if the option "em" is not set
 * UniqueEntity validation constraint now accepts a "repositoryMethod" option that will be used to check for uniqueness instead of the default "findBy"
 * [BC BREAK] the DbalLogger::log() visibility has been changed from public to
   protected
