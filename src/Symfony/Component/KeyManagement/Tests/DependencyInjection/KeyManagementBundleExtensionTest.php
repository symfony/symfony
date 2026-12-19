<?php

/*
 * This file is part of the Symfony package.
 *
 * (c) Fabien Potencier <fabien@symfony.com>
 *
 * For the full copyright and license information, please view the LICENSE
 * file that was distributed with this source code.
 */

namespace Symfony\Component\KeyManagement\Tests\DependencyInjection;

use Doctrine\Bundle\DoctrineBundle\Dbal\TypeProviderGlobalFallback;
use Doctrine\Bundle\DoctrineBundle\DoctrineBundle;
use Doctrine\DBAL\Types\Type;
use Doctrine\ORM\Mapping\Entity;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\Attributes\PreserveGlobalState;
use PHPUnit\Framework\Attributes\RunInSeparateProcess;
use PHPUnit\Framework\Attributes\TestWith;
use PHPUnit\Framework\TestCase;
use Symfony\Bridge\Doctrine\SchemaListener\AbstractSchemaListener;
use Symfony\Component\DependencyInjection\Argument\LazyProxyArgument;
use Symfony\Component\DependencyInjection\Argument\ServiceLocatorArgument;
use Symfony\Component\DependencyInjection\Argument\TaggedIteratorArgument;
use Symfony\Component\DependencyInjection\ChildDefinition;
use Symfony\Component\DependencyInjection\ContainerBuilder;
use Symfony\Component\DependencyInjection\ContainerInterface;
use Symfony\Component\DependencyInjection\Definition;
use Symfony\Component\DependencyInjection\Exception\InvalidArgumentException;
use Symfony\Component\DependencyInjection\Exception\LogicException;
use Symfony\Component\DependencyInjection\Loader\ClosureLoader;
use Symfony\Component\DependencyInjection\Parameter;
use Symfony\Component\DependencyInjection\ParameterBag\EnvPlaceholderParameterBag;
use Symfony\Component\DependencyInjection\Reference;
use Symfony\Component\KeyManagement\Base64UrlSafe;
use Symfony\Component\KeyManagement\BlindIndex;
use Symfony\Component\KeyManagement\BlindIndexInterface;
use Symfony\Component\KeyManagement\Bridge\AwsKms\AwsKmsFactory;
use Symfony\Component\KeyManagement\Bridge\AzureKeyVault\AzureKeyVaultFactory;
use Symfony\Component\KeyManagement\Bridge\DoctrineDbal\DataKeyStore;
use Symfony\Component\KeyManagement\Bridge\DoctrineDbal\EncryptedType;
use Symfony\Component\KeyManagement\Bridge\DoctrineOrm\EventListener\BlindIndexListener;
use Symfony\Component\KeyManagement\Bridge\DoctrineOrm\EventListener\EncryptedColumnListener;
use Symfony\Component\KeyManagement\Bridge\DoctrineOrm\SchemaListener\DataKeyStoreSchemaListener;
use Symfony\Component\KeyManagement\Bridge\Flysystem\FlysystemKmsFactory;
use Symfony\Component\KeyManagement\Bridge\GoogleCloudKms\GoogleCloudKmsFactory;
use Symfony\Component\KeyManagement\Bridge\HashiCorpVault\TransitKmsFactory;
use Symfony\Component\KeyManagement\Bridge\Kmip\KmipKms;
use Symfony\Component\KeyManagement\Bridge\Kmip\KmipKmsFactory;
use Symfony\Component\KeyManagement\Bridge\Scaleway\ScalewayKmsFactory;
use Symfony\Component\KeyManagement\CompositeKms;
use Symfony\Component\KeyManagement\DataKeyGeneratorInterface;
use Symfony\Component\KeyManagement\DataKeyStoreInterface;
use Symfony\Component\KeyManagement\Debug\TraceableDataKeyStore;
use Symfony\Component\KeyManagement\Debug\TraceableEnvelopeEncrypter;
use Symfony\Component\KeyManagement\Debug\TraceableKms;
use Symfony\Component\KeyManagement\DecrypterInterface;
use Symfony\Component\KeyManagement\EncrypterInterface;
use Symfony\Component\KeyManagement\EnvelopeDecrypterInterface;
use Symfony\Component\KeyManagement\EnvelopeEncrypterInterface;
use Symfony\Component\KeyManagement\Factory\KmsFactoryInterface;
use Symfony\Component\KeyManagement\KeyManagementBundle;
use Symfony\Component\KeyManagement\RewrappableDataKeyStoreInterface;
use Symfony\Component\KeyManagement\Tests\Fixtures\Entity\Speaker;
use Symfony\Component\Serializer\Normalizer\DenormalizerInterface;

class KeyManagementBundleExtensionTest extends TestCase
{
    #[DataProvider('provideCommandIds')]
    public function testCommandIsWiredWithTaggedLocator(string $serviceId)
    {
        $container = $this->createContainerFromClosure(static function (ContainerBuilder $container) {
            $container->loadFromExtension('key_management', []);
        });

        $this->assertTrue($container->hasDefinition($serviceId));

        $locator = $container->getDefinition($serviceId)->getArgument(0);
        $this->assertInstanceOf(ServiceLocatorArgument::class, $locator);

        $iterator = $locator->getTaggedIteratorArgument();
        $this->assertInstanceOf(TaggedIteratorArgument::class, $iterator);
        $this->assertSame('key_management.client', $iterator->getTag());
        $this->assertSame('key', $iterator->getIndexAttribute());
    }

    public static function provideCommandIds(): iterable
    {
        yield ['console.command.key_management_encrypt'];
        yield ['console.command.key_management_decrypt'];
        yield ['console.command.key_management_generate_data_key'];
    }

    #[DataProvider('provideHttpFactoryIds')]
    public function testAnHttpFactoryGetsTheApplicationHttpClient(string $serviceId)
    {
        $container = $this->createContainerFromClosure(static function (ContainerBuilder $container) {
            $container->loadFromExtension('key_management', []);
        });

        if (!$container->hasDefinition($serviceId)) {
            $this->markTestSkipped(\sprintf('"%s" is not installed.', $serviceId));
        }

        $client = $container->getDefinition($serviceId)->getArgument(0);
        $this->assertInstanceOf(Reference::class, $client);
        $this->assertSame('http_client', (string) $client);
        $this->assertSame(ContainerInterface::NULL_ON_INVALID_REFERENCE, $client->getInvalidBehavior());
    }

    public static function provideHttpFactoryIds(): iterable
    {
        yield 'hashicorp vault' => ['key_management.factory.hashicorp_vault_transit'];
        yield 'azure' => ['key_management.factory.azure_key_vault'];
        yield 'google cloud' => ['key_management.factory.google_cloud_kms'];
        yield 'aws' => ['key_management.factory.aws_kms'];
        yield 'scaleway' => ['key_management.factory.scaleway'];
    }

    #[DataProvider('provideOptionalServices')]
    public function testAnOptionalServiceNamesThePackageItNeeds(string $serviceId, array $expectedTag)
    {
        $container = $this->createContainerFromClosure(static function (ContainerBuilder $container) {
            // the blind index listener is dropped when the application registers no index at all
            $container->register('app.email_index', BlindIndex::class)->setAutoconfigured(true)->addTag('key_management.blind_index', ['index' => 'email']);
            $container->loadFromExtension('key_management', []);
        });

        if (!$container->hasDefinition($serviceId)) {
            $this->markTestSkipped(\sprintf('"%s" is not installed.', $expectedTag['package'] ?? $expectedTag['class']));
        }

        $this->assertSame([$expectedTag], $container->getDefinition($serviceId)->getTag('container.remove_if_missing'));
    }

    public static function provideOptionalServices(): iterable
    {
        $parents = ['symfony/key-management'];

        yield 'flysystem' => ['key_management.factory.flysystem', ['class' => FlysystemKmsFactory::class, 'package' => 'symfony/flysystem-key-management', 'parent_packages' => $parents]];
        yield 'hashicorp vault' => ['key_management.factory.hashicorp_vault_transit', ['class' => TransitKmsFactory::class, 'package' => 'symfony/hashicorp-vault-key-management', 'parent_packages' => $parents]];
        yield 'aws' => ['key_management.factory.aws_kms', ['class' => AwsKmsFactory::class, 'package' => 'symfony/aws-key-management', 'parent_packages' => $parents]];
        yield 'azure' => ['key_management.factory.azure_key_vault', ['class' => AzureKeyVaultFactory::class, 'package' => 'symfony/azure-keyvault-key-management', 'parent_packages' => $parents]];
        yield 'google cloud' => ['key_management.factory.google_cloud_kms', ['class' => GoogleCloudKmsFactory::class, 'package' => 'symfony/google-cloud-key-management', 'parent_packages' => $parents]];
        yield 'scaleway' => ['key_management.factory.scaleway', ['class' => ScalewayKmsFactory::class, 'package' => 'symfony/scaleway-key-management', 'parent_packages' => $parents]];
        yield 'kmip' => ['key_management.factory.kmip', ['class' => KmipKmsFactory::class, 'package' => 'symfony/kmip-key-management', 'parent_packages' => $parents]];
        yield 'blind index listener' => ['key_management.blind_index_listener', ['class' => BlindIndexListener::class, 'package' => 'symfony/doctrine-orm-key-management', 'parent_packages' => $parents]];
        yield 'encrypted column listener' => ['key_management.encrypted_column_listener', ['class' => EncryptedColumnListener::class, 'package' => 'symfony/doctrine-orm-key-management', 'parent_packages' => $parents]];
        yield 'envelope normalizer' => ['serializer.normalizer.key_management_envelope', ['class' => DenormalizerInterface::class]];
    }

