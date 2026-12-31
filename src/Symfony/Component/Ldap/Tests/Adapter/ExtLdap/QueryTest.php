<?php

/*
 * This file is part of the Symfony package.
 *
 * (c) Fabien Potencier <fabien@symfony.com>
 *
 * For the full copyright and license information, please view the LICENSE
 * file that was distributed with this source code.
 */

namespace Symfony\Component\Ldap\Tests\Adapter\ExtLdap;

use PHPUnit\Framework\Attributes\Group;
use PHPUnit\Framework\Attributes\RequiresPhpExtension;
use Symfony\Component\Ldap\Adapter\ExtLdap\Connection;
use Symfony\Component\Ldap\Adapter\ExtLdap\Query;
use Symfony\Component\Ldap\Exception\LdapException;
use Symfony\Component\Ldap\Tests\LdapTestCase;

#[RequiresPhpExtension('ldap')]
#[Group('integration')]
class QueryTest extends LdapTestCase
{
    private Connection $connection;

    protected function setUp(): void
    {
        $this->connection = new Connection($this->getLdapConfig());
        $this->connection->bind('cn=admin,dc=symfony,dc=com', 'symfony');
    }

    public function testRejectsPartialResultsAndRetriesAfterLimitIsLifted()
    {
        $this->connection->setOption('sizelimit', 1);

        // A size limit of -1 tells ext-ldap to use the limit set on the connection.
        $query = new Query($this->connection, 'ou=Components,dc=symfony,dc=com', '(objectClass=*)', ['maxItems' => -1]);

        try {
            $query->execute();
            $this->fail('Expected an exception for incomplete search results.');
        } catch (LdapException $e) {
            $this->assertSame(4, $e->getCode());
        }

        $this->connection->setOption('sizelimit', 0);
        $this->assertCount(3, $query->execute());
    }

    public function testHonorsExplicitMaxItemsWithoutPagination()
    {
        $query = new Query($this->connection, 'ou=Components,dc=symfony,dc=com', '(objectClass=*)', ['maxItems' => 1]);

        $this->assertCount(1, $query->execute());
    }
}
