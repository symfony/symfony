<?php

/*
 * This file is part of the Symfony package.
 *
 * (c) Fabien Potencier <fabien@symfony.com>
 *
 * For the full copyright and license information, please view the LICENSE
 * file that was distributed with this source code.
 */

namespace Symfony\Component\Console\Tests\Input;

use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;
use Symfony\Component\Console\Exception\InvalidOptionException;
use Symfony\Component\Console\Input\ArrayInput;
use Symfony\Component\Console\Input\InputArgument;
use Symfony\Component\Console\Input\InputDefinition;
use Symfony\Component\Console\Input\InputOption;
use Symfony\Component\Console\Input\StringInput;

class ArrayInputTest extends TestCase
{
    public function testGetUnparsedTokens()
    {
        $definition = new InputDefinition([new InputArgument('command', InputArgument::REQUIRED), new InputOption('verbose', 'v', InputOption::VALUE_NONE)]);
        $definition->setIgnoreExtraArguments(true);

        $input = new ArrayInput(['command' => 'docker', '--verbose' => true, 'compose', '--file' => 'app.yaml', 'up']);
        $input->bind($definition);

        $this->assertSame('docker', $input->getArgument('command'));
        $this->assertTrue($input->getOption('verbose'));
        $this->assertSame(['compose', '--file=app.yaml', 'up'], $input->getUnparsedTokens());
    }

    public function testGetUnparsedTokensFillsPositionalParametersInOrder()
    {
        $definition = new InputDefinition([new InputArgument('command', InputArgument::REQUIRED)]);
        $definition->setIgnoreExtraArguments(true);

        $input = new ArrayInput(['docker', 'compose', 'up']);
        $input->bind($definition);

        $this->assertSame('docker', $input->getArgument('command'));
        $this->assertSame(['compose', 'up'], $input->getUnparsedTokens());
    }

    public function testGetUnparsedTokensSeparateNamedArguments()
    {
        $definition = new InputDefinition([new InputArgument('command')]);
        $definition->setIgnoreExtraArguments(true);

        $input = new ArrayInput(['deploy', 'target' => 'rollback']);
        $input->bind($definition);

        $this->assertSame(['--', 'rollback'], $input->getUnparsedTokens());
    }

    public function testGetUnparsedTokensKeepOptionsBeforeTheSeparator()
    {
        $definition = new InputDefinition([new InputArgument('command'), new InputOption('force', 'f', InputOption::VALUE_NONE)]);
        $definition->setIgnoreExtraArguments(true);

        $input = new ArrayInput(['docker', 'compose', 'name' => 'web', '--force' => true]);
        $input->bind($definition);

        $this->assertSame(['compose', '--force', '--', 'web'], $input->getUnparsedTokens());
    }

    public function testGetUnparsedTokensOfOptionsSetToFalse()
    {
        $definition = new InputDefinition([
            new InputArgument('command'),
            new InputOption('ansi', null, InputOption::VALUE_NEGATABLE),
            new InputOption('none', null, InputOption::VALUE_NONE),
            new InputOption('flag', null, InputOption::VALUE_REQUIRED),
        ]);
        $definition->setIgnoreExtraArguments(true);

        $input = new ArrayInput(['deploy', 'extra', '--ansi' => false, '--none' => false, '--flag' => 'x']);
        $input->bind($definition);

        $this->assertSame(['extra', '--no-ansi', '--flag=x'], $input->getUnparsedTokens());
    }

    public function testGetUnparsedTokensSkipFalseOptionsAndKeepEmptyValues()
    {
        $definition = new InputDefinition([new InputArgument('command'), new InputOption('flag', null, InputOption::VALUE_REQUIRED)]);
        $definition->setIgnoreExtraArguments(true);

        $input = new ArrayInput(['docker', 'compose', '--flag' => '', '--force' => false, '-f' => false, '--file' => ['', 'app.yaml'], '-p' => '', '--build' => true]);
        $input->bind($definition);

        $this->assertSame(['compose', '--flag=', '--file=', '--file=app.yaml', '-p', '', '--build'], $input->getUnparsedTokens());
    }

    public function testGetUnparsedTokensStartAtAPositionalDoubleDash()
    {
        $definition = new InputDefinition([new InputArgument('command'), new InputArgument('name', InputArgument::OPTIONAL)]);
        $definition->setIgnoreExtraArguments(true);

        $input = new ArrayInput(['deploy', '--', 'prod']);
        $input->bind($definition);

        $this->assertSame(['command' => 'deploy', 'name' => null], $input->getArguments());
        $this->assertSame(['--', 'prod'], $input->getUnparsedTokens());
    }