    public function testTheRewrapCommandGetsTheStoreAndTheClients()
    {
        $container = $this->createContainerFromClosure(static function (ContainerBuilder $container) {
            $container->loadFromExtension('key_management', []);
        });

        $arguments = $container->getDefinition('console.command.key_management_rewrap_data_keys')->getArguments();
        $this->assertSame('key_management.store', (string) $arguments[0]);
        $this->assertSame('.key_management.store.clients', (string) $arguments[1]);
    }

    public function testFlysystemFactoryIsWiredWithTaggedLocator()
    {
        if (!class_exists(FlysystemKmsFactory::class)) {
            $this->markTestSkipped('symfony/flysystem-key-management is not installed.');
        }

        $container = $this->createContainerFromClosure(static function (ContainerBuilder $container) {
            $container->loadFromExtension('key_management', ['clients' => 'sodium://?keys[app]=Q0VkRUNVTk5VTkRJVUVDU1U=']);
        });

        $locator = $container->getDefinition('key_management.factory.flysystem')->getArgument(0);
        $this->assertInstanceOf(ServiceLocatorArgument::class, $locator);

        $iterator = $locator->getTaggedIteratorArgument();
        $this->assertSame('key_management.flysystem', $iterator->getTag());
        $this->assertSame('key', $iterator->getIndexAttribute());
        $this->assertSame([['method' => 'reset']], $container->getDefinition('key_management.factory.flysystem')->getTag('kernel.reset'));
    }

    public function testClientCanBeAServiceTheApplicationRegistered()
    {
        $container = $this->createContainerFromClosure(static function (ContainerBuilder $container) {
            $container->register('app.my_kms', \stdClass::class);
            $container->loadFromExtension('key_management', ['clients' => ['legacy' => 'service://app.my_kms']]);
        });

        $definition = $container->getDefinition('key_management.legacy');
        $this->assertSame('current', $definition->getFactory(), 'the client is taken as it is instead of being built from a DSN.');
        $this->assertSame('app.my_kms', (string) $definition->getArgument(0)[0]);
        $this->assertSame([['key' => 'legacy']], $definition->getTag('key_management.client'));

        $this->assertSame('key_management.legacy', (string) $container->getDefinition('key_management.envelope_encrypter.legacy')->getArgument(0));
        $this->assertSame('key_management.legacy', (string) $container->getAlias(EncrypterInterface::class.' $legacyKms'));
        $this->assertSame('key_management.legacy', (string) $container->getAlias(EncrypterInterface::class), 'the only client registered is the default one, wherever it comes from.');
    }

    public function testAllowedKeyIdsArePassedToTheEnvelopeEncrypters()
    {
        $container = $this->createContainerFromClosure(static function (ContainerBuilder $container) {
            $container->loadFromExtension('key_management', [
                'clients' => ['app' => 'sodium://?keys[app]=AAAA'],
                'allowed_key_ids' => ['arn:aws:kms:eu-west-1:111122223333:key/1234'],
            ]);
        });

        $this->assertSame(['arn:aws:kms:eu-west-1:111122223333:key/1234'], $container->getDefinition('key_management.envelope_encrypter.app')->getArgument(1));
    }

    public function testAllowedKeyIdsAreOptional()
    {
        $container = $this->createContainerFromClosure(static function (ContainerBuilder $container) {
            $container->loadFromExtension('key_management', [
                'clients' => ['app' => 'sodium://?keys[app]=AAAA'],
            ]);
        });

        $this->assertCount(1, $container->getDefinition('key_management.envelope_encrypter.app')->getArguments());
    }

    public function testClientAsAServiceRequiresAServiceId()
    {
        $this->expectException(InvalidArgumentException::class);
        $this->expectExceptionMessage('The DSN of the KMS client "legacy" must name a service id after "service://".');

        $this->createContainerFromClosure(static function (ContainerBuilder $container) {
            $container->loadFromExtension('key_management', ['clients' => ['legacy' => 'service://']]);
        });
    }

    public function testClientFromAnEnvVarIsAlwaysBuiltFromADsn()
    {
        $container = $this->createContainerFromClosure(static function (ContainerBuilder $container) {
            $container->loadFromExtension('key_management', ['clients' => ['app' => '%env(KMS_DSN)%']]);
        });

        $factory = $container->getDefinition('key_management.app')->getFactory();
        $this->assertSame('key_management.factory', (string) $factory[0]);
        $this->assertSame('fromString', $factory[1]);
    }

    public function testFactoryTheApplicationRegistersIsAutoconfigured()
    {
        $container = $this->createContainerFromClosure(static function (ContainerBuilder $container) {
            $container->loadFromExtension('key_management', ['clients' => ['app' => 'sodium://?keys[app]=Q0VkRUNVTk5VTkRJVUVDU1U=']]);
        });

        $autoconfigured = $container->getAutoconfiguredInstanceof();
        $this->assertArrayHasKey(KmsFactoryInterface::class, $autoconfigured);
        $this->assertSame(['key_management.factory' => [[]]], $autoconfigured[KmsFactoryInterface::class]->getTags(), 'a backend the application brings extends the schemes a DSN can use without being tagged by hand.');
    }

    public function testStoreConfigCreatesTheStoreAndItsEncrypter()
    {
        if (!class_exists(DataKeyStore::class)) {
            $this->markTestSkipped('symfony/doctrine-dbal-key-management is not installed.');
        }

        $container = $this->createContainerFromClosure(static function (ContainerBuilder $container) {
            $container->register('app.dbal', \stdClass::class);
            $container->loadFromExtension('key_management', [
                'clients' => ['app' => 'sodium://?keys[app]=AAAA'],
                'store' => [
                    'connection' => 'app.dbal',
                    'client' => 'app',
                    'key_id' => 'alias/app-key',
                    'table' => 'deks',
                    'max_age' => 3600,
                ],
            ]);
        });

        $this->assertTrue($container->hasDefinition('key_management.store'));
        $arguments = $container->getDefinition('key_management.store')->getArguments();
        $this->assertSame('app.dbal', (string) $arguments[0]);
        $this->assertSame('.key_management.store.clients', (string) $arguments[1]);
        $this->assertSame('app', $arguments[2]);
        $this->assertSame('alias/app-key', $arguments[3]);
        $this->assertEquals(new Parameter('kernel.secret'), $arguments[4]);
        $this->assertSame('deks', $arguments[5]);
        $this->assertSame(3600, $arguments[7]);
        $this->assertSame('clock', (string) $arguments[8]);
        $this->assertSame(ContainerInterface::NULL_ON_INVALID_REFERENCE, $arguments[8]->getInvalidBehavior());
        $this->assertFalse($arguments[9], 'a store wraps under no authenticated data unless the deployment states that its backend enforces some.');
        $this->assertSame([['method' => 'forget']], $container->getDefinition('key_management.store')->getTag('kernel.reset'), 'the retained plaintexts must not survive a unit of work in a long-running process.');

        $encrypter = $container->getDefinition('key_management.stored_envelope_encrypter')->getArguments();
        $this->assertSame('key_management.store', (string) $encrypter[0]);
        $this->assertNull($encrypter[1], 'a payload carrying its own data key bypasses the store, so reading one is asked for rather than inherited from having a default client.');

        $rewrap = $container->getDefinition('console.command.key_management_rewrap_data_keys')->getArguments();
        $this->assertSame('app', $rewrap[2]);
        $this->assertSame('alias/app-key', $rewrap[3]);
    }

