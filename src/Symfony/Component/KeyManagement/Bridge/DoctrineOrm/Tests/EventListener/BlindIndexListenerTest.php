<?php

/*
 * This file is part of the Symfony package.
 *
 * (c) Fabien Potencier <fabien@symfony.com>
 *
 * For the full copyright and license information, please view the LICENSE
 * file that was distributed with this source code.
 */

namespace Symfony\Component\KeyManagement\Bridge\DoctrineOrm\Tests\EventListener;

use Doctrine\Common\EventManager;
use Doctrine\DBAL\DriverManager;
use Doctrine\DBAL\Schema\DefaultSchemaManagerFactory;
use Doctrine\DBAL\Schema\Schema;
use Doctrine\ORM\EntityManager;
use Doctrine\ORM\EntityManagerInterface;
use Doctrine\ORM\Event\OnFlushEventArgs;
use Doctrine\ORM\Events;
use Doctrine\ORM\Mapping\Driver\AttributeDriver;
use Doctrine\ORM\ORMSetup;
use Doctrine\ORM\Tools\SchemaTool;
use PHPUnit\Framework\Attributes\RequiresPhpExtension;
use PHPUnit\Framework\TestCase;
use Symfony\Component\DependencyInjection\ServiceLocator;
use Symfony\Component\KeyManagement\BlindIndex;
use Symfony\Component\KeyManagement\BlindIndex\CoveringProjectionInterface;
use Symfony\Component\KeyManagement\BlindIndex\Projection\Email;
use Symfony\Component\KeyManagement\BlindIndex\Projection\EmailDomain;
use Symfony\Component\KeyManagement\BlindIndex\Projection\Verbatim;
use Symfony\Component\KeyManagement\BlindIndexInterface;
use Symfony\Component\KeyManagement\Bridge\DoctrineOrm\Attribute\BlindIndexed;
use Symfony\Component\KeyManagement\Bridge\DoctrineOrm\EventListener\BlindIndexListener;
use Symfony\Component\KeyManagement\Bridge\DoctrineOrm\Tests\Fixtures\BlindIndexedBankAccount;
use Symfony\Component\KeyManagement\Bridge\DoctrineOrm\Tests\Fixtures\BlindIndexedContact;
use Symfony\Component\KeyManagement\Bridge\DoctrineOrm\Tests\Fixtures\BlindIndexedEmbeddablesEntity;
use Symfony\Component\KeyManagement\Bridge\DoctrineOrm\Tests\Fixtures\BlindIndexedEntity;
use Symfony\Component\KeyManagement\Bridge\DoctrineOrm\Tests\Fixtures\BlindIndexedNonNullableTargetEntity;
use Symfony\Component\KeyManagement\Bridge\DoctrineOrm\Tests\Fixtures\BlindIndexedNonStringEntity;
use Symfony\Component\KeyManagement\Bridge\DoctrineOrm\Tests\Fixtures\BlindIndexedUnknownSourceEntity;
use Symfony\Component\KeyManagement\Bridge\DoctrineOrm\Tests\Fixtures\BlindIndexedUnmappedTargetEntity;
use Symfony\Component\KeyManagement\Bridge\DoctrineOrm\Tests\Fixtures\PlainEntity;
use Symfony\Component\KeyManagement\Test\InMemoryKms;

#[RequiresPhpExtension('pdo_sqlite')]
class BlindIndexListenerTest extends TestCase
{
    private EntityManagerInterface $entityManager;
    private BlindIndexInterface $email;
    private BlindIndexInterface $domain;
    private BlindIndexInterface $accountNumber;

    protected function setUp(): void
    {
        $kms = new InMemoryKms();
        $wrappedKey = $kms->generateDataKey('app')->wrapped;

        $this->email = new BlindIndex($kms, $wrappedKey, 'email', new Email());
        $this->domain = new BlindIndex($kms, $wrappedKey, 'email-domain', new EmailDomain());
        $this->accountNumber = new BlindIndex($kms, $wrappedKey, 'account-number', new Verbatim());

        $config = ORMSetup::createConfiguration(true);
        $config->setMetadataDriverImpl(new AttributeDriver([__DIR__.'/../Fixtures'], true));
        $config->setSchemaManagerFactory(new DefaultSchemaManagerFactory());
        if (method_exists($config, 'setUseSchemaEditorApi') && method_exists(Schema::class, 'edit')) {
            $config->setUseSchemaEditorApi(true);
        }
        $config->enableNativeLazyObjects(true);

        $eventManager = new EventManager();
        $eventManager->addEventListener(Events::onFlush, new BlindIndexListener(new ServiceLocator([
            'account-number' => fn (): BlindIndexInterface => $this->accountNumber,
            'email' => fn (): BlindIndexInterface => $this->email,
            'email-domain' => fn (): BlindIndexInterface => $this->domain,
        ])));

        $connection = DriverManager::getConnection(['driver' => 'pdo_sqlite', 'memory' => true], $config, $eventManager);
        $this->entityManager = new EntityManager($connection, $config, $eventManager);

        (new SchemaTool($this->entityManager))->createSchema(\array_map(
            $this->entityManager->getClassMetadata(...),
            [BlindIndexedEmbeddablesEntity::class, BlindIndexedEntity::class, BlindIndexedNonNullableTargetEntity::class, BlindIndexedNonStringEntity::class, BlindIndexedUnknownSourceEntity::class, BlindIndexedUnmappedTargetEntity::class, PlainEntity::class],
        ));
    }

