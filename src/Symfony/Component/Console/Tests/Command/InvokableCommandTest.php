<?php

/*
 * This file is part of the Symfony package.
 *
 * (c) Fabien Potencier <fabien@symfony.com>
 *
 * For the full copyright and license information, please view the LICENSE
 * file that was distributed with this source code.
 */

namespace Symfony\Component\Console\Tests\Command;

use PHPUnit\Framework\Assert;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;
use Symfony\Component\Console\Application;
use Symfony\Component\Console\ArgumentResolver\ArgumentResolver;
use Symfony\Component\Console\ArgumentResolver\ValueResolver\ServiceValueResolver;
use Symfony\Component\Console\ArgumentResolver\ValueResolver\ValueResolverInterface;
use Symfony\Component\Console\Attribute\Argument;
use Symfony\Component\Console\Attribute\Ask;
use Symfony\Component\Console\Attribute\AskChoice;
use Symfony\Component\Console\Attribute\Interact;
use Symfony\Component\Console\Attribute\MapDateTime;
use Symfony\Component\Console\Attribute\MapInput;
use Symfony\Component\Console\Attribute\Option;
use Symfony\Component\Console\Attribute\Reflection\ReflectionMember;
use Symfony\Component\Console\Command\Command;
use Symfony\Component\Console\Command\SignalableCommandInterface;
use Symfony\Component\Console\Completion\CompletionInput;
use Symfony\Component\Console\Completion\CompletionSuggestions;
use Symfony\Component\Console\Completion\Suggestion;
use Symfony\Component\Console\Cursor;
use Symfony\Component\Console\Exception\InvalidArgumentException;
use Symfony\Component\Console\Exception\InvalidOptionException;
use Symfony\Component\Console\Exception\LogicException;
use Symfony\Component\Console\Exception\RuntimeException;
use Symfony\Component\Console\Input\ArgvInput;
use Symfony\Component\Console\Input\ArrayInput;
use Symfony\Component\Console\Input\File\InputFile;
use Symfony\Component\Console\Input\InputInterface;
use Symfony\Component\Console\Output\BufferedOutput;
use Symfony\Component\Console\Output\NullOutput;
use Symfony\Component\Console\Output\OutputInterface;
use Symfony\Component\Console\Style\SymfonyStyle;
use Symfony\Component\Console\Tester\ApplicationTester;
use Symfony\Component\Console\Tester\CommandTester;
use Symfony\Component\Console\Tests\Fixtures\InvokableTestCommand;
use Symfony\Component\Console\Tests\Fixtures\InvokableWithCustomValidatorTestCommand;
use Symfony\Component\Console\Tests\Fixtures\InvokableWithInputFileAndConstraintsTestCommand;
use Symfony\Component\Console\Tests\Fixtures\InvokableWithInputFilesVariadicTestCommand;
use Symfony\Component\Console\Tests\Fixtures\InvokableWithServiceArgumentDuringInteractTestCommand;
use Symfony\Component\Console\Tests\Fixtures\PromotedInputDto;
use Symfony\Component\Console\Tests\Fixtures\ReadonlyInputDto;
use Symfony\Component\DependencyInjection\ServiceLocator;
use Symfony\Component\Uid\Ulid;
use Symfony\Component\Uid\UuidV7;

class InvokableCommandTest extends TestCase
{
    public function testCommandInputArgumentDefinition()
    {
        $command = new Command('foo');
        $command->setCode(function (
            #[Argument(name: 'very-first-name')] string $name,
            #[Argument] ?string $firstName,
            #[Argument] string $lastName = '',
            #[Argument(description: 'Short argument description')] string $bio = '',
            // In this test case, we declare the callback in static context, even when the method is NOT static.
            // PHP doesn't allow using `$this` here, and the callback is later modified on-the-fly
            // to be called on the instance instead, and this test case validates if this mechanism works.
            //
            // @see \Symfony\Component\Console\Attribute\Argument
            #[Argument(suggestedValues: [self::class, 'getSuggestedRoles'])] array $roles = ['ROLE_USER'],
        ): int {
            \assert(null !== $this); // so PHP CS Fixer knows this callback is actually coupled with `$this` and `static_lambda` rule shall not be applied

            return 0;
        });

        $nameInputArgument = $command->getDefinition()->getArgument('very-first-name');
        self::assertSame('very-first-name', $nameInputArgument->getName());
        self::assertTrue($nameInputArgument->isRequired());

        $lastNameInputArgument = $command->getDefinition()->getArgument('first-name');
        self::assertSame('first-name', $lastNameInputArgument->getName());
        self::assertFalse($lastNameInputArgument->isRequired());
        self::assertNull($lastNameInputArgument->getDefault());

        $lastNameInputArgument = $command->getDefinition()->getArgument('last-name');
        self::assertSame('last-name', $lastNameInputArgument->getName());
        self::assertFalse($lastNameInputArgument->isRequired());
        self::assertSame('', $lastNameInputArgument->getDefault());

        $bioInputArgument = $command->getDefinition()->getArgument('bio');
        self::assertSame('bio', $bioInputArgument->getName());
        self::assertFalse($bioInputArgument->isRequired());
        self::assertSame('Short argument description', $bioInputArgument->getDescription());
        self::assertSame('', $bioInputArgument->getDefault());

        $rolesInputArgument = $command->getDefinition()->getArgument('roles');
        self::assertSame('roles', $rolesInputArgument->getName());
        self::assertFalse($rolesInputArgument->isRequired());
        self::assertTrue($rolesInputArgument->isArray());
        self::assertSame(['ROLE_USER'], $rolesInputArgument->getDefault());
        self::assertTrue($rolesInputArgument->hasCompletion());
        $rolesInputArgument->complete(new CompletionInput(), $suggestions = new CompletionSuggestions());
        self::assertSame(['ROLE_ADMIN', 'ROLE_USER'], \array_map(static fn (Suggestion $s) => $s->getValue(), $suggestions->getValueSuggestions()));
    }

    public function testCommandInputDescriptionFromCallable()
    {
        $command = new Command('foo');
        $command->setCode(static fn (
            #[Argument(description: [self::class, 'generateBioDescription'])] string $bio = '',
            #[Option(description: [self::class, 'generateBioDescription'])] string $summary = '',
        ): int => 0);

        self::assertSame('Generated bio description', $command->getDefinition()->getArgument('bio')->getDescription());
        self::assertSame('Generated bio description', $command->getDefinition()->getOption('summary')->getDescription());
    }

    public function testCommandInputDescriptionIsNeverResolvedAsCallable()
    {
        $command = new Command('foo');
        $command->setCode(static fn (
            // "define" is the name of a PHP function, it must still be taken as a plain description
            #[Argument(description: 'define')] string $bio = '',
            #[Option(description: 'define')] string $summary = '',
        ): int => 0);

        self::assertSame('define', $command->getDefinition()->getArgument('bio')->getDescription());
        self::assertSame('define', $command->getDefinition()->getOption('summary')->getDescription());
    }

    public function testCommandInputOptionDefinition()
    {
        $command = new Command('foo');
        $command->setCode(function (
            #[Option(name: 'idle')] ?int $timeout = null,
            #[Option] string $type = 'USER_TYPE',
            #[Option(shortcut: 'v')] bool $verbose = false,
            #[Option(description: 'User groups')] array $groups = [],
            #[Option(suggestedValues: [self::class, 'getSuggestedRoles'])] array $roles = ['ROLE_USER'],
            #[Option] string|bool $opt = false,
            #[Option(deprecated: true)] bool $old = false,
            #[Option(hidden: true)] ?string $secret = null,
        ): int {
            \assert(null !== $this); // so PHP CS Fixer knows this callback is actually coupled with `$this` and `static_lambda` rule shall not be applied

            return 0;
        });

        $timeoutInputOption = $command->getDefinition()->getOption('idle');
        self::assertSame('idle', $timeoutInputOption->getName());
        self::assertNull($timeoutInputOption->getShortcut());
        self::assertTrue($timeoutInputOption->isValueRequired());
        self::assertFalse($timeoutInputOption->isValueOptional());
        self::assertFalse($timeoutInputOption->isNegatable());
        self::assertNull($timeoutInputOption->getDefault());

        $typeInputOption = $command->getDefinition()->getOption('type');
        self::assertSame('type', $typeInputOption->getName());
        self::assertTrue($typeInputOption->isValueRequired());
        self::assertFalse($typeInputOption->isNegatable());
        self::assertSame('USER_TYPE', $typeInputOption->getDefault());

        $verboseInputOption = $command->getDefinition()->getOption('verbose');
        self::assertSame('verbose', $verboseInputOption->getName());
        self::assertSame('v', $verboseInputOption->getShortcut());
        self::assertFalse($verboseInputOption->isValueRequired());
        self::assertFalse($verboseInputOption->isValueOptional());
        self::assertFalse($verboseInputOption->isNegatable());
        self::assertFalse($verboseInputOption->getDefault());

        $groupsInputOption = $command->getDefinition()->getOption('groups');
        self::assertSame('groups', $groupsInputOption->getName());
        self::assertTrue($groupsInputOption->isArray());
        self::assertSame('User groups', $groupsInputOption->getDescription());
        self::assertFalse($groupsInputOption->isNegatable());
        self::assertSame([], $groupsInputOption->getDefault());

        $rolesInputOption = $command->getDefinition()->getOption('roles');
        self::assertSame('roles', $rolesInputOption->getName());
        self::assertTrue($rolesInputOption->isValueRequired());
        self::assertFalse($rolesInputOption->isNegatable());
        self::assertTrue($rolesInputOption->isArray());
        self::assertSame(['ROLE_USER'], $rolesInputOption->getDefault());
        self::assertTrue($rolesInputOption->hasCompletion());
        $rolesInputOption->complete(new CompletionInput(), $suggestions = new CompletionSuggestions());
        self::assertSame(['ROLE_ADMIN', 'ROLE_USER'], \array_map(static fn (Suggestion $s) => $s->getValue(), $suggestions->getValueSuggestions()));

        $optInputOption = $command->getDefinition()->getOption('opt');
        self::assertSame('opt', $optInputOption->getName());
        self::assertNull($optInputOption->getShortcut());
        self::assertFalse($optInputOption->isValueRequired());
        self::assertTrue($optInputOption->isValueOptional());
        self::assertFalse($optInputOption->isNegatable());
        self::assertFalse($optInputOption->getDefault());

        $oldInputOption = $command->getDefinition()->getOption('old');
        self::assertTrue($oldInputOption->isDeprecated());
        self::assertFalse($oldInputOption->isHidden());

        $secretInputOption = $command->getDefinition()->getOption('secret');
        self::assertFalse($secretInputOption->isDeprecated());
        self::assertTrue($secretInputOption->isHidden());
    }