    public function testAStoreWithoutASecretIsReportedWhenTheContainerIsCompiled()
    {
        if (!class_exists(DataKeyStore::class)) {
            $this->markTestSkipped('symfony/doctrine-dbal-key-management is not installed.');
        }

        $this->expectException(LogicException::class);
        $this->expectExceptionMessage('The "key_management.store" needs a secret to authenticate its data keys: set "key_management.store.secret", or define the "kernel.secret" parameter, for example with "framework.secret".');

        $this->createContainerFromClosure(static function (ContainerBuilder $container) {
            $container->getParameterBag()->remove('kernel.secret');
            $container->register('app.dbal', \stdClass::class);
            $container->loadFromExtension('key_management', [
                'clients' => ['app' => 'sodium://?keys[app]=Q0VkRUNVTk5VTkRJVUVDU1U='],
                'store' => ['connection' => 'app.dbal', 'client' => 'app', 'key_id' => 'app'],
            ]);
        });
    }

    public function testAStoreSecretMakesTheKernelSecretUnnecessary()
    {
        if (!class_exists(DataKeyStore::class)) {
            $this->markTestSkipped('symfony/doctrine-dbal-key-management is not installed.');
        }

        $container = $this->createContainerFromClosure(static function (ContainerBuilder $container) {
            $container->getParameterBag()->remove('kernel.secret');
            $container->register('app.dbal', \stdClass::class);
            $container->loadFromExtension('key_management', [
                'clients' => ['app' => 'sodium://?keys[app]=Q0VkRUNVTk5VTkRJVUVDU1U='],
                'store' => ['connection' => 'app.dbal', 'client' => 'app', 'key_id' => 'app', 'secret' => 'store-secret'],
            ]);
        });

        $this->assertSame(['store-secret'], $container->getDefinition('key_management.store')->getArgument(4));
    }

    public function testTheStoreSecretCanBeRotated()
    {
        if (!class_exists(DataKeyStore::class)) {
            $this->markTestSkipped('symfony/doctrine-dbal-key-management is not installed.');
        }

        $container = $this->createContainerFromClosure(static function (ContainerBuilder $container) {
            $container->register('app.dbal', \stdClass::class);
            $container->loadFromExtension('key_management', [
                'clients' => ['app' => 'sodium://?keys[app]=Q0VkRUNVTk5VTkRJVUVDU1U='],
                'store' => ['connection' => 'app.dbal', 'client' => 'app', 'key_id' => 'app', 'secret' => ['new', 'old']],
            ]);
        });

        $this->assertSame(['new', 'old'], $container->getDefinition('key_management.store')->getArgument(4));
    }

    public function testASingleStoreSecretIsAccepted()
    {
        if (!class_exists(DataKeyStore::class)) {
            $this->markTestSkipped('symfony/doctrine-dbal-key-management is not installed.');
        }

        $container = $this->createContainerFromClosure(static function (ContainerBuilder $container) {
            $container->register('app.dbal', \stdClass::class);
            $container->loadFromExtension('key_management', [
                'clients' => ['app' => 'sodium://?keys[app]=Q0VkRUNVTk5VTkRJVUVDU1U='],
                'store' => ['connection' => 'app.dbal', 'client' => 'app', 'key_id' => 'app', 'secret' => 'store-secret'],
            ]);
        });

        $this->assertSame(['store-secret'], $container->getDefinition('key_management.store')->getArgument(4));
    }

    public function testAnUnknownAllowedStoreClientIsRejected()
    {
        if (!class_exists(DataKeyStore::class)) {
            $this->markTestSkipped('symfony/doctrine-dbal-key-management is not installed.');
        }

        $this->expectException(LogicException::class);
        $this->expectExceptionMessage('The KMS client "missing" set in "key_management.store.allowed_clients" is not registered');

        $this->createContainerFromClosure(static function (ContainerBuilder $container) {
            $container->register('app.dbal', \stdClass::class);
            $container->loadFromExtension('key_management', [
                'clients' => ['app' => 'sodium://?keys[app]=Q0VkRUNVTk5VTkRJVUVDU1U='],
                'store' => ['client' => 'app', 'key_id' => 'app', 'allowed_clients' => ['missing']],
            ]);
        });
    }

    public function testReadingSelfContainedPayloadsNeedsAClientToReadThemWith()
    {
        if (!class_exists(DataKeyStore::class)) {
            $this->markTestSkipped('symfony/doctrine-dbal-key-management is not installed.');
        }

        $this->expectException(LogicException::class);
        $this->expectExceptionMessage('The "key_management.store.read_self_contained" option needs a client to read those payloads with');

        $this->createContainerFromClosure(static function (ContainerBuilder $container) {
            $container->register('app.dbal', \stdClass::class);
            $container->loadFromExtension('key_management', [
                'clients' => ['app' => 'sodium://?keys[app]=AAAA', 'other' => 'sodium://?keys[other]=AAAA'],
                'store' => ['connection' => 'app.dbal', 'client' => 'app', 'key_id' => 'alias/app-key', 'read_self_contained' => true],
            ]);
        });
    }

    public function testTheStoreIsToldToBindItsWrappingContextWhenAsked()
    {
        if (!class_exists(DataKeyStore::class)) {
            $this->markTestSkipped('symfony/doctrine-dbal-key-management is not installed.');
        }

        $container = $this->createContainerFromClosure(static function (ContainerBuilder $container) {
            $container->register('app.dbal', \stdClass::class);
            $container->loadFromExtension('key_management', [
                'clients' => ['app' => 'sodium://?keys[app]=AAAA'],
                'store' => [
                    'connection' => 'app.dbal',
                    'client' => 'app',
                    'key_id' => 'alias/app-key',
                    'bind_wrapping_context' => true,
                ],
            ]);
        });

        $this->assertTrue($container->getDefinition('key_management.store')->getArgument(9));
    }

    public function testStoreBringsTheListenerThatPutsItsTableInTheSchema()
    {
        if (!class_exists(AbstractSchemaListener::class) || !class_exists(DataKeyStoreSchemaListener::class)) {
            $this->markTestSkipped('symfony/doctrine-orm-key-management is not installed.');
        }

        $container = $this->createContainerFromClosure(static function (ContainerBuilder $container) {
            $container->register('app.dbal', \stdClass::class);
            $container->loadFromExtension('key_management', [
                'clients' => ['app' => 'sodium://?keys[app]=Q0VkRUNVTk5VTkRJVUVDU1U='],
                'store' => ['connection' => 'app.dbal', 'client' => 'app', 'key_id' => 'alias/app-key'],
            ]);
        });

        $definition = $container->getDefinition('key_management.store.schema_listener');

        $this->assertSame(DataKeyStoreSchemaListener::class, $definition->getClass());
        $this->assertSame([['event' => 'postGenerateSchema']], $definition->getTag('doctrine.event_listener'));
        $this->assertSame(['key_management.store'], array_map(strval(...), $definition->getArgument(0)->getValues()));
    }

    public function testStoreRotatesOnTheDefaultAgeWhenTheConfigurationIsSilent()
    {
        if (!class_exists(DataKeyStore::class)) {
            $this->markTestSkipped('symfony/doctrine-dbal-key-management is not installed.');
        }

        $container = $this->createContainerFromClosure(static function (ContainerBuilder $container) {
            $container->register('app.dbal', \stdClass::class);
            $container->loadFromExtension('key_management', [
                'clients' => ['app' => 'sodium://?keys[app]=Q0VkRUNVTk5VTkRJVUVDU1U='],
                'store' => ['connection' => 'app.dbal', 'client' => 'app', 'key_id' => 'alias/app-key'],
            ]);
        });

        $this->assertSame(DataKeyStore::DEFAULT_MAX_AGE_SECONDS, $container->getDefinition('key_management.store')->getArgument(7));
    }

    public function testStoreNeverRotatesWhenTheMaxAgeIsNull()
    {
        if (!class_exists(DataKeyStore::class)) {
            $this->markTestSkipped('symfony/doctrine-dbal-key-management is not installed.');
        }

        $container = $this->createContainerFromClosure(static function (ContainerBuilder $container) {
            $container->register('app.dbal', \stdClass::class);
            $container->loadFromExtension('key_management', [
                'clients' => ['app' => 'sodium://?keys[app]=Q0VkRUNVTk5VTkRJVUVDU1U='],
                'store' => ['connection' => 'app.dbal', 'client' => 'app', 'key_id' => 'alias/app-key', 'max_age' => null],
            ]);
        });

        $this->assertNull($container->getDefinition('key_management.store')->getArgument(7));
    }

    public function testWithoutAStoreRegistersNoSchemaListener()
    {
        $container = $this->createContainerFromClosure(static function (ContainerBuilder $container) {
            $container->loadFromExtension('key_management', ['clients' => ['app' => 'sodium://?keys[app]=Q0VkRUNVTk5VTkRJVUVDU1U=']]);
        });

        $this->assertFalse($container->hasDefinition('key_management.store.schema_listener'));
    }

