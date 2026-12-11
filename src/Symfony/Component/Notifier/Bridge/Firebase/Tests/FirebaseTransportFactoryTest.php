<?php

/*
 * This file is part of the Symfony package.
 *
 * (c) Fabien Potencier <fabien@symfony.com>
 *
 * For the full copyright and license information, please view the LICENSE
 * file that was distributed with this source code.
 */

namespace Symfony\Component\Notifier\Bridge\Firebase\Tests;

use PHPUnit\Framework\Attributes\Group;
use PHPUnit\Framework\Attributes\IgnoreDeprecations;
use Symfony\Bridge\PhpUnit\ExpectUserDeprecationMessageTrait;
use Symfony\Component\Notifier\Bridge\Firebase\FirebaseTransportFactory;
use Symfony\Component\Notifier\Test\AbstractTransportFactoryTestCase;
use Symfony\Component\Notifier\Test\IncompleteDsnTestTrait;
use Symfony\Component\Notifier\Test\MissingRequiredOptionTestTrait;
use Symfony\Component\Notifier\Transport\Dsn;

/**
 * @author Oskar Stark <oskarstark@googlemail.com>
 * @author Vojtech Smejkal <https://vojtechsmejkal.cz>
 */
final class FirebaseTransportFactoryTest extends AbstractTransportFactoryTestCase
{
    use ExpectUserDeprecationMessageTrait;
    use IncompleteDsnTestTrait;
    use MissingRequiredOptionTestTrait;

    public function createFactory(): FirebaseTransportFactory
    {
        return new FirebaseTransportFactory();
    }

    public static function createProvider(): iterable
    {
        yield [
            'firebase://fcm.googleapis.com',
            'firebase://firebase-adminsdk@iam.gserviceaccount.com@default?project_id=PROJECT_ID&private_key_id=PRIVATE_KEY_ID&private_key=PRIVATE_KEY',
        ];
    }

    public static function supportsProvider(): iterable
    {
        yield [true, 'firebase://username:password@default'];
        yield [true, 'firebase://firebase-adminsdk@iam.gserviceaccount.com@default?project_id=PROJECT_ID&private_key_id=PRIVATE_KEY_ID&private_key=PRIVATE_KEY'];
        yield [false, 'somethingElse://username:password@default'];
    }

    public static function unsupportedSchemeProvider(): iterable
    {
        yield ['somethingElse://username:password@default'];
    }

    public static function incompleteDsnProvider(): iterable
    {
        yield ['firebase://:password@default'];
    }

    public static function missingRequiredOptionProvider(): iterable
    {
        yield 'missing project_id' => ['firebase://firebase-adminsdk@iam.gserviceaccount.com@default?private_key_id=PRIVATE_KEY_ID&private_key=PRIVATE_KEY', 'project_id'];
        yield 'missing private_key_id' => ['firebase://firebase-adminsdk@iam.gserviceaccount.com@default?project_id=PROJECT_ID&private_key=PRIVATE_KEY', 'private_key_id'];
        yield 'missing private_key' => ['firebase://firebase-adminsdk@iam.gserviceaccount.com@default?project_id=PROJECT_ID&private_key_id=PRIVATE_KEY_ID', 'private_key'];
    }

    #[Group('legacy')]
    #[IgnoreDeprecations]
    public function testLegacyDsnIsDeprecated()
    {
        $this->expectUserDeprecationMessage('Since symfony/firebase-notifier 8.2: Using the "firebase://USERNAME:PASSWORD@default" DSN is deprecated, it cannot send messages since Google shut down the legacy Firebase Cloud Messaging API. Use "firebase://CLIENT_EMAIL@default?project_id=...&private_key_id=...&private_key=..." instead.');

        $transport = $this->createFactory()->create(new Dsn('firebase://username:password@default'));

        $this->assertSame('firebase://fcm.googleapis.com', (string) $transport);
    }
}