    public function testEnumArgument()
    {
        $command = new Command('foo');
        $command->setCode(static function (
            #[Argument] StringEnum $enum,
            #[Argument] StringEnum $enumWithDefault = StringEnum::Image,
            #[Argument] ?StringEnum $nullableEnum = null,
        ): int {
            Assert::assertSame(StringEnum::Image, $enum);
            Assert::assertSame(StringEnum::Image, $enumWithDefault);
            Assert::assertNull($nullableEnum);

            return 0;
        });

        $enumInputArgument = $command->getDefinition()->getArgument('enum');
        self::assertTrue($enumInputArgument->isRequired());
        self::assertNull($enumInputArgument->getDefault());
        self::assertTrue($enumInputArgument->hasCompletion());

        $enumWithDefaultInputArgument = $command->getDefinition()->getArgument('enum-with-default');
        self::assertFalse($enumWithDefaultInputArgument->isRequired());
        self::assertSame('image', $enumWithDefaultInputArgument->getDefault());
        self::assertTrue($enumWithDefaultInputArgument->hasCompletion());

        $nullableEnumInputArgument = $command->getDefinition()->getArgument('nullable-enum');
        self::assertFalse($nullableEnumInputArgument->isRequired());
        self::assertNull($nullableEnumInputArgument->getDefault());
        self::assertTrue($nullableEnumInputArgument->hasCompletion());

        $enumInputArgument->complete(CompletionInput::fromTokens([], 0), $suggestions = new CompletionSuggestions());
        self::assertEquals([new Suggestion('image'), new Suggestion('video')], $suggestions->getValueSuggestions());

        $command->run(new ArrayInput(['enum' => 'image']), new NullOutput());

        self::expectException(InvalidArgumentException::class);
        self::expectExceptionMessage('The value "incorrect" is not valid for the "enum" argument. Supported values are "image", "video".');

        $command->run(new ArrayInput(['enum' => 'incorrect']), new NullOutput());
    }

    public function testEnumOption()
    {
        $command = new Command('foo');
        $command->setCode(static function (
            #[Option] StringEnum $enum = StringEnum::Video,
            #[Option] StringEnum $enumWithDefault = StringEnum::Image,
            #[Option] ?StringEnum $nullableEnum = null,
        ): int {
            Assert::assertSame(StringEnum::Image, $enum);
            Assert::assertSame(StringEnum::Image, $enumWithDefault);
            Assert::assertNull($nullableEnum);

            return 0;
        });

        $enumInputOption = $command->getDefinition()->getOption('enum');
        self::assertTrue($enumInputOption->isValueRequired());
        self::assertSame('video', $enumInputOption->getDefault());
        self::assertTrue($enumInputOption->hasCompletion());

        $enumWithDefaultInputOption = $command->getDefinition()->getOption('enum-with-default');
        self::assertTrue($enumWithDefaultInputOption->isValueRequired());
        self::assertSame('image', $enumWithDefaultInputOption->getDefault());
        self::assertTrue($enumWithDefaultInputOption->hasCompletion());

        $nullableEnumInputOption = $command->getDefinition()->getOption('nullable-enum');
        self::assertTrue($nullableEnumInputOption->isValueRequired());
        self::assertNull($nullableEnumInputOption->getDefault());
        self::assertTrue($nullableEnumInputOption->hasCompletion());

        $enumInputOption->complete(CompletionInput::fromTokens([], 0), $suggestions = new CompletionSuggestions());
        self::assertEquals([new Suggestion('image'), new Suggestion('video')], $suggestions->getValueSuggestions());

        $command->run(new ArrayInput(['--enum' => 'image']), new NullOutput());

        self::expectException(InvalidOptionException::class);
        self::expectExceptionMessage('The value "incorrect" is not valid for the "enum" option. Supported values are "image", "video".');

        $command->run(new ArrayInput(['--enum' => 'incorrect']), new NullOutput());
    }

    public function testVariadicEnumArgument()
    {
        $command = new Command('foo');
        $command->setCode(static function (#[Argument] StringEnum ...$enums) use (&$received): int {
            $received = $enums;

            return 0;
        });

        $command->run(new ArrayInput(['enums' => ['video', 'image']]), new NullOutput());

        self::assertSame([StringEnum::Video, StringEnum::Image], $received);
    }

    public function testVariadicEnumOption()
    {
        $command = new Command('foo');
        $command->setCode(static function (#[Option] StringEnum ...$enums) use (&$received): int {
            $received = $enums;

            return 0;
        });

        $command->run(new ArrayInput(['--enums' => ['image']]), new NullOutput());

        self::assertSame([StringEnum::Image], $received);

        self::expectException(InvalidOptionException::class);
        self::expectExceptionMessage('The value "incorrect" is not valid for the "enums" option. Supported values are "image", "video".');

        $command->run(new ArrayInput(['--enums' => ['image', 'incorrect']]), new NullOutput());
    }

    public function testEnumListArgument()
    {
        $command = new Command('foo');
        $command->setCode(
            /** @param list<StringEnum> $enums */
            static function (
                #[Argument] array $enums = [],
            ): int {
                Assert::assertSame([StringEnum::Image, StringEnum::Video], $enums);

                return 0;
            }
        );

        $enumsInputArgument = $command->getDefinition()->getArgument('enums');
        self::assertFalse($enumsInputArgument->isRequired());
        self::assertTrue($enumsInputArgument->isArray());
        self::assertSame([], $enumsInputArgument->getDefault());
        self::assertTrue($enumsInputArgument->hasCompletion());

        $enumsInputArgument->complete(CompletionInput::fromTokens([], 0), $suggestions = new CompletionSuggestions());
        self::assertEquals([new Suggestion('image'), new Suggestion('video')], $suggestions->getValueSuggestions());

        $command->run(new ArrayInput(['enums' => ['image', 'video']]), new NullOutput());

        self::expectException(InvalidArgumentException::class);
        self::expectExceptionMessage('The value "incorrect" is not valid for the "enums" argument. Supported values are "image", "video".');

        $command->run(new ArrayInput(['enums' => ['incorrect']]), new NullOutput());
    }

    public function testEnumListOption()
    {
        $command = new Command('foo');
        $command->setCode(
            /**
             * @param list<StringEnum>      $enums
             * @param list<StringEnum>|null $nullableEnums
             */
            static function (
                #[Option] array $enums = [],
                #[Option] ?array $nullableEnums = null,
            ): int {
                Assert::assertSame([StringEnum::Image, StringEnum::Video], $enums);
                Assert::assertNull($nullableEnums);

                return 0;
            }
        );

        $enumsInputOption = $command->getDefinition()->getOption('enums');
        self::assertTrue($enumsInputOption->isValueRequired());
        self::assertTrue($enumsInputOption->isArray());
        self::assertSame([], $enumsInputOption->getDefault());
        self::assertTrue($enumsInputOption->hasCompletion());

        $nullableEnumsInputOption = $command->getDefinition()->getOption('nullable-enums');
        self::assertTrue($nullableEnumsInputOption->isArray());
        self::assertSame([], $nullableEnumsInputOption->getDefault());

        $enumsInputOption->complete(CompletionInput::fromTokens([], 0), $suggestions = new CompletionSuggestions());
        self::assertEquals([new Suggestion('image'), new Suggestion('video')], $suggestions->getValueSuggestions());

        $command->run(new ArrayInput(['--enums' => ['image', 'video']]), new NullOutput());

        self::expectException(InvalidOptionException::class);
        self::expectExceptionMessage('The value "incorrect" is not valid for the "enums" option. Supported values are "image", "video".');

        $command->run(new ArrayInput(['--enums' => ['incorrect']]), new NullOutput());
    }