    public function testPositionalParametersFillTheFirstFreeArgument()
    {
        $definition = new InputDefinition([new InputArgument('command'), new InputArgument('command_name', InputArgument::OPTIONAL)]);
        $definition->setIgnoreExtraArguments(true);

        $input = new ArrayInput(['command_name' => 'docker', 'help']);
        $input->bind($definition);

        $this->assertSame(['command' => 'help', 'command_name' => 'docker'], $input->getArguments());
        $this->assertSame([], $input->getUnparsedTokens());
    }

    public function testPositionalParametersAppendToAnArrayArgument()
    {
        $definition = new InputDefinition([new InputArgument('names', InputArgument::IS_ARRAY)]);
        $definition->setIgnoreExtraArguments(true);

        $input = new ArrayInput(['a', 'b', 'c']);
        $input->bind($definition);

        $this->assertSame(['a', 'b', 'c'], $input->getArgument('names'));
        $this->assertSame([], $input->getUnparsedTokens());
    }

    public function testGetUnparsedTokensIsEmptyWhenEverythingParses()
    {
        $definition = new InputDefinition([new InputArgument('name')]);
        $definition->setIgnoreExtraArguments(true);

        $input = new ArrayInput(['name' => 'foo']);
        $input->bind($definition);

        $this->assertSame([], $input->getUnparsedTokens());
    }

    public function testIgnoreExtraArgumentsDoesNotIgnoreUnknownOptions()
    {
        $definition = new InputDefinition();
        $definition->setIgnoreExtraArguments(true);

        $this->expectException(InvalidOptionException::class);

        (new ArrayInput(['--nope' => 1]))->bind($definition);
    }

    public function testGetFirstArgument()
    {
        $input = new ArrayInput([]);
        $this->assertNull($input->getFirstArgument(), '->getFirstArgument() returns null if no argument were passed');
        $input = new ArrayInput(['name' => 'Fabien']);
        $this->assertSame('Fabien', $input->getFirstArgument(), '->getFirstArgument() returns the first passed argument');
        $input = new ArrayInput(['--foo' => 'bar', 'name' => 'Fabien']);
        $this->assertSame('Fabien', $input->getFirstArgument(), '->getFirstArgument() returns the first passed argument');
    }

    public function testHasParameterOption()
    {
        $input = new ArrayInput(['name' => 'Fabien', '--foo' => 'bar']);
        $this->assertTrue($input->hasParameterOption('--foo'), '->hasParameterOption() returns true if an option is present in the passed parameters');
        $this->assertFalse($input->hasParameterOption('--bar'), '->hasParameterOption() returns false if an option is not present in the passed parameters');

        $input = new ArrayInput(['--foo']);
        $this->assertTrue($input->hasParameterOption('--foo'), '->hasParameterOption() returns true if an option is present in the passed parameters');

        $input = new ArrayInput(['--foo', '--', '--bar']);
        $this->assertTrue($input->hasParameterOption('--bar'), '->hasParameterOption() returns true if an option is present in the passed parameters');
        $this->assertFalse($input->hasParameterOption('--bar', true), '->hasParameterOption() returns false if an option is present in the passed parameters after an end of options signal');
    }

    public function testGetParameterOption()
    {
        $input = new ArrayInput(['name' => 'Fabien', '--foo' => 'bar']);
        $this->assertSame('bar', $input->getParameterOption('--foo'), '->getParameterOption() returns the option of specified name');
        $this->assertSame('default', $input->getParameterOption('--bar', 'default'), '->getParameterOption() returns the default value if an option is not present in the passed parameters');

        $input = new ArrayInput(['Fabien', '--foo' => 'bar']);
        $this->assertSame('bar', $input->getParameterOption('--foo'), '->getParameterOption() returns the option of specified name');

        $input = new ArrayInput(['--foo', '--', '--bar' => 'woop']);
        $this->assertSame('woop', $input->getParameterOption('--bar'), '->getParameterOption() returns the correct value if an option is present in the passed parameters');
        $this->assertSame('default', $input->getParameterOption('--bar', 'default', true), '->getParameterOption() returns the default value if an option is present in the passed parameters after an end of options signal');
    }