    public function testTheTagsAreWrittenOnInsert()
    {
        $entity = (new BlindIndexedEntity())->setEmail('Ada@Example.ORG');

        $this->entityManager->persist($entity);
        $this->entityManager->flush();

        $this->assertSame($this->email->of('Ada@Example.ORG'), $entity->getEmailIndex());
        $this->assertSame($this->domain->of('example.org'), $entity->getEmailDomainIndex());
        $this->assertSame([
            'email' => 'Ada@Example.ORG',
            'emailIndex' => $this->email->of('Ada@Example.ORG'),
            'emailDomainIndex' => $this->domain->of('example.org'),
        ], $this->row());
    }

    public function testTheTagsAreWrittenWhateverTheOrderTheEntityIsFilledIn()
    {
        $entity = new BlindIndexedEntity();

        $this->entityManager->persist($entity);
        $entity->setEmail('ada@example.org');
        $this->entityManager->flush();

        $this->assertSame($this->email->of('ada@example.org'), $this->row()['emailIndex']);
    }

    public function testTheTagsFollowTheValueOnUpdate()
    {
        $entity = (new BlindIndexedEntity())->setEmail('ada@example.org');
        $this->entityManager->persist($entity);
        $this->entityManager->flush();

        $entity->setEmail('bob@example.com');
        $this->entityManager->flush();

        $this->assertSame([
            'email' => 'bob@example.com',
            'emailIndex' => $this->email->of('bob@example.com'),
            'emailDomainIndex' => $this->domain->of('example.com'),
        ], $this->row());
    }

    public function testAChangeOnAnotherPropertyLeavesTheTagsAlone()
    {
        $entity = (new BlindIndexedEntity())->setEmail('ada@example.org');
        $this->entityManager->persist($entity);
        $this->entityManager->flush();

        $entity->name = 'Ada';
        $this->entityManager->flush();

        $this->assertSame($this->email->of('ada@example.org'), $this->row()['emailIndex']);
    }

    public function testTheTagIsRederivedOverWhateverThePropertyHeld()
    {
        $entity = (new BlindIndexedEntity())->setEmail('ada@example.org')->setEmailIndex('stale');

        $this->entityManager->persist($entity);
        $this->entityManager->flush();

        $this->assertSame($this->email->of('ada@example.org'), $this->row()['emailIndex']);
    }

    public function testANullValueGivesNoTag()
    {
        $entity = new BlindIndexedEntity();

        $this->entityManager->persist($entity);
        $this->entityManager->flush();

        $this->assertSame(['email' => null, 'emailIndex' => null, 'emailDomainIndex' => null], $this->row());
    }

    public function testTheTagsOfEmbeddablesAreWritten()
    {
        $entity = new BlindIndexedEmbeddablesEntity();
        $entity->contact = new BlindIndexedContact();
        $entity->contact->email = 'ada@example.org';
        $entity->contact->bankAccount = new BlindIndexedBankAccount();
        $entity->contact->bankAccount->number = '42';
        $this->entityManager->persist($entity);
        $this->entityManager->flush();

        $this->assertSame($this->email->of('ada@example.org'), $entity->contact->emailIndex);
        $this->assertSame([
            'contact_emailIndex' => $this->email->of('ada@example.org'),
            'contact_bankAccount_numberIndex' => $this->accountNumber->of('42'),
            'billing_emailIndex' => null,
            'billing_bankAccount_numberIndex' => null,
        ], $this->embeddablesRow());

        $entity->contact->email = 'bob@example.com';
        $entity->contact->bankAccount = null;
        $entity->billing = new BlindIndexedContact();
        $entity->billing->email = 'billing@example.com';
        $this->entityManager->flush();

        $this->assertSame([
            'contact_emailIndex' => $this->email->of('bob@example.com'),
            'contact_bankAccount_numberIndex' => null,
            'billing_emailIndex' => $this->email->of('billing@example.com'),
            'billing_bankAccount_numberIndex' => null,
        ], $this->embeddablesRow());
    }