    public function testEnumInputsListTheirCasesInTheirDescription()
    {
        $command = new Command('foo');
        $command->setCode(
            /** @param list<StringEnum> $enumList */
            static fn (
                #[Argument('The type')] StringEnum $enum,
                #[Argument] array $enumList = [],
                #[Option('The other type')] StringEnum $otherEnum = StringEnum::Image,
                #[Option(suggestedValues: ['video'])] ?StringEnum $suggestedEnum = null,
                #[Option] StringEnum ...$enums,
            ): int => 0
        );

        $definition = $command->getDefinition();
        self::assertSame('The type [possible values: image, video]', $definition->getArgument('enum')->getDescription());
        self::assertSame('[possible values: image, video]', $definition->getArgument('enum-list')->getDescription());
        self::assertSame('The other type [possible values: image, video]', $definition->getOption('other-enum')->getDescription());
        self::assertSame('[possible values: image, video]', $definition->getOption('suggested-enum')->getDescription());
        self::assertSame('[possible values: image, video]', $definition->getOption('enums')->getDescription());

        $definition->getOption('suggested-enum')->complete(CompletionInput::fromTokens([], 0), $suggestions = new CompletionSuggestions());
        self::assertEquals([new Suggestion('video')], $suggestions->getValueSuggestions());
    }

    public function testInputFileInputsCompletePaths()
    {
        $command = new Command('foo');
        $command->setCode(
            /** @param list<InputFile> $files */
            static fn (
                #[Argument] InputFile $file,
                #[Argument] array $files = [],
                #[Option] ?InputFile $config = null,
                #[Option(suggestedValues: ['-'])] ?InputFile $source = null,
                #[Option] InputFile ...$includes,
            ): int => 0
        );

        $definition = $command->getDefinition();
        foreach ([$definition->getArgument('file'), $definition->getArgument('files'), $definition->getOption('config'), $definition->getOption('includes')] as $input) {
            $input->complete(CompletionInput::fromTokens([], 0), $suggestions = new CompletionSuggestions());
            self::assertSame('paths', $suggestions->getPathSuggestion(), $input->getName());
            self::assertSame([], $suggestions->getValueSuggestions());
        }

        $definition->getOption('source')->complete(CompletionInput::fromTokens([], 0), $suggestions = new CompletionSuggestions());
        self::assertNull($suggestions->getPathSuggestion());
        self::assertEquals([new Suggestion('-')], $suggestions->getValueSuggestions());
    }

    public function testNumericArgumentIsConvertedOrRejected()
    {
        $command = new Command('foo');
        $command->setCode(static function (#[Argument] int $count, #[Argument] float $ratio = 1.0) use (&$received): int {
            $received = [$count, $ratio];

            return Command::SUCCESS;
        });

        $command->run(new ArrayInput(['count' => '3', 'ratio' => '1.5']), new NullOutput());

        self::assertSame([3, 1.5], $received);

        $command->run(new ArrayInput(['count' => '007', 'ratio' => '1e3']), new NullOutput());

        self::assertSame([7, 1000.0], $received);

        self::expectException(InvalidArgumentException::class);
        self::expectExceptionMessage('The value "abc" is not valid for the "count" argument. Expected a value of type "int".');

        $command->run(new ArrayInput(['count' => 'abc']), new NullOutput());
    }

    public function testNumericOptionIsConvertedOrRejected()
    {
        $command = new Command('foo');
        $command->setCode(static function (#[Option] float $ratio = 1.0) use (&$received): int {
            $received = $ratio;

            return Command::SUCCESS;
        });

        $command->run(new ArrayInput(['--ratio' => '1.5']), new NullOutput());

        self::assertSame(1.5, $received);

        self::expectException(InvalidOptionException::class);
        self::expectExceptionMessage('The value "half" is not valid for the "ratio" option. Expected a value of type "float".');

        $command->run(new ArrayInput(['--ratio' => 'half']), new NullOutput());
    }

    public function testIntEnumArgument()
    {
        $command = new Command('foo');
        $command->setCode(static function (
            #[Argument] IntEnum $enum,
            #[Argument] IntEnum $enumWithDefault = IntEnum::Two,
            #[Argument] ?IntEnum $nullableEnum = null,
        ) use (&$received): int {
            $received = [$enum, $enumWithDefault, $nullableEnum];

            return Command::SUCCESS;
        });

        $command->run(new ArrayInput(['enum' => '1']), new NullOutput());
        self::assertSame([IntEnum::One, IntEnum::Two, null], $received);

        $command->run(new ArrayInput(['enum' => '01', 'enum-with-default' => '1.0']), new NullOutput());
        self::assertSame([IntEnum::One, IntEnum::One, null], $received);
    }