    public function testParseArguments()
    {
        $input = new ArrayInput(['name' => 'foo'], new InputDefinition([new InputArgument('name')]));

        $this->assertSame(['name' => 'foo'], $input->getArguments(), '->parse() parses required arguments');
    }

    public function testPositionalParametersFillTheArgumentSlots()
    {
        $definition = new InputDefinition([new InputArgument('command'), new InputArgument('name', InputArgument::OPTIONAL), new InputArgument('names', InputArgument::IS_ARRAY)]);

        $input = new ArrayInput(['foo', 'bar', 'a', 'b'], $definition);
        $this->assertSame(['command' => 'foo', 'name' => 'bar', 'names' => ['a', 'b']], $input->getArguments());

        $input = new ArrayInput(['command' => 'foo', 'bar'], $definition);
        $this->assertSame(['command' => 'foo', 'name' => 'bar', 'names' => []], $input->getArguments());

        $input = new ArrayInput(['name' => 'bar', 'foo', 'a'], $definition);
        $this->assertSame(['command' => 'foo', 'name' => 'bar', 'names' => ['a']], $input->getArguments());

        $input = new ArrayInput(['name' => 'foo', 'bar'], new InputDefinition([new InputArgument('name')]));
        $this->assertSame(['name' => 'foo'], $input->getArguments(), 'a positional value without a free slot is ignored when its index is in range');
    }

    public function testAPositionalDoubleDashIsSkipped()
    {
        $input = new ArrayInput(['--', 'foo'], new InputDefinition([new InputArgument('name')]));

        $this->assertSame(['name' => 'foo'], $input->getArguments());
    }

    #[DataProvider('provideOptions')]
    public function testParseOptions($input, $options, $expectedOptions, $message)
    {
        $input = new ArrayInput($input, new InputDefinition($options));

        $this->assertSame($expectedOptions, $input->getOptions(), $message);
    }

    public static function provideOptions(): array
    {
        return [
            [
                ['--foo' => 'bar'],
                [new InputOption('foo')],
                ['foo' => 'bar'],
                '->parse() parses long options',
            ],
            [
                ['--foo' => 'bar'],
                [new InputOption('foo', 'f', InputOption::VALUE_OPTIONAL, '', 'default')],
                ['foo' => 'bar'],
                '->parse() parses long options with a default value',
            ],
            [
                [],
                [new InputOption('foo', 'f', InputOption::VALUE_OPTIONAL, '', 'default')],
                ['foo' => 'default'],
                '->parse() uses the default value for long options with value optional which are not passed',
            ],
            [
                ['--foo' => null],
                [new InputOption('foo', 'f', InputOption::VALUE_OPTIONAL, '', 'default')],
                ['foo' => null],
                '->parse() parses long options with a default value',
            ],
            [
                ['-f' => 'bar'],
                [new InputOption('foo', 'f')],
                ['foo' => 'bar'],
                '->parse() parses short options',
            ],
            [
                ['--' => null, '-f' => 'bar'],
                [new InputOption('foo', 'f', InputOption::VALUE_OPTIONAL, '', 'default')],
                ['foo' => 'default'],
                '->parse() does not parse opts after an end of options signal',
            ],
            [
                ['--' => null],
                [],
                [],
                '->parse() does not choke on end of options signal',
            ],
        ];
    }

    #[DataProvider('provideInvalidInput')]
    public function testParseInvalidInput($parameters, $definition, $expectedExceptionMessage)
    {
        $this->expectException(\InvalidArgumentException::class);
        $this->expectExceptionMessage($expectedExceptionMessage);

        new ArrayInput($parameters, $definition);
    }

    public static function provideInvalidInput(): array
    {
        return [
            [
                ['foo' => 'foo'],
                new InputDefinition([new InputArgument('name')]),
                'The "foo" argument does not exist.',
            ],
            [
                ['foo', 'bar'],
                new InputDefinition([new InputArgument('name')]),
                'The "1" argument does not exist.',
            ],
            [
                ['--foo' => null],
                new InputDefinition([new InputOption('foo', 'f', InputOption::VALUE_REQUIRED)]),
                'The "--foo" option requires a value.',
            ],
            [
                ['--foo' => 'foo'],
                new InputDefinition(),
                'The "--foo" option does not exist.',
            ],
            [
                ['-o' => 'foo'],
                new InputDefinition(),
                'The "-o" option does not exist.',
            ],
        ];
    }