    public function testAnEntityCarryingNoIndexIsLeftAlone()
    {
        $entity = new PlainEntity();
        $entity->name = 'Ada';

        $this->entityManager->persist($entity);
        $this->entityManager->flush();

        $this->assertSame('Ada', $this->entityManager->getConnection()->fetchOne('SELECT name FROM PlainEntity'));
    }

    public function testAnUnknownSourcePropertyIsRefused()
    {
        $this->entityManager->persist(new BlindIndexedUnknownSourceEntity());

        $this->expectException(\LogicException::class);
        $this->expectExceptionMessage(\sprintf('The property "%1$s::$mail" is indexed by "%1$s::$emailIndex", but no such property is declared on that entity.', BlindIndexedUnknownSourceEntity::class));

        $this->entityManager->flush();
    }

    public function testAValueThatIsNotAStringIsRefused()
    {
        $entity = new BlindIndexedNonStringEntity();
        $entity->accountNumber = 42;
        $this->entityManager->persist($entity);

        $this->expectException(\LogicException::class);
        $this->expectExceptionMessage(\sprintf('The property "%s::$accountNumber" holds a value of type "int", which "%s" cannot index: a blind index is derived from a string.', BlindIndexedNonStringEntity::class, BlindIndexed::class));

        $this->entityManager->flush();
    }

    public function testATargetThatCannotHoldTheNullTagOfANullableSourceIsRefused()
    {
        $this->entityManager->persist(new BlindIndexedNonNullableTargetEntity());

        $this->expectException(\LogicException::class);
        $this->expectExceptionMessage(\sprintf('The property "%1$s::$email" may be null, but "%1$s::$emailIndex", which indexes it, does not accept null: declare it nullable.', BlindIndexedNonNullableTargetEntity::class));

        $this->entityManager->flush();
    }

    public function testATargetThatIsNotAMappedColumnIsRefused()
    {
        $entity = new BlindIndexedUnmappedTargetEntity();
        $entity->email = 'ada@example.org';
        $this->entityManager->persist($entity);

        $this->expectException(\LogicException::class);
        $this->expectExceptionMessage(\sprintf('The property "%s::$emailIndex" carries "%s" but is not a mapped column, so the tag it holds would never be persisted.', BlindIndexedUnmappedTargetEntity::class, BlindIndexed::class));

        $this->entityManager->flush();
    }

    /**
     * The listener fills one column, so an index covering several forms of a value is not for it.
     */
    public function testAnIndexCoveringSeveralFormsIsRefused()
    {
        $kms = new InMemoryKms();
        $projection = new class implements CoveringProjectionInterface {
            /**
             * @return list<string>
             */
            public function cover(#[\SensitiveParameter] string $value): array
            {
                return [$value, strrev($value)];
            }
        };

        $wrappedKey = $kms->generateDataKey('app')->wrapped;
        $listener = new BlindIndexListener(new ServiceLocator([
            'email' => static fn (): BlindIndexInterface => new BlindIndex($kms, $wrappedKey, 'email', $projection),
            'email-domain' => static fn (): BlindIndexInterface => new BlindIndex($kms, $wrappedKey, 'email-domain', new EmailDomain()),
        ]));
        $this->entityManager->persist((new BlindIndexedEntity())->setEmail('ada@example.org'));

        $this->expectException(\LogicException::class);
        $this->expectExceptionMessage('covers several forms of a value, which "Symfony\\Component\\KeyManagement\\BlindIndex::of()" cannot answer with one tag: read them with "allOf()"');

        $listener->onFlush(new OnFlushEventArgs($this->entityManager));
    }

    public function testAnIndexThatIsNotRegisteredIsRefused()
    {
        $listener = new BlindIndexListener(new ServiceLocator([]));
        $this->entityManager->persist((new BlindIndexedEntity())->setEmail('ada@example.org'));

        $this->expectException(\LogicException::class);
        $this->expectExceptionMessage(\sprintf('No blind index named "email" is registered, as "%s::$emailIndex" requires.', BlindIndexedEntity::class));

        $listener->onFlush(new OnFlushEventArgs($this->entityManager));
    }

    /**
     * @return array<string, string|null>
     */
    private function row(): array
    {
        return $this->entityManager->getConnection()->fetchAssociative('SELECT email, emailIndex, emailDomainIndex FROM BlindIndexedEntity') ?: [];
    }

    /**
     * @return array<string, string|null>
     */
    private function embeddablesRow(): array
    {
        return $this->entityManager->getConnection()->fetchAssociative('SELECT contact_emailIndex, contact_bankAccount_numberIndex, billing_emailIndex, billing_bankAccount_numberIndex FROM BlindIndexedEmbeddablesEntity') ?: [];
    }
}
