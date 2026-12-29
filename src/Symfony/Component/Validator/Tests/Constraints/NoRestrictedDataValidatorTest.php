<?php

/*
 * This file is part of the Symfony package.
 *
 * (c) Fabien Potencier <fabien@symfony.com>
 *
 * For the full copyright and license information, please view the LICENSE
 * file that was distributed with this source code.
 */

namespace Symfony\Component\Validator\Tests\Constraints;

use PHPUnit\Framework\Attributes\DataProvider;
use Symfony\Component\Validator\Constraints\NoRestrictedData;
use Symfony\Component\Validator\Constraints\NoRestrictedDataValidator;
use Symfony\Component\Validator\Constraints\NotBlank;
use Symfony\Component\Validator\Exception\ConstraintDefinitionException;
use Symfony\Component\Validator\Exception\UnexpectedTypeException;
use Symfony\Component\Validator\Exception\UnexpectedValueException;
use Symfony\Component\Validator\Test\ConstraintValidatorTestCase;
use Symfony\Component\Validator\Tests\Constraints\Fixtures\StringableValue;

class NoRestrictedDataValidatorTest extends ConstraintValidatorTestCase
{
    protected function createValidator(): NoRestrictedDataValidator
    {
        return new NoRestrictedDataValidator();
    }

    #[DataProvider('provideRestrictedWords')]
    public function testRestrictedWords(string $password, string $word)
    {
        $this->validate($password, new NoRestrictedData([$word]));

        $this->buildViolation('This password contains personal information or a forbidden word. Please use another password.')
            ->setCode(NoRestrictedData::RESTRICTED_DATA_ERROR)
            ->assertRaised();
    }

    public static function provideRestrictedWords(): iterable
    {
        yield 'same case' => ['acme-rocks-2024', 'acme'];
        yield 'password in uppercase' => ['ACME-ROCKS-2024', 'acme'];
        yield 'word in uppercase' => ['acme-rocks-2024', 'ACME'];
        yield 'accented letters in another case' => ['HÉLÈNE-aime-les-chats', 'Hélène'];
        yield 'decomposed password' => ["he\u{301}le\u{300}ne-aime-les-chats", 'Hélène'];
        yield 'decomposed word' => ['hélène-aime-les-chats', "He\u{301}le\u{300}ne"];
        yield 'three code points' => ['alibaba-and-the-forty', 'ali'];
        yield 'three accented code points' => ['éléphant-rose', 'élé'];
        yield 'whole email address' => ['alice.martin@example.com!', 'alice.martin@example.com'];
        yield 'local part of an email address' => ['alice.martin', 'alice.martin@example.com'];
    }

    #[DataProvider('provideAllowedPasswords')]
    public function testAllowedPasswords(string $password, array $words)
    {
        $this->validate($password, new NoRestrictedData($words));

        $this->assertNoViolation();
    }

    public static function provideAllowedPasswords(): iterable
    {
        yield 'no restricted word' => ['correct horse battery staple', ['acme', 'symfony']];
        yield 'two code points' => ['alpha-bravo-charlie', ['al']];
        yield 'two accented code points' => ['éléphant-rose', ['él']];
        yield 'local part of two code points' => ['fm-is-not-enough', ['fm@example.com']];
        yield 'unaccented password' => ['helene-aime-les-chats', ['Hélène']];
    }

    public function testPropertyPaths()
    {
        $this->setObject(new NoRestrictedDataUser('amartin', 'alice.martin@example.com'));

        $this->validate('Alice.Martin', new NoRestrictedData(null, ['username', 'email']));

        $this->buildViolation('This password contains personal information or a forbidden word. Please use another password.')
            ->setCode(NoRestrictedData::RESTRICTED_DATA_ERROR)
            ->assertRaised();
    }

    public function testNonStringPropertyValuesAreCompared()
    {
        $this->setObject(new NoRestrictedDataUser('amartin', null, 1985));

        $this->validate('summer-1985-sunset', new NoRestrictedData(null, ['birthYear']));

        $this->buildViolation('This password contains personal information or a forbidden word. Please use another password.')
            ->setCode(NoRestrictedData::RESTRICTED_DATA_ERROR)
            ->assertRaised();
    }