    public function testToString()
    {
        $input = new ArrayInput(['-f' => null, '-b' => 'bar', '--foo' => 'b a z', '--lala' => null, 'test' => 'Foo', 'test2' => "A\nB'C"]);
        $this->assertSame('-f -b bar --foo='.escapeshellarg('b a z').' --lala Foo '.escapeshellarg("A\nB'C"), (string) $input);

        $input = new ArrayInput(['-b' => ['bval_1', 'bval_2'], '--f' => ['fval_1', 'fval_2']]);
        $this->assertSame('-b bval_1 -b bval_2 --f=fval_1 --f=fval_2', (string) $input);

        $input = new ArrayInput(['array_arg' => ['val_1', 'val_2']]);
        $this->assertSame('val_1 val_2', (string) $input);

        $input = new ArrayInput(['--verbose' => true, '-q' => true]);
        $this->assertSame('--verbose -q', (string) $input);
    }

    #[DataProvider('unparseProvider')]
    public function testUnparse(?InputDefinition $inputDefinition, ArrayInput $input, ?array $parsedOptions, array $expected)
    {
        if (null !== $inputDefinition) {
            $input->bind($inputDefinition);
        }

        $actual = $input->unparse($parsedOptions);

        self::assertSame($expected, $actual);
    }

    public static function unparseProvider(): iterable
    {
        yield 'empty input and empty definition' => [
            new InputDefinition(),
            new ArrayInput([]),
            null,
            [],
        ];

        yield 'empty input and definition with default values: ignore default values' => [
            new InputDefinition([
                new InputArgument(
                    'argWithDefaultValue',
                    InputArgument::OPTIONAL,
                    'Argument with a default value',
                    'arg1DefaultValue',
                ),
                new InputOption(
                    'optWithDefaultValue',
                    null,
                    InputOption::VALUE_REQUIRED,
                    'Option with a default value',
                    'opt1DefaultValue',
                ),
            ]),
            new ArrayInput([]),
            null,
            [],
        ];

        $completeInputDefinition = new InputDefinition([
            new InputArgument(
                'requiredArgWithoutDefaultValue',
                InputArgument::REQUIRED,
                'Argument without a default value',
            ),
            new InputArgument(
                'optionalArgWithDefaultValue',
                InputArgument::OPTIONAL,
                'Argument with a default value',
                'argDefaultValue',
            ),
            new InputOption(
                'optWithoutDefaultValue',
                null,
                InputOption::VALUE_REQUIRED,
                'Option without a default value',
            ),
            new InputOption(
                'optWithDefaultValue',
                null,
                InputOption::VALUE_REQUIRED,
                'Option with a default value',
                'optDefaultValue',
            ),
        ]);

        yield 'arguments & options: returns all passed options but ignore default values' => [
            $completeInputDefinition,
            new ArrayInput([
                'requiredArgWithoutDefaultValue' => 'argValue',
                '--optWithoutDefaultValue' => 'optValue',
            ]),
            null,
            ['--optWithoutDefaultValue=optValue'],
        ];

        yield 'arguments & options; explicitly pass the default values: the default values are returned' => [
            $completeInputDefinition,
            new ArrayInput([
                'requiredArgWithoutDefaultValue' => 'argValue',
                'optionalArgWithDefaultValue' => 'argDefaultValue',
                '--optWithoutDefaultValue' => 'optValue',
                '--optWithDefaultValue' => 'optDefaultValue',
            ]),
            null,
            [
                '--optWithoutDefaultValue=optValue',
                '--optWithDefaultValue=optDefaultValue',
            ],
        ];

        yield 'arguments & options; no input definition: nothing returned' => [
            null,
            new ArrayInput([
                'requiredArgWithoutDefaultValue' => 'argValue',
                'optionalArgWithDefaultValue' => 'argDefaultValue',
                '--optWithoutDefaultValue' => 'optValue',
                '--optWithDefaultValue' => 'optDefaultValue',
            ]),
            null,
            [],
        ];

        yield 'arguments & options; parsing an argument name instead of an option name: that option is ignored' => [
            $completeInputDefinition,
            new ArrayInput(['requiredArgWithoutDefaultValue' => 'argValue']),
            ['requiredArgWithoutDefaultValue'],
            [],
        ];

        yield 'arguments & options; non passed option: it is ignored' => [
            $completeInputDefinition,
            new ArrayInput(['requiredArgWithoutDefaultValue' => 'argValue']),
            ['optWithDefaultValue'],
            [],
        ];

        yield 'arguments & options; requesting a specific option' => [
            $completeInputDefinition,
            new ArrayInput([
                '--optWithoutDefaultValue' => 'optValue1',
                '--optWithDefaultValue' => 'optValue2',
            ]),
            ['optWithDefaultValue'],
            ['--optWithDefaultValue=optValue2'],
        ];

        yield 'arguments & options; requesting no options' => [
            $completeInputDefinition,
            new ArrayInput([
                '--optWithoutDefaultValue' => 'optValue1',
                '--optWithDefaultValue' => 'optValue2',
            ]),
            [],
            [],
        ];

        $createSingleOptionScenario = static fn (
            InputOption $option,
            array $input,
            array $expected,
        ) => [
            new InputDefinition([$option]),
            new ArrayInput($input),
            null,
            $expected,
        ];

        yield 'option without value' => $createSingleOptionScenario(
            new InputOption(
                'opt',
                null,
                InputOption::VALUE_NONE,
            ),
            ['--opt' => null],
            ['--opt'],
        );

        yield 'option without value by shortcut' => $createSingleOptionScenario(
            new InputOption(
                'opt',
                'o',
                InputOption::VALUE_NONE,
            ),
            ['-o' => null],
            ['--opt'],
        );

        yield 'option with value required' => $createSingleOptionScenario(
            new InputOption(
                'opt',
                null,
                InputOption::VALUE_REQUIRED,
            ),
            ['--opt' => 'foo'],
            ['--opt=foo'],
        );

        yield 'option with non string value (bool)' => $createSingleOptionScenario(
            new InputOption(
                'opt',
                null,
                InputOption::VALUE_REQUIRED,
            ),
            ['--opt' => true],
            ['--opt=1'],
        );

        yield 'option with non string value (int)' => $createSingleOptionScenario(
            new InputOption(
                'opt',
                null,
                InputOption::VALUE_REQUIRED,
            ),
            ['--opt' => 20],
            ['--opt=20'],
        );

        yield 'option with non string value (float)' => $createSingleOptionScenario(
            new InputOption(
                'opt',
                null,
                InputOption::VALUE_REQUIRED,
            ),
            ['--opt' => 5.3],
            ['--opt=5.3'],
        );

        yield 'option with non string value (array of strings)' => $createSingleOptionScenario(
            new InputOption(
                'opt',
                null,
                InputOption::VALUE_REQUIRED | InputOption::VALUE_IS_ARRAY,
            ),
            ['--opt' => ['v1', 'v2', 'v3']],
            ['--opt=v1', '--opt=v2', '--opt=v3'],
        );

        yield 'negatable option (positive)' => $createSingleOptionScenario(
            new InputOption(
                'opt',
                null,
                InputOption::VALUE_NEGATABLE,
            ),
            ['--opt' => null],
            ['--opt'],
        );

        yield 'negatable option (negative)' => $createSingleOptionScenario(
            new InputOption(
                'opt',
                null,
                InputOption::VALUE_NEGATABLE,
            ),
            ['--no-opt' => null],
            ['--no-opt'],
        );

        $createEscapeOptionTokenScenario = static fn (
            string $optionValue,
            ?string $expected,
        ) => [
            new InputDefinition([
                new InputOption(
                    'opt',
                    null,
                    InputOption::VALUE_REQUIRED,
                ),
            ]),
            new ArrayInput([
                '--opt' => $optionValue,
            ]),
            null,
            [
                '--opt='.$expected,
            ],
        ];

        yield 'escape token; string token' => $createEscapeOptionTokenScenario(
            'foo',
            'foo',
        );

        yield 'escape token; escaped string token' => $createEscapeOptionTokenScenario(
            '"foo"',
            '"foo"',
        );

        yield 'escape token; escaped string token with both types of quotes' => $createEscapeOptionTokenScenario(
            '"o_id in(\'20\')"',
            '"o_id in(\'20\')"',
        );

        yield 'escape token; string token with spaces' => $createEscapeOptionTokenScenario(
            'a b c d',
            'a b c d',
        );

        yield 'escape token; string token with line return' => $createEscapeOptionTokenScenario(
            "A\nB'C",
            "A\nB'C",
        );
    }