    public function testBringsTheListenerFillingTheBlindIndexColumns()
    {
        if (!class_exists(BlindIndexListener::class)) {
            $this->markTestSkipped('symfony/doctrine-orm-key-management is not installed.');
        }

        $container = $this->createContainerFromClosure(static function (ContainerBuilder $container) {
            $container->register('app.email_index', BlindIndex::class)->setAutoconfigured(true)->addTag('key_management.blind_index', ['index' => 'email']);
            $container->loadFromExtension('key_management', ['clients' => ['app' => 'sodium://?keys[app]=Q0VkRUNVTk5VTkRJVUVDU1U=']]);
        });

        $definition = $container->getDefinition('key_management.blind_index_listener');

        $this->assertSame(BlindIndexListener::class, $definition->getClass());
        $this->assertSame([['event' => 'onFlush']], $definition->getTag('doctrine.event_listener'));
        $this->assertInstanceOf(Reference::class, $definition->getArgument(0), 'the pass hands the listener the blind indexes of the application.');
        $this->assertSame(['email'], array_keys($container->getDefinition((string) $definition->getArgument(0))->getArgument(0)), 'the listener reaches an index by the name its tag states.');
        $this->assertSame([['key_management.blind_index' => [[]]]], array_map(
            static fn (ChildDefinition $child): array => $child->getTags(),
            array_values(array_intersect_key($container->getAutoconfiguredInstanceof(), [BlindIndexInterface::class => true])),
        ), 'an index the application registers is tagged without being tagged by hand, so the pass asks it for its name rather than dropping the listener.');
    }

    public function testTheBlindIndexListenerGoesWhenNoIndexIsRegistered()
    {
        if (!class_exists(BlindIndexListener::class)) {
            $this->markTestSkipped('symfony/doctrine-orm-key-management is not installed.');
        }

        $container = $this->createContainerFromClosure(static function (ContainerBuilder $container) {
            $container->loadFromExtension('key_management', ['clients' => ['app' => 'sodium://?keys[app]=Q0VkRUNVTk5VTkRJVUVDU1U=']]);
        });

        $this->assertFalse($container->hasDefinition('key_management.blind_index_listener'));
    }

    public function testStoreIsWhatTheEnvelopeInterfacesResolveTo()
    {
        if (!class_exists(DataKeyStore::class)) {
            $this->markTestSkipped('symfony/doctrine-dbal-key-management is not installed.');
        }

        $container = $this->createContainerFromClosure(static function (ContainerBuilder $container) {
            $container->register('app.dbal', \stdClass::class);
            $container->loadFromExtension('key_management', [
                'clients' => ['app' => 'sodium://?keys[app]=Q0VkRUNVTk5VTkRJVUVDU1U='],
                'store' => ['connection' => 'app.dbal', 'client' => 'app', 'key_id' => 'alias/app-key'],
            ]);
        });

        $this->assertSame('key_management.store', (string) $container->getAlias(DataKeyStoreInterface::class));
        $this->assertSame('key_management.store', (string) $container->getAlias(RewrappableDataKeyStoreInterface::class));
        $this->assertSame('key_management.stored_envelope_encrypter', (string) $container->getAlias(EnvelopeEncrypterInterface::class), 'configuring a store is what makes it the encrypter the application gets.');
        $this->assertSame('key_management.stored_envelope_encrypter', (string) $container->getAlias(EnvelopeDecrypterInterface::class));
        $this->assertSame('key_management.envelope_encrypter.app', (string) $container->getAlias(EnvelopeEncrypterInterface::class.' $appEnvelopeEncrypter'), 'the per-client encrypter stays reachable under its own name.');
        $this->assertSame('key_management.stored_envelope_encrypter', (string) $container->getAlias(EnvelopeEncrypterInterface::class.' $storedEnvelopeEncrypter'));
        $this->assertTrue($container->hasAlias('.'.EnvelopeEncrypterInterface::class.' $stored'), "the store is reachable through #[Target('stored')] like any client.");
        $this->assertTrue($container->hasAlias('.'.EnvelopeDecrypterInterface::class.' $stored'));
    }

    public function testAClientCannotBeNamedAfterTheStore()
    {
        $this->expectException(LogicException::class);
        $this->expectExceptionMessage('A KMS client cannot be named "stored" while a data key store is configured');

        $this->createContainerFromClosure(static function (ContainerBuilder $container) {
            $container->register('app.dbal', \stdClass::class);
            $container->loadFromExtension('key_management', [
                'clients' => ['stored' => 'sodium://?keys[main]=Q0VkRUNVTk5VTkRJVUVDU1U='],
                'store' => ['connection' => 'app.dbal', 'client' => 'stored', 'key_id' => 'k'],
            ]);
        });
    }

    #[TestWith([false])]
    #[TestWith([true])]
    public function testProfilerTracesTheClientsAndTheirEnvelopeEncrypters(bool $debug)
    {
        $container = $this->createContainerFromClosure(static function (ContainerBuilder $container) {
            $container->register('profiler', \stdClass::class);
            $container->register('app.kms', \stdClass::class)->addTag('key_management.client', ['key' => 'tagged']);
            $container->loadFromExtension('key_management', ['clients' => ['app' => 'sodium://?keys[app]=Q0VkRUNVTk5VTkRJVUVDU1U=']]);
        }, $debug);

        $this->assertTrue($container->hasDefinition('key_management.data_collector'));
        $this->assertSame(['tagged', 'app'], $container->getDefinition('key_management.data_collector')->getArgument(0), 'a client the application tags itself is traced like a configured one.');

        $client = $container->getDefinition('debug.key_management.app');
        $this->assertSame([TraceableKms::class, 'wrap'], $client->getFactory(), 'the decorator mirrors the capabilities of the client it wraps rather than claiming them all.');
        $this->assertSame('key_management.app', $client->getDecoratedService()[0]);
        $this->assertSame('app', $client->getArgument(2));

        $encrypter = $container->getDefinition('debug.key_management.envelope_encrypter.app');
        $this->assertSame(TraceableEnvelopeEncrypter::class, $encrypter->getClass());
        $this->assertSame('key_management.envelope_encrypter.app', $encrypter->getDecoratedService()[0]);

        $this->assertSame('app.kms', $container->getDefinition('debug.app.kms')->getDecoratedService()[0]);
        $this->assertFalse($container->hasDefinition('debug.key_management.envelope_encrypter.tagged'), 'a tagged client has no envelope encrypter of its own to trace.');
    }

    #[TestWith([false])]
    #[TestWith([true])]
    public function testProfilerLeavesTheServicesAloneWhenItIsNotThere(bool $debug)
    {
        $container = $this->createContainerFromClosure(static function (ContainerBuilder $container) {
            $container->loadFromExtension('key_management', ['clients' => ['app' => 'sodium://?keys[app]=Q0VkRUNVTk5VTkRJVUVDU1U=']]);
        }, $debug);

        $this->assertFalse($container->hasDefinition('key_management.data_collector'), 'the collector goes when no profiler collects it.');
        $this->assertFalse($container->hasDefinition('debug.key_management.app'));
    }

    public function testProfilerWrapsTheDataKeyStoreInsteadOfDecoratingIt()
    {
        if (!class_exists(DataKeyStore::class)) {
            $this->markTestSkipped('symfony/doctrine-dbal-key-management is not installed.');
        }

        $container = $this->createContainerFromClosure(static function (ContainerBuilder $container) {
            $container->register('profiler', \stdClass::class);
            $container->register('app.dbal', \stdClass::class);
            $container->loadFromExtension('key_management', [
                'clients' => ['app' => 'sodium://?keys[app]=Q0VkRUNVTk5VTkRJVUVDU1U='],
                'store' => ['connection' => 'app.dbal', 'client' => 'app', 'key_id' => 'alias/app-key'],
            ]);
        }, true);

        $traced = $container->getDefinition('debug.key_management.store');
        $this->assertSame(TraceableDataKeyStore::class, $traced->getClass());
        $this->assertNull($traced->getDecoratedService(), 'decorating would move the "kernel.reset" tag onto a decorator with no forget() to offer, and the retained plaintexts would survive a unit of work.');
        $this->assertSame([['method' => 'forget']], $container->getDefinition('key_management.store')->getTag('kernel.reset'));

        $this->assertSame('debug.key_management.store', (string) $container->getAlias(DataKeyStoreInterface::class));
        $this->assertSame('key_management.store', (string) $container->getAlias(RewrappableDataKeyStoreInterface::class), 'the rewrapping half keeps resolving to the store itself.');
        $this->assertSame('debug.key_management.store', (string) $container->getDefinition('key_management.stored_envelope_encrypter')->getArgument(0));
        $this->assertSame('key_management.stored_envelope_encrypter', $container->getDefinition('debug.key_management.stored_envelope_encrypter')->getDecoratedService()[0]);
    }