    #[DataProvider('provideInvalidIntEnumValues')]
    public function testIntEnumArgumentRejectsInvalidValue(string $value)
    {
        $command = new Command('foo');
        $command->setCode(static fn (#[Argument] IntEnum $enum): int => Command::SUCCESS);

        self::expectException(InvalidArgumentException::class);
        self::expectExceptionMessage(\sprintf('The value "%s" is not valid for the "enum" argument. Supported values are "1", "2".', $value));

        $command->run(new ArrayInput(['enum' => $value]), new NullOutput());
    }

    public function testIntEnumOption()
    {
        $command = new Command('foo');
        $command->setCode(static function (
            #[Option] IntEnum $enum = IntEnum::Two,
            #[Option] ?IntEnum $nullableEnum = null,
        ) use (&$received): int {
            $received = [$enum, $nullableEnum];

            return Command::SUCCESS;
        });

        $command->run(new ArrayInput([]), new NullOutput());
        self::assertSame([IntEnum::Two, null], $received);

        $command->run(new ArrayInput(['--enum' => '1.0', '--nullable-enum' => '02']), new NullOutput());
        self::assertSame([IntEnum::One, IntEnum::Two], $received);
    }

    #[DataProvider('provideInvalidIntEnumValues')]
    public function testIntEnumOptionRejectsInvalidValue(string $value)
    {
        $command = new Command('foo');
        $command->setCode(static fn (#[Option] ?IntEnum $enum = null): int => Command::SUCCESS);

        self::expectException(InvalidOptionException::class);
        self::expectExceptionMessage(\sprintf('The value "%s" is not valid for the "enum" option. Supported values are "1", "2".', $value));

        $command->run(new ArrayInput(['--enum' => $value]), new NullOutput());
    }

    public static function provideInvalidIntEnumValues(): \Generator
    {
        $max = (string) \PHP_INT_MAX;
        $min = (string) \PHP_INT_MIN;

        yield 'non-numeric' => ['abc'];
        yield 'empty' => [''];
        yield 'fractional float' => ['1.5'];
        yield 'negative fractional float' => ['-1.5'];
        yield 'fractional scientific notation' => ['1e-1'];
        yield 'unbacked scientific notation' => ['1e1'];
        yield 'float max overflow' => [$max.'.0'];
        yield 'overflow' => [substr_replace($max, (string) ((int) substr($max, -1) + 1), -1)];
        yield 'negative overflow' => [substr_replace($min, (string) ((int) substr($min, -1) + 1), -1)];
        yield 'scientific notation overflow' => ['1e20'];
        yield 'unknown int' => ['99'];
    }

    public function testAskIntEnumArgument()
    {
        $invokable = new class {
            public ?IntEnum $received = null;

            public function __invoke(#[Argument] #[Ask('Pick a value')] IntEnum $enum): int
            {
                $this->received = $enum;

                return Command::SUCCESS;
            }
        };
        $command = new Command('foo');
        $command->setCode($invokable);

        $tester = new CommandTester($command);
        $tester->setInputs(['1.0']);
        $tester->execute([], ['interactive' => true]);
        self::assertSame(IntEnum::One, $invokable->received);

        foreach (['abc', '1.5', '1e1', '9223372036854775808'] as $invalid) {
            $tester = new CommandTester($command);
            $tester->setInputs([$invalid]);
            try {
                $tester->execute([], ['interactive' => true]);
                self::fail(\sprintf('Expected InvalidArgumentException for "%s".', $invalid));
            } catch (InvalidArgumentException $e) {
                self::assertSame(\sprintf('The value "%s" is not valid for the "enum" argument. Supported values are "1", "2".', $invalid), $e->getMessage());
            }
        }

        $tester = new CommandTester($command);
        $tester->setInputs(['']);
        self::expectException(RuntimeException::class);
        self::expectExceptionMessage('Not enough arguments (missing: "enum").');
        $tester->execute([], ['interactive' => true]);
    }

    public function testAskIntEnumOnMapInputRepromptsOnInvalidInput()
    {
        $invokable = new class {
            public ?IntEnum $received = null;

            public function __invoke(#[MapInput] IntEnumAskInputDto $input): int
            {
                $this->received = $input->enum;

                return Command::SUCCESS;
            }
        };
        $command = new Command('foo');
        $command->setCode($invokable);

        $tester = new CommandTester($command);
        $tester->setInputs(['abc', '1.5', '1e1', '2']);
        $tester->execute([], ['interactive' => true]);

        self::assertSame(IntEnum::Two, $invokable->received);
        $display = preg_replace('/\s+/', ' ', $tester->getDisplay());
        self::assertStringContainsString('The value "abc" is not valid for the "enum" argument. Supported values are "1", "2".', $display);
        self::assertStringContainsString('The value "1.5" is not valid for the "enum" argument. Supported values are "1", "2".', $display);
        self::assertStringContainsString('The value "1e1" is not valid for the "enum" argument. Supported values are "1", "2".', $display);
    }

    public function testAskUidAndDateOnMapInputRepromptsOnInvalidInput()
    {
        $invokable = new class {
            public ?UidAndDateAskInputDto $received = null;

            public function __invoke(#[MapInput] UidAndDateAskInputDto $input): int
            {
                $this->received = $input;

                return Command::SUCCESS;
            }
        };
        $command = new Command('foo');
        $command->setCode($invokable);

        $uuid = '019a4bd4-a1e5-7c3f-9d2e-2f6a8b1c3d4e';
        $tester = new CommandTester($command);
        $tester->setInputs(['abc', $uuid, '', '2026-01-02', 'abc', '2026-01-03']);
        $tester->execute([], ['interactive' => true]);

        self::assertSame($uuid, (string) $invokable->received->id);
        self::assertSame('2026-01-02', $invokable->received->createdAt->format('Y-m-d'));
        self::assertSame('2026-01-03', $invokable->received->updatedAt->format('Y-m-d'));
        $display = preg_replace('/\s+/', ' ', $tester->getDisplay());
        self::assertStringContainsString('The uid for the "id" argument is invalid.', $display);
        self::assertStringContainsString('The "created-at" argument requires a value.', $display);
        self::assertStringContainsString('Invalid date given for property "$updatedAt".', $display);
    }

    public function testAskUidOnMapInputWithCustomValidator()
    {
        $invokable = new class {
            public ?UidWithValidatorAskInputDto $received = null;

            public function __invoke(#[MapInput] UidWithValidatorAskInputDto $input): int
            {
                $this->received = $input;

                return Command::SUCCESS;
            }
        };
        $command = new Command('foo');
        $command->setCode($invokable);

        $tester = new CommandTester($command);
        $tester->setInputs(['019A4BD4-A1E5-7C3F-9D2E-2F6A8B1C3D4E']);
        $tester->execute([], ['interactive' => true]);

        self::assertSame('019a4bd4-a1e5-7c3f-9d2e-2f6a8b1c3d4e', (string) $invokable->received->id);
    }

    public function testAskChoiceUidAndDateOnMapInput()
    {
        $invokable = new class {
            public ?UidAndDateAskChoiceInputDto $received = null;

            public function __invoke(#[MapInput] UidAndDateAskChoiceInputDto $input): int
            {
                $this->received = $input;

                return Command::SUCCESS;
            }
        };
        $command = new Command('foo');
        $command->setCode($invokable);

        $tester = new CommandTester($command);
        $tester->setInputs(['1', '2026-01-03']);
        $tester->execute([], ['interactive' => true]);

        self::assertEquals(new UuidV7('019a4bd4-a1e5-7c3f-9d2e-2f6a8b1c3d4f'), $invokable->received->id);
        self::assertEquals(new \DateTimeImmutable('2026-01-03'), $invokable->received->createdAt);
    }

    public function testAskIntOnMapInputRepromptsOnInvalidInput()
    {
        $invokable = new class {
            public ?int $received = null;

            public function __invoke(#[MapInput] IntAskInputDto $input): int
            {
                $this->received = $input->count;

                return Command::SUCCESS;
            }
        };
        $command = new Command('foo');
        $command->setCode($invokable);

        $maxFloat = \PHP_INT_MAX.'.0';
        $tester = new CommandTester($command);
        $tester->setInputs(['1.5', $maxFloat, '42']);
        $tester->execute([], ['interactive' => true]);

        self::assertSame(42, $invokable->received);
        $display = preg_replace('/\s+/', ' ', $tester->getDisplay());
        self::assertStringContainsString('The value "1.5" is not valid for the "count" argument. Expected a value of type "int".', $display);
        self::assertStringContainsString(\sprintf('The value "%s" is not valid for the "count" argument. Expected a value of type "int".', $maxFloat), $display);
    }

    #[DataProvider('provideValidBoolValues')]
    public function testBoolArgumentAcceptsBooleanStrings(string|bool $value, bool $expected)
    {
        $command = new Command('foo');
        $command->setCode(static function (
            #[Argument] bool $enabled,
            #[Argument] ?bool $nullable = null,
        ) use (&$received): int {
            $received = [$enabled, $nullable];

            return Command::SUCCESS;
        });

        $command->run(new ArrayInput(['enabled' => $value, 'nullable' => $value]), new NullOutput());

        self::assertSame([$expected, $expected], $received);

        $command->run(new ArrayInput(['enabled' => $value]), new NullOutput());

        self::assertSame([$expected, null], $received);
    }

    public static function provideValidBoolValues(): iterable
    {
        yield 'true' => ['true', true];
        yield 'one' => ['1', true];
        yield 'yes' => ['yes', true];
        yield 'on' => ['on', true];
        yield 'uppercase true' => ['TRUE', true];
        yield 'false' => ['false', false];
        yield 'zero' => ['0', false];
        yield 'no' => ['no', false];
        yield 'off' => ['off', false];
        yield 'uppercase false' => ['FALSE', false];
        yield 'empty' => ['', false];
        yield 'boolean true' => [true, true];
        yield 'boolean false' => [false, false];
    }

    #[DataProvider('provideInvalidBoolValues')]
    public function testBoolArgumentRejectsInvalidValue(string $value)
    {
        $command = new Command('foo');
        $command->setCode(static fn (#[Argument] bool $enabled): int => Command::SUCCESS);

        self::expectException(InvalidArgumentException::class);
        self::expectExceptionMessage(\sprintf('The value "%s" is not valid for the "enabled" argument. Expected a value of type "bool".', $value));

        $command->run(new ArrayInput(['enabled' => $value]), new NullOutput());
    }

    public static function provideInvalidBoolValues(): iterable
    {
        yield 'word' => ['banana'];
        yield 'number' => ['2'];
        yield 'null' => ['null'];
    }

    public function testBoolArgumentOnMapInput()
    {
        $command = new Command('foo');
        $command->setCode(static function (#[MapInput] BoolInputDto $input) use (&$received): int {
            $received = $input->enabled;

            return Command::SUCCESS;
        });

        $command->run(new ArrayInput(['enabled' => 'false']), new NullOutput());

        self::assertFalse($received);

        $this->expectException(InvalidArgumentException::class);
        $this->expectExceptionMessage('The value "banana" is not valid for the "enabled" argument. Expected a value of type "bool".');

        $command->run(new ArrayInput(['enabled' => 'banana']), new NullOutput());
    }

    #[DataProvider('provideValidIntValues')]
    public function testIntInputsAcceptLosslessNumericStrings(string $value, int $expected)
    {
        $command = new Command('foo');
        $command->setCode(static function (
            #[Argument] int $count,
            #[Option] int $limit = 0,
            #[Option] bool|int $union = false,
        ) use (&$received): int {
            $received = [$count, $limit, $union];

            return Command::SUCCESS;
        });

        $command->run(new ArrayInput(['count' => $value, '--limit' => $value, '--union' => $value]), new NullOutput());

        self::assertSame([$expected, $expected, $expected], $received);
    }

    public static function provideValidIntValues(): iterable
    {
        yield 'zero' => ['0', 0];
        yield 'positive' => ['42', 42];
        yield 'negative' => ['-42', -42];
        yield 'explicit plus' => ['+42', 42];
        yield 'leading zeros' => ['007', 7];
        yield 'exact float' => ['1.0', 1];
        yield 'exact scientific notation' => ['1e3', 1000];
        yield 'leading whitespace' => [' 1', 1];
        yield 'trailing newline' => ["1\n", 1];
        yield 'PHP_INT_MAX' => [(string) \PHP_INT_MAX, \PHP_INT_MAX];
        yield 'PHP_INT_MIN' => [(string) \PHP_INT_MIN, \PHP_INT_MIN];
    }

    #[DataProvider('provideInvalidIntValues')]
    public function testIntArgumentRejectsInvalidValue(string $value)
    {
        $command = new Command('foo');
        $command->setCode(static fn (#[Argument] int $count): int => Command::SUCCESS);

        self::expectException(InvalidArgumentException::class);
        self::expectExceptionMessage(\sprintf('The value "%s" is not valid for the "count" argument. Expected a value of type "int".', $value));

        $command->run(new ArrayInput(['count' => $value]), new NullOutput());
    }

    #[DataProvider('provideInvalidIntValues')]
    public function testIntOptionRejectsInvalidValue(string $value)
    {
        $command = new Command('foo');
        $command->setCode(static fn (#[Option] int $limit = 0): int => Command::SUCCESS);

        self::expectException(InvalidOptionException::class);
        self::expectExceptionMessage(\sprintf('The value "%s" is not valid for the "limit" option. Expected a value of type "int".', $value));

        $command->run(new ArrayInput(['--limit' => $value]), new NullOutput());
    }

    #[DataProvider('provideInvalidIntValues')]
    public function testBoolIntOptionRejectsInvalidValue(string $value)
    {
        $command = new Command('foo');
        $command->setCode(static fn (#[Option] bool|int $limit = false): int => Command::SUCCESS);

        self::expectException(InvalidOptionException::class);
        self::expectExceptionMessage(\sprintf('The value "%s" is not valid for the "limit" option. Expected a value of type "int".', $value));

        $command->run(new ArrayInput(['--limit' => $value]), new NullOutput());
    }

    public static function provideInvalidIntValues(): iterable
    {
        $max = (string) \PHP_INT_MAX;
        $min = (string) \PHP_INT_MIN;

        yield 'non-numeric' => ['abc'];
        yield 'empty' => [''];
        yield 'fractional float' => ['1.5'];
        yield 'negative fractional float' => ['-1.5'];
        yield 'fractional scientific notation' => ['1e-1'];
        yield 'float max overflow' => [$max.'.0'];
        yield 'overflow scientific notation' => ['1e20'];
        yield 'infinite scientific notation' => ['1e309'];
        yield 'PHP_INT_MAX + 1' => [substr_replace($max, (string) ((int) substr($max, -1) + 1), -1)];
        yield 'PHP_INT_MIN - 1' => [substr_replace($min, (string) ((int) substr($min, -1) + 1), -1)];
        yield 'large positive overflow' => ['999999999999999999999999999999'];
        yield 'large negative overflow' => ['-999999999999999999999999999999'];
    }

    #[DataProvider('provideInvalidEnumOnMapInput')]
    public function testInvalidEnumOnMapInputWithInteractMethod(array $input, string $exception, string $message)
    {
        $command = new Command('foo');
        $command->setCode(static fn (#[MapInput] EnumInteractInputDto $input): int => Command::SUCCESS);

        $this->expectException($exception);
        $this->expectExceptionMessage($message);

        (new CommandTester($command))->execute($input, ['interactive' => true]);
    }

    public static function provideInvalidEnumOnMapInput(): iterable
    {
        yield 'argument' => [['enum' => 'nope'], InvalidArgumentException::class, 'The value "nope" is not valid for the "enum" argument. Supported values are "image", "video".'];
        yield 'option' => [['enum' => 'image', '--level' => '3'], InvalidOptionException::class, 'The value "3" is not valid for the "level" option. Supported values are "1", "2".'];
        yield 'non-numeric int-backed option' => [['enum' => 'image', '--level' => 'abc'], InvalidOptionException::class, 'The value "abc" is not valid for the "level" option. Supported values are "1", "2".'];
        yield 'empty option' => [['enum' => 'image', '--level' => ''], InvalidOptionException::class, 'The value "" is not valid for the "level" option. Supported values are "1", "2".'];
        yield 'nullable option' => [['enum' => 'image', '--kind' => 'nope'], InvalidOptionException::class, 'The value "nope" is not valid for the "kind" option. Supported values are "image", "video".'];
    }

    public function testInvalidEnumOnMapInputWithAskProperty()
    {
        $command = new Command('foo');
        $command->setCode(static fn (#[MapInput] IntEnumAskInputDto $input): int => Command::SUCCESS);

        $this->expectException(InvalidArgumentException::class);
        $this->expectExceptionMessage('The value "abc" is not valid for the "enum" argument. Supported values are "1", "2".');

        (new CommandTester($command))->execute(['enum' => 'abc'], ['interactive' => true]);
    }

    public function testInvalidDateOnMapInputWithInteractMethod()
    {
        $command = new Command('foo');
        $command->setCode(static fn (#[MapInput] DateInteractInputDto $input): int => Command::SUCCESS);

        $this->expectException(\RuntimeException::class);
        $this->expectExceptionMessageMatches('/^Invalid date given for property "\$since"\.$/');

        (new CommandTester($command))->execute(['--since' => 'garbage'], ['interactive' => true]);
    }

    public function testTimestampOnMapInputWithInteractMethod()
    {
        $command = new Command('foo');
        $command->setCode(static function (#[MapInput] DateInteractInputDto $input): int {
            Assert::assertSame('2001-05-11 00:42:00', $input->since->format('Y-m-d H:i:s'));

            return Command::SUCCESS;
        });

        $tester = new CommandTester($command);
        $tester->execute(['--since' => '989541720'], ['interactive' => true]);

        $tester->assertCommandIsSuccessful();
    }

    public function testUidOnMapInputWithInteractMethod()
    {
        $command = new Command('foo');
        $command->setCode(static function (#[MapInput] UidInteractInputDto $input): int {
            Assert::assertEquals(new UuidV7('019a4bd4-a1e5-7c3f-9d2e-2f6a8b1c3d4e'), $input->id);
            Assert::assertEquals(new Ulid('01JBJ1H0FCGQW2YDNKD9GAV9V5'), $input->ref);

            return Command::SUCCESS;
        });

        $tester = new CommandTester($command);
        $tester->execute(['id' => '019a4bd4-a1e5-7c3f-9d2e-2f6a8b1c3d4e', '--ref' => '01JBJ1H0FCGQW2YDNKD9GAV9V5'], ['interactive' => true]);

        $tester->assertCommandIsSuccessful();
    }

    public function testInputFileOnMapInputWithInteractMethod()
    {
        $command = new Command('foo');
        $command->setCode(static function (#[MapInput] InputFileInteractInputDto $input): int {
            Assert::assertInstanceOf(InputFile::class, $input->file);
            Assert::assertSame(__FILE__, $input->file->getPathname());

            return Command::SUCCESS;
        });

        $tester = new CommandTester($command);
        $tester->execute(['file' => __FILE__], ['interactive' => true]);

        $tester->assertCommandIsSuccessful();
    }

    public function testValueLessUnionOptionOnMapInputWithInteractMethod()
    {
        $command = new Command('foo');
        $command->setCode(static function (#[MapInput] ValueInteractInputDto $input): int {
            Assert::assertTrue($input->label);

            return Command::SUCCESS;
        });

        $tester = new CommandTester($command);
        $tester->execute(['--label' => null], ['interactive' => true]);

        $tester->assertCommandIsSuccessful();
    }

    public function testEmptyValuesOnMapInputWithInteractMethod()
    {
        $command = new Command('foo');
        $command->setCode(static function (#[MapInput] ValueInteractInputDto $input): int {
            Assert::assertNull($input->since);
            Assert::assertNull($input->file);

            return Command::SUCCESS;
        });

        $tester = new CommandTester($command);
        $tester->execute(['--since' => '', '--file' => ''], ['interactive' => true]);

        $tester->assertCommandIsSuccessful();
    }

    public function testListsOnMapInputWithInteractMethod()
    {
        $command = new Command('foo');
        $command->setCode(static fn (#[MapInput] ListInteractInputDto $input): int => Command::SUCCESS);

        $tester = new CommandTester($command);
        $tester->execute(['--kinds' => ['image', 'video'], '--files' => [__FILE__]], ['interactive' => true]);

        $tester->assertCommandIsSuccessful();
    }

    #[DataProvider('provideInvalidValuesOnMapInput')]
    public function testInvalidValuesOnMapInputWithInteractMethod(array $input, string $exception, string $message)
    {
        $command = new Command('foo');
        $command->setCode(static fn (#[MapInput] ValueInteractInputDto $input): int => Command::SUCCESS);

        $this->expectException($exception);
        $this->expectExceptionMessage($message);

        (new CommandTester($command))->execute($input, ['interactive' => true]);
    }

    public static function provideInvalidValuesOnMapInput(): iterable
    {
        yield 'int argument' => [['number' => 'abc'], InvalidArgumentException::class, 'The value "abc" is not valid for the "number" argument. Expected a value of type "int".'];
        yield 'empty int argument' => [['number' => ''], InvalidArgumentException::class, 'The value "" is not valid for the "number" argument. Expected a value of type "int".'];
        yield 'float option' => [['--ratio' => 'half'], InvalidOptionException::class, 'The value "half" is not valid for the "ratio" option. Expected a value of type "float".'];
        yield 'uid option' => [['--ref' => 'nope'], InvalidOptionException::class, 'The uid for the "--ref" option is invalid.'];
        yield 'empty uid option' => [['--ref' => ''], InvalidOptionException::class, 'The uid for the "--ref" option is invalid.'];
    }

    #[DataProvider('provideCodeWithoutObject')]
    public function testAskWhenCodeHasNoObject(callable $code)
    {
        $command = new Command('foo');
        $command->setCode($code);

        $tester = new CommandTester($command);
        $tester->setInputs(['Alice']);
        $tester->execute([], ['interactive' => true]);

        self::assertStringEndsWith('Hello Alice', $tester->getDisplay());
    }

    public static function provideCodeWithoutObject(): iterable
    {
        yield 'static closure' => [static function (OutputInterface $output, #[Argument] #[Ask('What is your name?')] string $name): int {
            $output->write('Hello '.$name);

            return Command::SUCCESS;
        }];
        yield 'function' => [__NAMESPACE__.'\askName'];
        yield 'static method' => [[StaticAskWithInteractCommand::class, 'execute']];
        yield 'static closure declared in a class' => [StaticAskWithInteractCommand::getStaticClosure()];
    }

    public function testNumericUnionOptionIsConvertedOrRejected()
    {
        $command = new Command('foo');
        $command->setCode(static function (
            #[Option] bool|int $limit = false,
            #[Option] bool|float $ratio = false,
            #[Option] bool|string $label = false,
        ) use (&$received): int {
            $received = [$limit, $ratio, $label];

            return Command::SUCCESS;
        });

        $command->run(new ArgvInput(['foo']), new NullOutput());
        self::assertSame([false, false, false], $received);

        $command->run(new ArgvInput(['foo', '--limit', '--ratio', '--label']), new NullOutput());
        self::assertSame([true, true, true], $received);

        $command->run(new ArgvInput(['foo', '--limit=007', '--ratio=1.5', '--label=abc']), new NullOutput());
        self::assertSame([7, 1.5, 'abc'], $received);

        $command->run(new ArgvInput(['foo', '--limit=0', '--ratio=0.0']), new NullOutput());
        self::assertSame([0, 0.0, false], $received);

        foreach ([
            [['foo', '--limit=abc'], 'The value "abc" is not valid for the "limit" option. Expected a value of type "int".'],
            [['foo', '--limit='], 'The value "" is not valid for the "limit" option. Expected a value of type "int".'],
            [['foo', '--ratio=half'], 'The value "half" is not valid for the "ratio" option. Expected a value of type "float".'],
        ] as [$argv, $expectedMessage]) {
            try {
                $command->run(new ArgvInput($argv), new NullOutput());
                self::fail(\sprintf('Expected InvalidOptionException for %s.', implode(' ', $argv)));
            } catch (InvalidOptionException $e) {
                self::assertSame($expectedMessage, $e->getMessage());
            }
        }
    }

    public function testAskDefaultIsRejectedForArrayArgument()
    {
        $command = new Command('foo');
        $command->setCode(static function (#[Argument] #[Ask('Add a value', default: 0)] array $values) {});

        $this->expectException(LogicException::class);
        $this->expectExceptionMessage('The "Symfony\Component\Console\Attribute\Ask::$default" value is not supported for the array "$values"');

        $command->getDefinition();
    }

    public function testExecuteHasPriorityOverInvokeMethod()
    {
        $command = new class extends Command {
            public string $called;

            protected function execute(InputInterface $input, OutputInterface $output): int
            {
                $this->called = __FUNCTION__;

                return 0;
            }

            public function __invoke(): int
            {
                $this->called = __FUNCTION__;

                return 0;
            }
        };

        $command->run(new ArrayInput([]), new NullOutput());
        $this->assertSame('execute', $command->called);
    }

    public function testCallInvokeMethodWhenExtendingCommandClass()
    {
        $command = new class extends Command {
            public string $called;

            public function __invoke(): int
            {
                $this->called = __FUNCTION__;

                return 0;
            }
        };

        $command->run(new ArrayInput([]), new NullOutput());
        $this->assertSame('__invoke', $command->called);
    }

    public function testInvalidReturnType()
    {
        $command = new Command('foo');
        $command->setCode(new class {
            public function __invoke()
            {
            }
        });

        $this->expectException(\TypeError::class);
        $this->expectExceptionMessage('The command "foo" must return an integer value in the "__invoke" method, but "null" was returned.');

        $command->run(new ArrayInput([]), new NullOutput());
    }

    public function testGetCode()
    {
        $invokableTestCommand = new InvokableTestCommand();
        $command = new Command(null, $invokableTestCommand);

        $this->assertSame($invokableTestCommand, $command->getCode());
    }

    #[DataProvider('provideInputArguments')]
    public function testInputArguments(array $parameters, array $expected)
    {
        $command = new Command('foo');
        $command->setCode(function (
            #[Argument] string $a,
            #[Argument] ?string $b,
            #[Argument] string $c = '',
            #[Argument] array $d = [],
        ) use ($expected): int {
            $this->assertSame($expected[0], $a);
            $this->assertSame($expected[1], $b);
            $this->assertSame($expected[2], $c);
            $this->assertSame($expected[3], $d);

            return 0;
        });

        $command->run(new ArrayInput($parameters), new NullOutput());
    }

    public static function provideInputArguments(): \Generator
    {
        yield 'required & defaults' => [['a' => 'x'], ['x', null, '', []]];
        yield 'required & with-value' => [['a' => 'x', 'b' => 'y', 'c' => 'z', 'd' => ['d']], ['x', 'y', 'z', ['d']]];
        yield 'required & without-value' => [['a' => 'x', 'b' => null, 'c' => null, 'd' => null], ['x', null, '', []]];
    }

    #[DataProvider('provideBinaryInputOptions')]
    public function testBinaryInputOptions(array $parameters, array $expected)
    {
        $command = new Command('foo');
        $command->setCode(function (
            #[Option] bool $a = true,
            #[Option] bool $b = false,
            #[Option] ?bool $c = null,
        ) use ($expected): int {
            $this->assertSame($expected[0], $a);
            $this->assertSame($expected[1], $b);
            $this->assertSame($expected[2], $c);

            return 0;
        });

        $command->run(new ArrayInput($parameters), new NullOutput());
    }

    public static function provideBinaryInputOptions(): \Generator
    {
        yield 'defaults' => [[], [true, false, null]];
        yield 'positive' => [['--a' => null, '--b' => null, '--c' => null], [true, true, true]];
        yield 'negative' => [['--no-a' => null, '--no-c' => null], [false, false, false]];
    }

    #[DataProvider('provideNonBinaryInputOptions')]
    public function testNonBinaryInputOptions(array $parameters, array $expected)
    {
        $command = new Command('foo');
        $command->setCode(function (
            #[Option] string $a = '',
            #[Option] array $b = [],
            #[Option] array $c = ['a', 'b'],
            #[Option] bool|string $d = false,
            #[Option] ?string $e = null,
            #[Option] ?array $f = null,
            #[Option] int $g = 0,
            #[Option] ?int $h = null,
            #[Option] float $i = 0.0,
            #[Option] ?float $j = null,
            #[Option] bool|int $k = false,
            #[Option] bool|float $l = false,
        ) use ($expected): int {
            $this->assertSame($expected[0], $a);
            $this->assertSame($expected[1], $b);
            $this->assertSame($expected[2], $c);
            $this->assertSame($expected[3], $d);
            $this->assertSame($expected[4], $e);
            $this->assertSame($expected[5], $f);
            $this->assertSame($expected[6], $g);
            $this->assertSame($expected[7], $h);
            $this->assertSame($expected[8], $i);
            $this->assertSame($expected[9], $j);
            $this->assertSame($expected[10], $k);
            $this->assertSame($expected[11], $l);

            return 0;
        });

        $command->run(new ArrayInput($parameters), new NullOutput());
    }

    public static function provideNonBinaryInputOptions(): \Generator
    {
        yield 'defaults' => [
            [],
            ['', [], ['a', 'b'], false, null, null, 0, null, 0.0, null, false, false],
        ];
        yield 'with-value' => [
            ['--a' => 'x', '--b' => ['z'], '--c' => ['c', 'd'], '--d' => 'v', '--e' => 'w', '--f' => ['q'], '--g' => 1, '--h' => 2, '--i' => 3.1, '--j' => 4.2, '--k' => 5, '--l' => 6.3],
            ['x', ['z'], ['c', 'd'], 'v', 'w', ['q'], 1, 2, 3.1, 4.2, 5, 6.3],
        ];
        yield 'without-value' => [
            ['--d' => null, '--k' => null, '--l' => null],
            ['', [], ['a', 'b'], true, null, null, 0, null, 0.0, null, true, true],
        ];
    }

    #[DataProvider('provideInvalidOptionDefinitions')]
    public function testInvalidOptionDefinition(callable $code)
    {
        $command = new Command('foo');
        $command->setCode($code);

        $this->expectException(LogicException::class);

        $command->getDefinition();
    }

    public static function provideInvalidOptionDefinitions(): \Generator
    {
        yield 'no-default' => [
            static function (#[Option] string $a) {},
        ];
        yield 'nullable-bool-default-true' => [
            static function (#[Option] ?bool $a = true) {},
        ];
        yield 'nullable-bool-default-false' => [
            static function (#[Option] ?bool $a = false) {},
        ];
        yield 'invalid-union-type' => [
            static function (#[Option] array|bool $a = false) {},
        ];
        yield 'union-type-cannot-allow-null' => [
            static function (#[Option] string|bool|null $a = null) {},
        ];
        yield 'union-type-default-true' => [
            static function (#[Option] string|bool $a = true) {},
        ];
        yield 'union-type-default-string' => [
            static function (#[Option] string|bool $a = 'foo') {},
        ];
        yield 'nullable-string-not-null-default' => [
            static function (#[Option] ?string $a = 'foo') {},
        ];
        yield 'nullable-array-not-null-default' => [
            static function (#[Option] ?array $a = []) {},
        ];
    }

    public function testInvalidRequiredValueOptionEvenWithDefault()
    {
        $command = new Command('foo');
        $command->setCode(static function (#[Option] string $a = 'a') {});

        $this->expectException(InvalidOptionException::class);
        $this->expectExceptionMessage('The "--a" option requires a value.');

        $command->run(new ArrayInput(['--a' => null]), new NullOutput());
    }

    public function testIntUnionOptionRejectsOutOfRangeValue()
    {
        $command = new Command('foo');
        $command->setCode(static function (#[Option] bool|int $limit = false) use (&$received): int {
            $received = $limit;

            return Command::SUCCESS;
        });

        $command->run(new ArrayInput(['--limit' => (string) \PHP_INT_MAX]), new NullOutput());

        self::assertSame(\PHP_INT_MAX, $received);

        $command->run(new ArrayInput(['--limit' => '1e3']), new NullOutput());

        self::assertSame(1000, $received);

        self::expectException(InvalidOptionException::class);
        self::expectExceptionMessage('The value "9223372036854775808" is not valid for the "limit" option. Expected a value of type "int".');

        $command->run(new ArrayInput(['--limit' => '9223372036854775808']), new NullOutput());
    }

    public function testMapInputWithReadonlyProperties()
    {
        $command = new Command('foo');
        $command->setCode(static function (OutputInterface $output, #[MapInput] ReadonlyInputDto $input): int {
            $output->write($input->name.' '.$input->nested->label);

            return 0;
        });

        $input = new ArrayInput(['name' => 'Alice', '--label' => 'admin']);
        $input->setInteractive(false);
        $command->run($input, $output = new BufferedOutput());

        $this->assertSame('Alice admin', $output->fetch());

        $command->run(new ArrayInput(['--label' => 'admin']), $output);

        $this->assertSame('Bob admin', $output->fetch());
    }

    public function testMapInputWithPromotedProperties()
    {
        $command = new Command('foo');
        $command->setCode(static function (OutputInterface $output, #[MapInput] PromotedInputDto $input): int {
            $output->write($input->name.' '.$input->count);

            return 0;
        });

        $this->assertFalse($command->getDefinition()->getArgument('name')->isRequired());

        $command->run(new ArrayInput([]), $output = new BufferedOutput());

        $this->assertSame('Bob 42', $output->fetch());

        $command->run(new ArrayInput(['name' => 'Alice', '--count' => '7']), $output);

        $this->assertSame('Alice 7', $output->fetch());
    }

    public function testHelpersInjection()
    {
        $command = new Command('foo');
        $command->setApplication(new Application());
        $command->setCode(function (
            InputInterface $input,
            OutputInterface $output,
            Cursor $cursor,
            SymfonyStyle $io,
            Application $application,
            Command $command,
        ): int {
            $this->addToAssertionCount(1);

            return 0;
        });

        $command->run(new ArrayInput([]), new NullOutput());
    }

    public function testServiceArgumentIsResolvedWhenCommandIsInvokedByAbbreviation()
    {
        $service = new \stdClass();

        $application = new Application();
        $application->setArgumentResolver(new ArgumentResolver([
            new ServiceValueResolver(new ServiceLocator([
                'test:method' => static fn () => new ServiceLocator([
                    's' => static fn () => $service,
                ]),
            ])),
        ]));

        $command = new Command('test:method');
        $command->setCode(static function (\stdClass $s) use ($service): int {
            Assert::assertSame($service, $s);

            return 0;
        });

        $application->addCommand($command);
        $application->setAutoExit(false);

        // "t:m" is an abbreviation resolved by Application::find() to "test:method"; the service locator
        // registered by RegisterCommandArgumentLocatorsPass is only keyed by the canonical command name,
        // so the resolver must not key its lookup off the raw, still-abbreviated user input.
        $tester = new ApplicationTester($application);
        $tester->run(['command' => 't:m']);

        $tester->assertCommandIsSuccessful();
    }

    public function testServiceArgumentIsResolvedDuringInteractWhenCommandIsInvokedByAbbreviation()
    {
        $application = new Application();
        $application->setArgumentResolver(new ArgumentResolver([
            new ServiceValueResolver(new ServiceLocator([
                'test:method' => static fn () => new ServiceLocator([
                    's' => static fn () => new \stdClass(),
                ]),
            ])),
        ]));

        $command = new Command('test:method');
        $command->setCode(new InvokableWithServiceArgumentDuringInteractTestCommand());

        $application->addCommand($command);
        $application->setAutoExit(false);

        // The #[Interact] method runs before Command::run() gets a chance to validate its input, so the
        // "command" argument normalization must happen early enough to also cover this resolution pass.
        $tester = new ApplicationTester($application);
        $tester->run(['command' => 't:m'], ['interactive' => true]);

        $tester->assertCommandIsSuccessful();
    }

    public function testNullableHelpersInjection()
    {
        $application = new Application();

        $command = new Command('foo');
        $command->setCode(static function (
            ?InputInterface $input,
            ?OutputInterface $output,
            ?Cursor $cursor,
            ?SymfonyStyle $io,
            ?Application $app,
            ?Command $cmd,
            #[Argument] ?string $name = null,
            #[Option] ?string $format = null,
        ) use ($command, $application): int {
            Assert::assertInstanceOf(InputInterface::class, $input);
            Assert::assertInstanceOf(OutputInterface::class, $output);
            Assert::assertInstanceOf(Cursor::class, $cursor);
            Assert::assertInstanceOf(SymfonyStyle::class, $io);
            Assert::assertSame($application, $app);
            Assert::assertSame($command, $cmd);
            Assert::assertSame('test', $name);
            Assert::assertSame('json', $format);

            return 0;
        });

        $application->addCommand($command);

        $tester = new CommandTester($command);
        $tester->execute(['name' => 'test', '--format' => 'json']);

        $tester->assertCommandIsSuccessful();
    }

    public function testNullableApplicationInjectionWithoutApplication()
    {
        $command = new Command('foo');
        $command->setCode(static function (
            ?Application $app,
            #[Argument] ?string $name = null,
            #[Option] ?string $format = null,
        ): int {
            Assert::assertNull($app);
            Assert::assertSame('test', $name);
            Assert::assertSame('json', $format);

            return 0;
        });

        $tester = new CommandTester($command);
        $tester->execute(['name' => 'test', '--format' => 'json']);

        $tester->assertCommandIsSuccessful();
    }

    public function testDefaultArgumentResolversWithoutApplication()
    {
        $command = new Command('foo');
        $command->setCode(static function (
            \DateTime $date,
            #[Argument] string $name = 'default',
        ): int {
            Assert::assertInstanceOf(\DateTime::class, $date);
            Assert::assertSame('test', $name);

            return 0;
        });

        $tester = new CommandTester($command);
        $tester->execute(['name' => 'test']);

        $tester->assertCommandIsSuccessful();
    }

    public function testDefaultArgumentResolversWithMapDateTimeArgument()
    {
        $command = new Command('foo');
        $command->setCode(static function (
            #[Argument, MapDateTime]
            \DateTimeImmutable $date,
        ): int {
            Assert::assertInstanceOf(\DateTimeImmutable::class, $date);
            Assert::assertSame('2026-01-15', $date->format('Y-m-d'));

            return 0;
        });

        $tester = new CommandTester($command);
        $tester->execute(['date' => '2026-01-15']);

        $tester->assertCommandIsSuccessful();
    }

    public function testCustomArgumentResolverViaApplication()
    {
        $customArgumentResolver = new ArgumentResolver([
            new CustomTypeValueResolver(),
            ...ArgumentResolver::getDefaultArgumentValueResolvers(),
        ]);

        $application = new Application();
        $application->setArgumentResolver($customArgumentResolver);

        $command = new Command('foo');
        $command->setCode(static function (
            CustomType $custom,
            #[Argument] string $name = 'default',
        ): int {
            Assert::assertInstanceOf(CustomType::class, $custom);
            Assert::assertSame('resolved:from-app-test', $custom->value);
            Assert::assertSame('app-test', $name);

            return 0;
        });

        $application->addCommand($command);

        $tester = new CommandTester($command);
        $tester->execute(['name' => 'app-test']);

        $tester->assertCommandIsSuccessful();
    }

    public function testCommandInjection()
    {
        $application = new Application();

        $command = new Command('test-cmd');
        $command->setCode(static function (
            Command $cmd,
            #[Argument] string $arg = 'default',
        ): int {
            Assert::assertInstanceOf(Command::class, $cmd);
            Assert::assertSame('test-cmd', $cmd->getName());
            Assert::assertSame('value', $arg);

            return 0;
        });

        $application->addCommand($command);

        $tester = new CommandTester($command);
        $tester->execute(['arg' => 'value']);

        $tester->assertCommandIsSuccessful();
    }

    public function getSuggestedRoles(CompletionInput $input): array
    {
        return ['ROLE_ADMIN', 'ROLE_USER'];
    }

    public static function generateBioDescription(): string
    {
        return 'Generated bio description';
    }

    public function testAskWithInputFileAndConstraints()
    {
        if (!\extension_loaded('fileinfo')) {
            $this->markTestSkipped('The "fileinfo" extension is required for this test.');
        }

        $pngData = base64_decode('iVBORw0KGgoAAAANSUhEUgAAAAEAAAABCAYAAAAfFcSJAAAADUlEQVR42mNk+M9QDwADhgGAWjR9awAAAABJRU5ErkJggg==');
        $tempFile = sys_get_temp_dir().'/test_image_'.uniqid().'.png';
        file_put_contents($tempFile, $pngData);

        try {
            $tester = new CommandTester(new InvokableWithInputFileAndConstraintsTestCommand());
            $tester->setInputs([$tempFile]);
            $tester->execute([], ['interactive' => true]);
            $tester->assertCommandIsSuccessful();

            self::assertStringContainsString('Provide an image file:', $tester->getDisplay());
            self::assertStringContainsString('Filename:', $tester->getDisplay());
            self::assertStringContainsString('Valid: yes', $tester->getDisplay());
        } finally {
            @unlink($tempFile);
        }
    }

    public function testAskWithVariadicInputFilesCollectsAndStacks()
    {
        $a = sys_get_temp_dir().'/sf_input_files_a_'.uniqid().'.txt';
        $b = sys_get_temp_dir().'/sf_input_files_b_'.uniqid().'.txt';
        file_put_contents($a, 'a');
        file_put_contents($b, 'b');

        try {
            $tester = new CommandTester(new InvokableWithInputFilesVariadicTestCommand());
            // First answer drops two files at once, the second stacks one more, an empty answer ends.
            $tester->setInputs(["$a $b", $a, '']);
            $tester->execute([], ['interactive' => true]);
            $tester->assertCommandIsSuccessful();

            self::assertStringContainsString('Provide files:', $tester->getDisplay());
            self::assertStringContainsString('Count: 3', $tester->getDisplay());
        } finally {
            @unlink($a);
            @unlink($b);
        }
    }

    public function testAskWithCustomValidatorIsNotOverwritten()
    {
        $tester = new CommandTester(new InvokableWithCustomValidatorTestCommand());
        $tester->setInputs(['invalid', 'valid']);
        $tester->execute([], ['interactive' => true]);
        $tester->assertCommandIsSuccessful();

        self::assertStringContainsString('Enter a value:', $tester->getDisplay());
        self::assertStringContainsString('Value must be "valid"', $tester->getDisplay());
        self::assertStringContainsString('Value: valid', $tester->getDisplay());
    }

    public function testSignalsOfAnInvokableWrappedInAClosure()
    {
        $invokable = new class implements SignalableCommandInterface {
            public array $handled = [];

            public function __invoke(): int
            {
                return 0;
            }

            public function run(): int
            {
                return 0;
            }

            public function getSubscribedSignals(): array
            {
                return [1, 2];
            }

            public function handleSignal(int $signal, int|false $previousExitCode = 0): int|false
            {
                $this->handled[] = $signal;

                return 3;
            }
        };

        foreach ([\Closure::fromCallable($invokable), \Closure::fromCallable([$invokable, 'run']), $invokable->run(...)] as $code) {
            $command = new Command('signal');
            $command->setCode($code);

            $this->assertSame([1, 2], $command->getSubscribedSignals());
            $this->assertSame(3, $command->handleSignal(1));
        }

        $this->assertSame([1, 1, 1], $invokable->handled);
    }

    public function testAClosureBoundToTheCommandDoesNotHandleItsSignals()
    {
        $command = new class('signal') extends Command {
            public function __construct(string $name)
            {
                parent::__construct($name);
                $this->setCode(static fn () => 0);
            }
        };

        $this->assertSame([], $command->getSubscribedSignals());
        $this->assertFalse($command->handleSignal(1));
    }
}

enum StringEnum: string
{
    case Image = 'image';
    case Video = 'video';
}

class CustomType
{
    public function __construct(public string $value)
    {
    }
}

class CustomTypeValueResolver implements ValueResolverInterface
{
    public function resolve(string $argumentName, InputInterface $input, ReflectionMember $member): iterable
    {
        $type = $member->getType();

        if (!$type instanceof \ReflectionNamedType || CustomType::class !== $type->getName()) {
            return [];
        }

        $name = $input->hasArgument('name') ? $input->getArgument('name') : 'default';

        yield new CustomType('resolved:from-'.$name);
    }
}

enum IntEnum: int
{
    case One = 1;
    case Two = 2;
}

final class IntEnumAskInputDto
{
    #[Argument]
    #[Ask('Pick a value')]
    public IntEnum $enum;
}

final class DateInteractInputDto
{
    #[Option]
    public ?\DateTimeImmutable $since = null;

    #[Interact]
    public function interact(): void
    {
    }
}

final class EnumInteractInputDto
{
    #[Argument]
    public StringEnum $enum;

    #[Option]
    public IntEnum $level = IntEnum::One;

    #[Option]
    public ?StringEnum $kind = null;

    #[Interact]
    public function interact(): void
    {
        $this->kind ??= StringEnum::Video;
    }
}

final class UidInteractInputDto
{
    #[Argument]
    public UuidV7 $id;

    #[Option]
    public ?Ulid $ref = null;

    #[Interact]
    public function interact(): void
    {
    }
}

final class InputFileInteractInputDto
{
    #[Argument]
    public InputFile $file;

    #[Interact]
    public function interact(): void
    {
    }
}

final class ValueInteractInputDto
{
    #[Argument]
    public ?int $number = null;

    #[Option]
    public bool|string $label = false;

    #[Option]
    public ?float $ratio = null;

    #[Option]
    public ?\DateTimeImmutable $since = null;

    #[Option]
    public ?Ulid $ref = null;

    #[Option]
    public ?InputFile $file = null;

    #[Interact]
    public function interact(): void
    {
    }
}

final class ListInteractInputDto
{
    /** @var list<StringEnum> */
    #[Option]
    public array $kinds = [];

    /** @var list<InputFile> */
    #[Option]
    public array $files = [];

    #[Interact]
    public function interact(): void
    {
        Assert::assertSame([StringEnum::Image, StringEnum::Video], $this->kinds);
        Assert::assertContainsOnlyInstancesOf(InputFile::class, $this->files);
    }
}

final class IntAskInputDto
{
    #[Argument]
    #[Ask('Enter a count')]
    public int $count;
}

final class BoolInputDto
{
    #[Argument]
    public bool $enabled;
}

final class StaticAskWithInteractCommand
{
    public static function execute(OutputInterface $output, #[Argument] #[Ask('What is your name?')] string $name): int
    {
        $output->write('Hello '.$name);

        return Command::SUCCESS;
    }

    public static function getStaticClosure(): \Closure
    {
        return static fn (OutputInterface $output, #[Argument] #[Ask('What is your name?')] string $name): int => self::execute($output, $name);
    }

    #[Interact]
    public function interact(InputInterface $input): void
    {
        $input->setArgument('name', 'Bob');
    }
}

function askName(OutputInterface $output, #[Argument] #[Ask('What is your name?')] string $name): int
{
    $output->write('Hello '.$name);

    return Command::SUCCESS;
}

final class UidAndDateAskInputDto
{
    #[Argument]
    #[Ask('Id?')]
    public UuidV7 $id;

    #[Argument]
    #[Ask('Created at?')]
    public \DateTimeImmutable $createdAt;

    #[Argument]
    #[Ask('Updated at?')]
    public \DateTimeInterface $updatedAt;
}

final class UidWithValidatorAskInputDto
{
    #[Argument]
    #[Ask('Id?', validator: 'strtolower')]
    public UuidV7 $id;
}

final class UidAndDateAskChoiceInputDto
{
    #[Argument]
    #[AskChoice('Id?', ['019a4bd4-a1e5-7c3f-9d2e-2f6a8b1c3d4e', '019a4bd4-a1e5-7c3f-9d2e-2f6a8b1c3d4f'])]
    public UuidV7 $id;

    #[Argument]
    #[AskChoice('Created at?', ['2026-01-02', '2026-01-03'])]
    public \DateTimeImmutable $createdAt;
}