    public function testToStringSkipsFalseOptions()
    {
        $this->assertSame('foo --verbose', (string) new ArrayInput(['name' => 'foo', '--force' => false, '-f' => false, '--verbose' => true]));
    }

    public function testToStringKeepsEmptyOptionValues()
    {
        $this->assertSame('--foo='.escapeshellarg('').' -b '.escapeshellarg(''), (string) new ArrayInput(['--foo' => '', '-b' => '']));
        $this->assertSame('--foo='.escapeshellarg('').' --foo=bar', (string) new ArrayInput(['--foo' => ['', 'bar']]));
    }

    #[DataProvider('provideArgumentsStartingWithADash')]
    public function testToStringSeparatesArgumentsStartingWithADash(array $parameters, string $expected)
    {
        $input = new ArrayInput(['command' => 'foo'] + $parameters);
        $this->assertSame($expected, (string) $input);

        $definition = new InputDefinition([
            new InputArgument('command'),
            new InputArgument('since'),
            new InputArgument('names', InputArgument::IS_ARRAY),
            new InputOption('limit', 'l', InputOption::VALUE_REQUIRED),
            new InputOption('force', null, InputOption::VALUE_NONE),
        ]);
        $parsedInput = new StringInput((string) $input);
        $this->assertSame('foo', $parsedInput->getFirstArgument());

        $input->bind($definition);
        $parsedInput->bind($definition);
        $this->assertSame($input->getArguments(), $parsedInput->getArguments());
        $this->assertSame($input->getOptions(), $parsedInput->getOptions());
    }