    public function testProfilerHandsTheStoredEncrypterAFallbackThatIsNotTracedTwice()
    {
        if (!class_exists(DataKeyStore::class)) {
            $this->markTestSkipped('symfony/doctrine-dbal-key-management is not installed.');
        }

        $container = $this->createContainerFromClosure(static function (ContainerBuilder $container) {
            $container->register('profiler', \stdClass::class);
            $container->register('app.dbal', \stdClass::class);
            $container->loadFromExtension('key_management', [
                'clients' => ['app' => 'sodium://?keys[app]=Q0VkRUNVTk5VTkRJVUVDU1U='],
                'store' => ['connection' => 'app.dbal', 'client' => 'app', 'key_id' => 'alias/app-key', 'read_self_contained' => true],
            ]);
        }, true);

        $this->assertSame('debug.key_management.envelope_encrypter.app.inner', (string) $container->getDefinition('key_management.stored_envelope_encrypter')->getArgument(1));
    }

    public function testWithoutAStoreKeepsTheSelfContainedEncrypter()
    {
        $container = $this->createContainerFromClosure(static function (ContainerBuilder $container) {
            $container->loadFromExtension('key_management', ['clients' => ['app' => 'sodium://?keys[app]=Q0VkRUNVTk5VTkRJVUVDU1U=']]);
        });

        $this->assertSame('key_management.envelope_encrypter.app', (string) $container->getAlias(EnvelopeEncrypterInterface::class));
        $this->assertFalse($container->hasAlias(DataKeyStoreInterface::class));
    }

    public function testStoreWrapsWithTheDefaultClientWhenToldNoOther()
    {
        if (!class_exists(DataKeyStore::class)) {
            $this->markTestSkipped('symfony/doctrine-dbal-key-management is not installed.');
        }

        $container = $this->createContainerFromClosure(static function (ContainerBuilder $container) {
            $container->register('app.dbal', \stdClass::class);
            $container->loadFromExtension('key_management', [
                'clients' => ['app' => 'sodium://?keys[app]=AAAA'],
                'store' => ['connection' => 'app.dbal', 'key_id' => 'alias/app-key'],
            ]);
        });

        $this->assertSame('app', $container->getDefinition('key_management.store')->getArgument(2));
    }

    public function testStoreWrapsWithACompositeClientLikeAnyOther()
    {
        if (!class_exists(DataKeyStore::class)) {
            $this->markTestSkipped('symfony/doctrine-dbal-key-management is not installed.');
        }

        $container = $this->createContainerFromClosure(static function (ContainerBuilder $container) {
            $container->register('app.dbal', \stdClass::class);
            $container->loadFromExtension('key_management', [
                'clients' => [
                    'aws' => 'sodium://?keys[main]=Q0VkRUNVTk5VTkRJVUVDU1U=',
                    'azure' => 'sodium://?keys[backup]=Q0VkRUNVTk5VTkRJVUVDU1U=',
                    'main' => ['members' => ['aws' => null, 'azure' => 'backup']],
                ],
                'default_client' => 'main',
                'store' => ['connection' => 'app.dbal', 'key_id' => 'alias/app-key', 'read_self_contained' => true],
            ]);
        });

        $this->assertSame('main', $container->getDefinition('key_management.store')->getArgument(2));
        $this->assertSame('key_management.envelope_encrypter.main', (string) $container->getDefinition('key_management.stored_envelope_encrypter')->getArgument(1), 'the fallback reads the self-contained envelopes the composite client wrote.');
    }

    public function testStoreWithoutAClientNorADefaultOneIsRefused()
    {
        if (!class_exists(DataKeyStore::class)) {
            $this->markTestSkipped('symfony/doctrine-dbal-key-management is not installed.');
        }

        $this->expectException(LogicException::class);
        $this->expectExceptionMessage('The "key_management.store" needs a client to wrap its data keys with');

        $this->createContainerFromClosure(static function (ContainerBuilder $container) {
            $container->register('app.dbal', \stdClass::class);
            $container->loadFromExtension('key_management', [
                'clients' => [
                    'aws' => 'sodium://?keys[main]=Q0VkRUNVTk5VTkRJVUVDU1U=',
                    'azure' => 'sodium://?keys[backup]=Q0VkRUNVTk5VTkRJVUVDU1U=',
                ],
                'store' => ['connection' => 'app.dbal', 'key_id' => 'alias/app-key'],
            ]);
        });
    }

    public function testStoreRejectsAClientThatIsNotRegistered()
    {
        $this->expectException(LogicException::class);
        $this->expectExceptionMessage('The KMS client "gone" set on "key_management.store" is not registered');

        $this->createContainerFromClosure(static function (ContainerBuilder $container) {
            $container->register('app.dbal', \stdClass::class);
            $container->loadFromExtension('key_management', [
                'clients' => ['app' => 'sodium://?keys[app]=AAAA'],
                'store' => ['connection' => 'app.dbal', 'client' => 'gone', 'key_id' => 'k'],
            ]);
        });
    }

    public function testStoreWithoutAnyClientIsRefused()
    {
        $this->expectException(LogicException::class);
        $this->expectExceptionMessage('The KMS client "app" set on "key_management.store" is not registered');

        $this->createContainerFromClosure(static function (ContainerBuilder $container) {
            $container->register('app.dbal', \stdClass::class);
            $container->loadFromExtension('key_management', [
                'store' => ['connection' => 'app.dbal', 'client' => 'app', 'key_id' => 'k'],
            ]);
        });
    }

    public function testDefaultClientWithoutAnyClientIsRefused()
    {
        $this->expectException(LogicException::class);
        $this->expectExceptionMessage('Default KMS client "app" is not registered in "key_management.clients".');

        $this->createContainerFromClosure(static function (ContainerBuilder $container) {
            $container->loadFromExtension('key_management', ['default_client' => 'app']);
        });
    }

    public function testWithoutAnyClientRegistersTheFactoriesAndNoDefault()
    {
        $container = $this->createContainerFromClosure(static function (ContainerBuilder $container) {
            $container->loadFromExtension('key_management', []);
        });

        $this->assertTrue($container->hasDefinition('key_management.factory'));
        $this->assertFalse($container->hasAlias(EncrypterInterface::class));
    }

    public function testClientsConfigCreatesTaggedServicesAndAliases()
    {
        $container = $this->createContainerFromClosure(static function (ContainerBuilder $container) {
            $container->loadFromExtension('key_management', [
                'clients' => [
                    'app' => 'sodium://?keys[main]=Q0VkRUNVTk5VTkRJVUVDU1U=',
                    'vault' => 'hashicorp-vault-transit://t@vault.local:8200/v1/',
                ],
                'default_client' => 'app',
            ]);
        });

        $this->assertTrue($container->hasDefinition('key_management.app'));
        $this->assertTrue($container->hasDefinition('key_management.vault'));
        $this->assertTrue($container->hasDefinition('key_management.envelope_encrypter.app'));
        $this->assertTrue($container->hasDefinition('key_management.envelope_encrypter.vault'));

        $this->assertSame([['key' => 'app']], $container->getDefinition('key_management.app')->getTag('key_management.client'));
        $this->assertSame('key_management.app', (string) $container->getAlias(EncrypterInterface::class));
        $this->assertSame('key_management.envelope_encrypter.app', (string) $container->getAlias(EnvelopeEncrypterInterface::class));
    }

    public function testSingleClientBecomesDefaultAutomatically()
    {
        $container = $this->createContainerFromClosure(static function (ContainerBuilder $container) {
            $container->loadFromExtension('key_management', ['clients' => ['only' => 'sodium://?keys[main]=Q0VkRUNVTk5VTkRJVUVDU1U=']]);
        });

        $this->assertSame('key_management.only', (string) $container->getAlias(EncrypterInterface::class));
    }

    public function testScalarShorthandIsExpandedToDefaultClient()
    {
        $container = $this->createContainerFromClosure(static function (ContainerBuilder $container) {
            $container->setExtensionConfig('key_management', ['sodium://?keys[main]=Q0VkRUNVTk5VTkRJVUVDU1U=']);
        });

        $this->assertTrue($container->hasDefinition('key_management.default'));
        $this->assertSame('key_management.default', (string) $container->getAlias(EncrypterInterface::class));
    }

    public function testClientsAreReachableViaTargetAttribute()
    {
        $container = $this->createContainerFromClosure(static function (ContainerBuilder $container) {
            $container->loadFromExtension('key_management', [
                'clients' => [
                    'app' => 'sodium://?keys[main]=Q0VkRUNVTk5VTkRJVUVDU1U=',
                    'vault' => 'hashicorp-vault-transit://t@vault.local:8200/v1/',
                ],
                'default_client' => 'app',
            ]);
        });

        foreach ([EncrypterInterface::class, DecrypterInterface::class, DataKeyGeneratorInterface::class, EnvelopeEncrypterInterface::class, EnvelopeDecrypterInterface::class] as $type) {
            $this->assertTrue($container->hasAlias('.'.$type.' $vault'), $type);
        }

        $this->assertSame('key_management.vault', (string) $container->getAlias(EncrypterInterface::class.' $vaultKms'));
        $this->assertSame('key_management.vault', (string) $container->getAlias(DataKeyGeneratorInterface::class.' $vaultKms'));
        $this->assertSame('key_management.envelope_encrypter.vault', (string) $container->getAlias(EnvelopeEncrypterInterface::class.' $vaultEnvelopeEncrypter'));
    }