    #[DataProvider('provideIgnoredPropertyPaths')]
    public function testIgnoredPropertyPaths(string $propertyPath)
    {
        $this->setObject(new NoRestrictedDataUser('amartin', null));

        $this->validate('null-and-missing-data', new NoRestrictedData(null, [$propertyPath]));

        $this->assertNoViolation();
    }

    public static function provideIgnoredPropertyPaths(): iterable
    {
        yield 'null property' => ['email'];
        yield 'uninitialized property' => ['displayName'];
        yield 'property of a null property' => ['manager.username'];
        yield 'array property' => ['roles'];
    }

    public function testAnInvalidPropertyPathIsRejected()
    {
        $this->setObject(new NoRestrictedDataUser('amartin', null));

        $this->expectException(ConstraintDefinitionException::class);
        $this->expectExceptionMessage('Invalid property path "nickname" provided to "Symfony\\Component\\Validator\\Constraints\\NoRestrictedData" constraint');

        $this->validate('null-and-missing-data', new NoRestrictedData(null, ['nickname']));
    }

    public function testPropertyPathsAreIgnoredWithoutAnObject()
    {
        $this->setObject(null);

        $this->validate('amartin', new NoRestrictedData(null, ['username']));

        $this->assertNoViolation();
    }

    public function testWordsAreComparedWithoutAnObject()
    {
        $this->setObject(null);

        $this->validate('acme-amartin', new NoRestrictedData(['acme'], ['username']));

        $this->buildViolation('This password contains personal information or a forbidden word. Please use another password.')
            ->setCode(NoRestrictedData::RESTRICTED_DATA_ERROR)
            ->assertRaised();
    }

    public function testNeitherThePasswordNorTheDataAreInTheViolation()
    {
        $this->setObject(new NoRestrictedDataUser('amartin', 'alice.martin@example.com'));

        $this->validate('secret-amartin-2024', new NoRestrictedData(['acme'], ['username', 'email']));

        $violations = $this->context->getViolations();

        $this->assertCount(1, $violations);
        $this->assertSame([], $violations->get(0)->getParameters());
        $this->assertStringNotContainsStringIgnoringCase('amartin', $violations->get(0)->getMessage());
        $this->assertStringNotContainsStringIgnoringCase('secret', $violations->get(0)->getMessage());
    }

    public function testCustomMessage()
    {
        $this->validate('acme-rocks-2024', new NoRestrictedData(['acme'], null, 'Do not use the name of the application.'));

        $this->buildViolation('Do not use the name of the application.')
            ->setCode(NoRestrictedData::RESTRICTED_DATA_ERROR)
            ->assertRaised();
    }

    public function testStringableValue()
    {
        $this->validate(new StringableValue('acme-rocks-2024'), new NoRestrictedData(['acme']));

        $this->buildViolation('This password contains personal information or a forbidden word. Please use another password.')
            ->setCode(NoRestrictedData::RESTRICTED_DATA_ERROR)
            ->assertRaised();
    }

    public function testNullIsValid()
    {
        $this->validate(null, new NoRestrictedData(['acme']));

        $this->assertNoViolation();
    }

    public function testEmptyStringIsValid()
    {
        $this->validate('', new NoRestrictedData(['acme']));

        $this->assertNoViolation();
    }

    public function testNonStringValueIsRejected()
    {
        $this->expectException(UnexpectedValueException::class);

        $this->validate(123456, new NoRestrictedData(['acme']));
    }

    public function testOtherConstraintsAreRejected()
    {
        $this->expectException(UnexpectedTypeException::class);

        $this->validate('acme', new NotBlank());
    }
}

class NoRestrictedDataUser
{
    public string $displayName;
    public ?NoRestrictedDataUser $manager = null;
    public array $roles = ['ROLE_USER'];

    public function __construct(
        public string $username,
        public ?string $email,
        public ?int $birthYear = null,
    ) {
    }
}