    public static function provideArgumentsStartingWithADash(): iterable
    {
        yield 'short option lookalike' => [['since' => '-1 day'], 'foo -- '.escapeshellarg('-1 day')];
        yield 'long option lookalike' => [['since' => '--force'], 'foo -- --force'];
        yield 'separator' => [['since' => '--'], 'foo -- --'];
        yield 'array argument' => [['since' => 'now', 'names' => ['a', '-b', 'c']], 'foo now -- a -b c'];
        yield 'followed by options' => [['since' => '-1', '-l' => '3', 'names' => ['a'], '--force' => true], 'foo -l 3 --force -- -1 a'];
        yield 'single dash' => [['since' => '-', '-l' => '3'], 'foo - -l 3'];
    }

    public function testToStringKeepsOptionsGivenWithoutAName()
    {
        $this->assertSame('foo bar --force', (string) new ArrayInput(['command' => 'foo', 'bar', '--force']));
        $this->assertSame('foo --force -- -1 bar', (string) new ArrayInput(['command' => 'foo', 'since' => '-1', '--force', 'bar']));
    }

    public function testToStringDoesNotRepeatTheSeparator()
    {
        $this->assertSame('foo -- -1', (string) new ArrayInput(['command' => 'foo', '--', 'since' => '-1']));
        $this->assertSame('foo -- -1 --force', (string) new ArrayInput(['command' => 'foo', '--', '-1', '--force']));
        $this->assertSame('foo bar --', (string) new ArrayInput(['command' => 'foo', 'bar', '--']));
    }

    public function testToStringWithStringableArgument()
    {
        $argument = new class(new \stdClass()) implements \Stringable {
            public function __construct(
                private object $object,
            ) {
            }

            public function __toString(): string
            {
                return '-1';
            }
        };

        $this->assertSame('foo -- -1', (string) new ArrayInput(['command' => 'foo', 'since' => $argument]));
    }

    #[DataProvider('provideValuesWithBackslashes')]
    public function testToStringKeepsBackslashes(string $value, string $expected)
    {
        $input = new ArrayInput(['class' => $value, 'names' => [$value], '--foo' => $value, '--bar' => [$value], '-b' => $value]);
        $this->assertSame("$expected $expected --foo=$expected --bar=$expected -b $expected", (string) $input);

        $parsedInput = new StringInput((string) $input);
        $this->assertSame([$value, $value, '--foo='.$value, '--bar='.$value, '-b', $value], $parsedInput->getRawTokens());
    }

    public static function provideValuesWithBackslashes(): iterable
    {
        yield 'class name' => ['App\Entity\User', 'App\\\\Entity\\\\User'];
        yield 'leading backslash' => ['\App', escapeshellarg('').'\\\\App'];
        yield 'trailing backslash' => ['App\\', 'App\\\\'.escapeshellarg('')];
        yield 'consecutive backslashes' => ['a\\\\b', 'a\\\\'.escapeshellarg('').'\\\\b'];
        yield 'with spaces' => ['a b\n c', escapeshellarg('a b').'\\\\'.escapeshellarg('n c')];
    }
}