    public function testAClientDeclaredByItsMembersIsACompositeOne()
    {
        $container = $this->createContainerFromClosure(static function (ContainerBuilder $container) {
            $container->loadFromExtension('key_management', [
                'clients' => [
                    'aws' => 'sodium://?keys[main]=Q0VkRUNVTk5VTkRJVUVDU1U=',
                    'azure' => 'sodium://?keys[backup]=Q0VkRUNVTk5VTkRJVUVDU1U=',
                    'main' => ['members' => ['aws' => null, 'azure' => 'backup']],
                ],
                'default_client' => 'main',
            ]);
        });

        $definition = $container->getDefinition('key_management.main');
        $this->assertSame(CompositeKms::class, $definition->getClass());
        $this->assertInstanceOf(ServiceLocatorArgument::class, $definition->getArgument(0));
        $this->assertSame('key_management.client', $definition->getArgument(0)->getTaggedIteratorArgument()->getTag(), 'the members are resolved lazily through the locator of the tagged clients.');
        $this->assertSame('key', $definition->getArgument(0)->getTaggedIteratorArgument()->getIndexAttribute());
        $this->assertSame(['aws' => null, 'azure' => 'backup'], $definition->getArgument(1));
        $this->assertSame([], $definition->getArgument(2), 'nothing is retired until a member is replaced.');
        $this->assertSame('logger', (string) $definition->getArgument(3), 'a member passed over is only ever reported to the logger.');
        $this->assertSame(ContainerInterface::NULL_ON_INVALID_REFERENCE, $definition->getArgument(3)->getInvalidBehavior());
        $this->assertSame([['channel' => 'key_management']], $definition->getTag('monolog.logger'));
        $this->assertSame([['key' => 'main']], $definition->getTag('key_management.client'), 'a composite client is a client like any other for the commands and the profiler.');

        $this->assertSame('key_management.main', (string) $container->getDefinition('key_management.envelope_encrypter.main')->getArgument(0));
        $this->assertSame('key_management.main', (string) $container->getAlias(EncrypterInterface::class), 'and it is the default when named so, like any other.');
        $this->assertSame('key_management.envelope_encrypter.main', (string) $container->getAlias(EnvelopeEncrypterInterface::class));

        foreach ([EncrypterInterface::class, DecrypterInterface::class, DataKeyGeneratorInterface::class, EnvelopeEncrypterInterface::class, EnvelopeDecrypterInterface::class] as $type) {
            $this->assertTrue($container->hasAlias('.'.$type.' $main'), $type);
            $this->assertTrue($container->hasAlias('.'.$type.' $aws'), 'each member stays reachable on its own.');
        }
    }

    public function testAMemberMustBeARegisteredClient()
    {
        $this->expectException(LogicException::class);
        $this->expectExceptionMessage('The member "gcp" of the composite KMS client "main" is not registered in "key_management.clients".');

        $this->createContainerFromClosure(static function (ContainerBuilder $container) {
            $container->loadFromExtension('key_management', [
                'clients' => [
                    'aws' => 'sodium://?keys[main]=Q0VkRUNVTk5VTkRJVUVDU1U=',
                    'main' => ['members' => ['aws' => null, 'gcp' => 'backup']],
                ],
            ]);
        });
    }

    public function testARetiredMemberIsPassedToTheCompositeClient()
    {
        $container = $this->createContainerFromClosure(static function (ContainerBuilder $container) {
            $container->loadFromExtension('key_management', [
                'clients' => [
                    'old' => 'sodium://?keys[main]=Q0VkRUNVTk5VTkRJVUVDU1U=',
                    'new' => 'sodium://?keys[main]=Q0VkRUNVTk5VTkRJVUVDU1U=',
                    'main' => ['members' => ['new' => null], 'retired' => ['old']],
                ],
            ]);
        });

        $this->assertSame(['old'], $container->getDefinition('key_management.main')->getArgument(2));
    }

    public function testARetiredMemberMustBeRegistered()
    {
        $this->expectException(LogicException::class);
        $this->expectExceptionMessage('The member "old" of the composite KMS client "main" is not registered');

        $this->createContainerFromClosure(static function (ContainerBuilder $container) {
            $container->loadFromExtension('key_management', [
                'clients' => [
                    'new' => 'sodium://?keys[main]=Q0VkRUNVTk5VTkRJVUVDU1U=',
                    'main' => ['members' => ['new' => null], 'retired' => ['old']],
                ],
            ]);
        });
    }

    public function testARetiredMemberCannotBeACompositeClientItself()
    {
        $this->expectException(LogicException::class);
        $this->expectExceptionMessage('The member "inner" of the composite KMS client "outer" is a composite client itself');

        $this->createContainerFromClosure(static function (ContainerBuilder $container) {
            $container->loadFromExtension('key_management', [
                'clients' => [
                    'aws' => 'sodium://?keys[main]=Q0VkRUNVTk5VTkRJVUVDU1U=',
                    'inner' => ['members' => ['aws' => null]],
                    'outer' => ['members' => ['aws' => null], 'retired' => ['inner']],
                ],
            ]);
        });
    }

    public function testAMemberCannotBeACompositeClientItself()
    {
        $this->expectException(LogicException::class);
        $this->expectExceptionMessage('The member "inner" of the composite KMS client "outer" is a composite client itself');

        $this->createContainerFromClosure(static function (ContainerBuilder $container) {
            $container->loadFromExtension('key_management', [
                'clients' => [
                    'aws' => 'sodium://?keys[main]=Q0VkRUNVTk5VTkRJVUVDU1U=',
                    'inner' => ['members' => ['aws' => null]],
                    'outer' => ['members' => ['inner' => null]],
                ],
                'default_client' => 'outer',
            ]);
        });
    }

    public function testTheDefaultClientIsTheDataKeyGeneratorToo()
    {
        $container = $this->createContainerFromClosure(static function (ContainerBuilder $container) {
            $container->loadFromExtension('key_management', ['clients' => ['app' => 'sodium://?keys[main]=Q0VkRUNVTk5VTkRJVUVDU1U=']]);
        });

        $this->assertSame('key_management.app', (string) $container->getAlias(DataKeyGeneratorInterface::class));
    }

    public function testAwsBridgeIsWiredWhenInstalled()
    {
        if (!class_exists(AwsKmsFactory::class)) {
            $this->markTestSkipped('symfony/aws-key-management is not installed.');
        }

        $container = $this->createContainerFromClosure(static function (ContainerBuilder $container) {
            $container->setExtensionConfig('key_management', ['aws-kms://default?region=eu-west-1']);
        });

        $this->assertTrue($container->hasDefinition('key_management.default'));
        $this->assertTrue($container->hasDefinition('key_management.factory.aws_kms'));
    }

    public function testKmipClientsAreBuiltFromTheirDsn()
    {
        if (!class_exists(KmipKmsFactory::class)) {
            $this->markTestSkipped('symfony/kmip-key-management is not installed.');
        }

        $container = $this->createContainerFromClosure(static function (ContainerBuilder $container) {
            $container->loadFromExtension('key_management', ['clients' => [
                'default' => 'kmip://default.example?cert=/missing/cert&key=/missing/key&version=2.0',
                'long' => 'kmip://long.example?cert=/missing/cert&key=/missing/key&version=1.4&iv_length=16',
            ]]);
            $container->setAlias('test.kmip.default', 'key_management.default')->setPublic(true);
            $container->setAlias('test.kmip.long', 'key_management.long')->setPublic(true);
        }, optimize: true);

        foreach (['default' => 12, 'long' => 16] as $client => $ivLength) {
            $kms = $container->get('test.kmip.'.$client);
            $this->assertInstanceOf(KmipKms::class, $kms);
            $cipher = (new \ReflectionProperty($kms, 'cipher'))->getValue($kms);
            $this->assertSame($ivLength, (new \ReflectionProperty($cipher, 'ivLength'))->getValue($cipher));
        }
    }

    public function testDoctrineDbalTypesEncryptWithTheDefaultClientWithoutAStore()
    {
        if (!class_exists(Type::class) || !class_exists(EncryptedType::class) || !class_exists(TypeProviderGlobalFallback::class)) {
            $this->markTestSkipped('doctrine/dbal, symfony/doctrine-dbal-key-management or doctrine/doctrine-bundle is not installed.');
        }

        $container = $this->createContainerFromClosure(static function (ContainerBuilder $container) {
            self::registerDoctrineServices($container, ['default' => null]);
            $container->loadFromExtension('key_management', [
                'clients' => ['app' => 'sodium://?keys[app]=AAAA'],
                'doctrine_dbal' => ['types' => ['encrypted_phone' => ['type' => 'string', 'key' => 'app']]],
            ]);
        });

        $definition = $container->getDefinition('.key_management.doctrine_dbal.encrypted_type.encrypted_phone~default');
        $this->assertSame(EncryptedType::class, $definition->getClass());
        $this->assertFalse($definition->isAbstract());
        $this->assertEquals(new LazyProxyArgument(new Reference('key_management.envelope_encrypter.app')), $definition->getArgument(1));
        $this->assertSame('app', $definition->getArgument(2));
    }

    public function testDoctrineDbalTypesAreDeclaredOnTheConnectionsOfTheirEntityManagers()
    {
        if (!class_exists(Entity::class) || !class_exists(EncryptedColumnListener::class) || !class_exists(TypeProviderGlobalFallback::class)) {
            $this->markTestSkipped('doctrine/orm, symfony/doctrine-orm-key-management or doctrine/doctrine-bundle is not installed.');
        }

        $container = $this->createContainerFromClosure(static function (ContainerBuilder $container) {
            self::registerDoctrineServices($container, ['default' => 'App\\Entity', 'speaker' => 'Symfony\\Component\\KeyManagement\\Tests\\Fixtures\\Entity']);
            $container->register(Speaker::class, Speaker::class)->setAutoconfigured(true);
            $container->loadFromExtension('key_management', [
                'clients' => ['app' => 'sodium://?keys[app]=AAAA'],
                'doctrine_dbal' => ['types' => ['encrypted_phone' => ['type' => 'string', 'key' => 'app']]],
            ]);
        });

        $this->assertEquals([
            '.key_management.doctrine_dbal.encrypted_type.encrypted_phone~default' => [['type_name' => 'encrypted_phone', 'connection' => 'default']],
            '.key_management.doctrine_dbal.encrypted_type.encrypted_phone~speaker' => [['type_name' => 'encrypted_phone', 'connection' => 'speaker']],
            '.key_management.doctrine_dbal.encrypted_type.encrypted_string@speaker.contact~speaker' => [['type_name' => 'encrypted_string@speaker.contact', 'connection' => 'speaker']],
        ], $container->findTaggedServiceIds('doctrine.dbal.type'), 'a configured type goes to every connection, the type of a column to the connections of its entity managers.');

        $this->assertEquals(self::parentType('default', 'string'), $container->getDefinition('.key_management.doctrine_dbal.encrypted_type.encrypted_phone~default')->getArgument(0));
        $this->assertEquals(self::parentType('speaker', 'string'), $container->getDefinition('.key_management.doctrine_dbal.encrypted_type.encrypted_phone~speaker')->getArgument(0));
        $this->assertEquals([
            self::parentType('speaker', 'string'),
            new LazyProxyArgument(new Reference('key_management.envelope_encrypter.app')),
            'speaker.contact',
            'string',
        ], $container->getDefinition('.key_management.doctrine_dbal.encrypted_type.encrypted_string@speaker.contact~speaker')->getArguments());
    }

    public function testTheTypeOfAnEncryptedColumnNoEntityManagerMapsIsDeclaredOnEveryConnection()
    {
        if (!class_exists(Entity::class) || !class_exists(EncryptedColumnListener::class) || !class_exists(TypeProviderGlobalFallback::class)) {
            $this->markTestSkipped('doctrine/orm, symfony/doctrine-orm-key-management or doctrine/doctrine-bundle is not installed.');
        }

        $container = $this->createContainerFromClosure(static function (ContainerBuilder $container) {
            self::registerDoctrineServices($container, ['default' => 'App\\Entity', 'other' => null]);
            $container->register(Speaker::class, Speaker::class)->setAutoconfigured(true);
            $container->loadFromExtension('key_management', ['clients' => ['app' => 'sodium://?keys[app]=AAAA']]);
        });

        $this->assertEquals([
            '.key_management.doctrine_dbal.encrypted_type.encrypted_string@speaker.contact~default' => [['type_name' => 'encrypted_string@speaker.contact', 'connection' => 'default']],
            '.key_management.doctrine_dbal.encrypted_type.encrypted_string@speaker.contact~other' => [['type_name' => 'encrypted_string@speaker.contact', 'connection' => 'other']],
        ], $container->findTaggedServiceIds('doctrine.dbal.type'));
    }

    public function testDoctrineDbalTypesNeedDoctrineBundle()
    {
        if (!class_exists(Type::class) || !class_exists(EncryptedType::class)) {
            $this->markTestSkipped('doctrine/dbal or symfony/doctrine-dbal-key-management is not installed.');
        }

        $this->expectException(LogicException::class);
        $this->expectExceptionMessage('The encrypted Doctrine DBAL types "encrypted_phone" can only be declared on the connections of DoctrineBundle. Try running "composer require doctrine/doctrine-bundle".');

        $this->createContainerFromClosure(static function (ContainerBuilder $container) {
            $container->loadFromExtension('key_management', [
                'clients' => ['app' => 'sodium://?keys[app]=AAAA'],
                'doctrine_dbal' => ['types' => ['encrypted_phone' => ['type' => 'string', 'key' => 'app']]],
            ]);
        });
    }

    public function testCircularEncryptedTypeParentsAreRefused()
    {
        if (!class_exists(Type::class) || !class_exists(EncryptedType::class) || !class_exists(TypeProviderGlobalFallback::class)) {
            $this->markTestSkipped('doctrine/dbal, symfony/doctrine-dbal-key-management or doctrine/doctrine-bundle is not installed.');
        }

        $this->expectException(LogicException::class);
        $this->expectExceptionMessage('The encrypted type "first" has a circular parent type definition.');

        $this->createContainerFromClosure(static function (ContainerBuilder $container) {
            self::registerDoctrineServices($container, ['default' => null]);
            $container->loadFromExtension('key_management', [
                'clients' => ['app' => 'sodium://?keys[app]=AAAA'],
                'doctrine_dbal' => ['types' => [
                    'first' => ['type' => 'second', 'key' => 'app'],
                    'second' => ['type' => 'first', 'key' => 'app'],
                ]],
            ]);
        });
    }

    public function testWithoutDoctrineDbalTypesNothingIsRegisteredForThem()
    {
        $container = $this->createContainerFromClosure(static function (ContainerBuilder $container) {
            $container->loadFromExtension('key_management', ['clients' => ['app' => 'sodium://?keys[app]=AAAA']]);
        });

        $this->assertSame([], $container->findTaggedServiceIds('doctrine.dbal.type'));
    }

    public function testDoctrineDbalTypesWithoutAStoreNorADefaultClientAreRefused()
    {
        if (!class_exists(Type::class) || !class_exists(EncryptedType::class)) {
            $this->markTestSkipped('doctrine/dbal or symfony/doctrine-dbal-key-management is not installed.');
        }

        $this->expectException(LogicException::class);
        $this->expectExceptionMessage('The "key_management.doctrine_dbal.types" need an envelope encrypter: configure "key_management.store", or set "key_management.default_client".');

        $this->createContainerFromClosure(static function (ContainerBuilder $container) {
            $container->loadFromExtension('key_management', [
                'clients' => [
                    'aws' => 'sodium://?keys[main]=Q0VkRUNVTk5VTkRJVUVDU1U=',
                    'azure' => 'sodium://?keys[backup]=Q0VkRUNVTk5VTkRJVUVDU1U=',
                ],
                'doctrine_dbal' => ['types' => ['encrypted_phone' => ['type' => 'string', 'key' => 'main']]],
            ]);
        });
    }

    #[RunInSeparateProcess]
    #[PreserveGlobalState(false)]
    #[DataProvider('provideMissingDoctrineDbalTypesPackages')]
    public function testDoctrineDbalTypesNameThePackageTheyNeed(string $namespace, string $package)
    {
        $loaders = spl_autoload_functions();
        foreach ($loaders as $loader) {
            spl_autoload_unregister($loader);
        }
        foreach ($loaders as $loader) {
            spl_autoload_register(static function (string $class) use ($loader, $namespace): void {
                if (!str_starts_with($class, $namespace)) {
                    $loader($class);
                }
            });
        }

        $this->expectException(LogicException::class);
        $this->expectExceptionMessage(\sprintf('Configuring "key_management.doctrine_dbal.types" requires the "%1$s" package. Try running "composer require %1$s".', $package));

        $this->createContainerFromClosure(static function (ContainerBuilder $container) {
            $container->loadFromExtension('key_management', [
                'clients' => ['app' => 'sodium://?keys[app]=AAAA'],
                'doctrine_dbal' => ['types' => ['encrypted_phone' => ['type' => 'string', 'key' => 'app']]],
            ]);
        });
    }

    public static function provideMissingDoctrineDbalTypesPackages(): iterable
    {
        yield 'the bridge' => ['Symfony\\Component\\KeyManagement\\Bridge\\DoctrineDbal\\', 'symfony/doctrine-dbal-key-management'];
        yield 'DBAL' => ['Doctrine\\DBAL\\', 'doctrine/dbal'];
    }

    public function testTheEncryptedColumnsOfTheScannedEntitiesGetTheirTypes()
    {
        if (!class_exists(Entity::class) || !class_exists(EncryptedColumnListener::class) || !class_exists(TypeProviderGlobalFallback::class)) {
            $this->markTestSkipped('doctrine/orm, symfony/doctrine-orm-key-management or doctrine/doctrine-bundle is not installed.');
        }

        $container = $this->createContainerFromClosure(static function (ContainerBuilder $container) {
            self::registerDoctrineServices($container, ['default' => 'Symfony\\Component\\KeyManagement\\Tests\\Fixtures\\Entity']);
            $container->register(Speaker::class, Speaker::class)->setAutoconfigured(true);
            $container->loadFromExtension('key_management', ['clients' => ['app' => 'sodium://?keys[app]=AAAA']]);
        });

        $type = $container->getDefinition('.key_management.doctrine_dbal.encrypted_type.encrypted_string@speaker.contact~default');
        $this->assertEquals(new LazyProxyArgument(new Reference('key_management.envelope_encrypter.app')), $type->getArgument(1));
        $this->assertSame('speaker.contact', $type->getArgument(2));

        $listener = $container->getDefinition('key_management.encrypted_column_listener');
        $this->assertSame(EncryptedColumnListener::class, $listener->getClass());
        $this->assertSame([['event' => 'loadClassMetadata', 'priority' => -1024]], $listener->getTag('doctrine.event_listener'));
        $this->assertSame(['speaker.contact' => ['string' => 'encrypted_string@speaker.contact']], $listener->getArgument(0));
    }

    public function testTheEncryptedColumnListenerStaysWithoutEncryptedColumns()
    {
        if (!class_exists(EncryptedColumnListener::class)) {
            $this->markTestSkipped('symfony/doctrine-orm-key-management is not installed.');
        }

        $container = $this->createContainerFromClosure(static function (ContainerBuilder $container) {
            $container->loadFromExtension('key_management', ['clients' => ['app' => 'sodium://?keys[app]=AAAA']]);
        });

        $this->assertSame([], $container->getDefinition('key_management.encrypted_column_listener')->getArgument(0), 'the listener reports an entity the container did not scan.');
    }

    public function testTheTypesOfAutomaticColumnsAreCachedInASystemPool()
    {
        if (!class_exists(EncryptedColumnListener::class)) {
            $this->markTestSkipped('symfony/doctrine-orm-key-management is not installed.');
        }

        $container = $this->createContainerFromClosure(static function (ContainerBuilder $container) {
            $container->register('cache.system', \stdClass::class)->setAbstract(true);
            $container->loadFromExtension('key_management', ['clients' => ['app' => 'sodium://?keys[app]=AAAA']]);
        });

        $pool = $container->getDefinition('cache.key_management.encrypted_columns');
        $this->assertInstanceOf(ChildDefinition::class, $pool);
        $this->assertSame('cache.system', $pool->getParent());
        $this->assertTrue($pool->hasTag('cache.pool'));

        $container = $this->createContainerFromClosure(static function (ContainerBuilder $container) {
            $container->loadFromExtension('key_management', ['clients' => ['app' => 'sodium://?keys[app]=AAAA']]);
        });

        $this->assertFalse($container->hasDefinition('cache.key_management.encrypted_columns'));
    }

    public function testTheTypesOfAutomaticColumnsAreNotCachedInDebugMode()
    {
        if (!class_exists(EncryptedColumnListener::class)) {
            $this->markTestSkipped('symfony/doctrine-orm-key-management is not installed.');
        }

        $container = $this->createContainerFromClosure(static function (ContainerBuilder $container) {
            $container->register('cache.system', \stdClass::class)->setAbstract(true);
            $container->loadFromExtension('key_management', ['clients' => ['app' => 'sodium://?keys[app]=AAAA']]);
        }, true);

        $this->assertFalse($container->hasDefinition('cache.key_management.encrypted_columns'));
    }

    public function testEncryptedColumnsWithoutAStoreNorADefaultClientAreRefused()
    {
        if (!class_exists(Entity::class) || !class_exists(EncryptedColumnListener::class)) {
            $this->markTestSkipped('doctrine/orm or symfony/doctrine-orm-key-management is not installed.');
        }

        $this->expectException(\LogicException::class);
        $this->expectExceptionMessage(\sprintf('The encrypted columns of "%s" need an envelope encrypter: configure "key_management.store", or set "key_management.default_client".', Speaker::class));

        $this->createContainerFromClosure(static function (ContainerBuilder $container) {
            $container->register(Speaker::class, Speaker::class)->setAutoconfigured(true);
            $container->loadFromExtension('key_management', [
                'clients' => [
                    'aws' => 'sodium://?keys[main]=Q0VkRUNVTk5VTkRJVUVDU1U=',
                    'azure' => 'sodium://?keys[backup]=Q0VkRUNVTk5VTkRJVUVDU1U=',
                ],
            ]);
        });
    }

    #[RunInSeparateProcess]
    #[PreserveGlobalState(false)]
    public function testBundleLoadsWithoutTheKmipBridge()
    {
        $loaders = spl_autoload_functions();
        foreach ($loaders as $loader) {
            spl_autoload_unregister($loader);
        }
        foreach ($loaders as $loader) {
            spl_autoload_register(static function (string $class) use ($loader): void {
                if (!str_starts_with($class, 'Symfony\\Component\\KeyManagement\\Bridge\\Kmip\\')) {
                    $loader($class);
                }
            });
        }

        $this->assertFalse(class_exists(KmipKmsFactory::class));

        $container = $this->createContainerFromClosure(static function (ContainerBuilder $container) {
            $container->setExtensionConfig('key_management', ['openssl://?keys[app]='.Base64UrlSafe::encode(random_bytes(32))]);
            $container->setAlias('test.kms', 'key_management.default')->setPublic(true);
        }, optimize: true);

        $this->assertFalse($container->hasDefinition('key_management.factory.kmip'));
        $kms = $container->get('test.kms');
        $this->assertSame('working', $kms->decrypt($kms->encrypt('app', 'working')));
    }

    /**
     * @param array<string, string|null> $entityManagers The namespace of the entities of each entity manager, by name of the entity manager and of its connection
     */
    private static function registerDoctrineServices(ContainerBuilder $container, array $entityManagers): void
    {
        $container->setParameter('kernel.bundles', []);
        $container->registerExtension(new DoctrineBundle()->getContainerExtension());

        $connections = $managers = [];

        foreach ($entityManagers as $name => $namespace) {
            $connections[$name] = ['url' => 'sqlite:///:memory:'];
            $managers[$name] = ['connection' => $name, 'auto_discover_entities' => false];

            if (null !== $namespace) {
                $managers[$name]['mappings'] = [
                    'Mapped' => ['type' => 'attribute', 'dir' => __DIR__.'/../Fixtures/Entity', 'prefix' => $namespace],
                ];
            }
        }

        $container->loadFromExtension('doctrine', [
            'dbal' => ['connections' => $connections],
            'orm' => ['entity_managers' => $managers],
        ]);
    }

    private static function parentType(string $connection, string $type): Definition
    {
        return (new Definition(Type::class))
            ->setFactory([new Reference("doctrine.dbal.{$connection}_connection.type_provider"), 'get'])
            ->setArguments([$type]);
    }

    private function createContainerFromClosure(\Closure $closure, bool $debug = false, bool $optimize = false): ContainerBuilder
    {
        $container = new ContainerBuilder(new EnvPlaceholderParameterBag(['kernel.debug' => $debug, 'kernel.project_dir' => __DIR__, 'kernel.secret' => 'kernel-secret']));
        $bundle = new KeyManagementBundle();
        $bundle->build($container);
        $container->registerExtension($bundle->getContainerExtension());
        new ClosureLoader($container)->load($closure);
        if (!$optimize) {
            $container->getCompilerPassConfig()->setOptimizationPasses([]);
            $container->getCompilerPassConfig()->setRemovingPasses([]);
            $container->getCompilerPassConfig()->setAfterRemovingPasses([]);
        }
        $container->compile();

        return $container;
    }
}
