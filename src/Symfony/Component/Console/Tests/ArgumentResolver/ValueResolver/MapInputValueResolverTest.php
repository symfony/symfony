<?php

/*
 * This file is part of the Symfony package.
 *
 * (c) Fabien Potencier <fabien@symfony.com>
 *
 * For the full copyright and license information, please view the LICENSE
 * file that was distributed with this source code.
 */

namespace Symfony\Component\Console\Tests\ArgumentResolver\ValueResolver;

use PHPUnit\Framework\TestCase;
use Symfony\Component\Console\ArgumentResolver\ValueResolver\BackedEnumValueResolver;
use Symfony\Component\Console\ArgumentResolver\ValueResolver\BuiltinTypeValueResolver;
use Symfony\Component\Console\ArgumentResolver\ValueResolver\DateTimeValueResolver;
use Symfony\Component\Console\ArgumentResolver\ValueResolver\InputFileValueResolver;
use Symfony\Component\Console\ArgumentResolver\ValueResolver\MapInputValueResolver;
use Symfony\Component\Console\ArgumentResolver\ValueResolver\UidValueResolver;
use Symfony\Component\Console\Attribute\Argument;
use Symfony\Component\Console\Attribute\MapInput;
use Symfony\Component\Console\Attribute\Option;
use Symfony\Component\Console\Attribute\Reflection\ReflectionMember;
use Symfony\Component\Console\Exception\InputValidationFailedException;
use Symfony\Component\Console\Input\ArrayInput;
use Symfony\Component\Console\Input\File\InputFile;
use Symfony\Component\Console\Input\InputArgument;
use Symfony\Component\Console\Input\InputDefinition;
use Symfony\Component\Console\Input\InputOption;
use Symfony\Component\Uid\Ulid;
use Symfony\Component\Uid\UuidV7;
use Symfony\Component\Validator\Validation;

class MapInputValueResolverTest extends TestCase
{
    public function testResolveMapInput()
    {
        $resolver = new MapInputValueResolver(new BuiltinTypeValueResolver(), new BackedEnumValueResolver(), new DateTimeValueResolver());

        $input = new ArrayInput(['username' => 'john', '--email' => 'john@example.com'], new InputDefinition([
            new InputArgument('username'),
            new InputOption('email'),
        ]));

        $command = new class {
            public function __invoke(
                #[MapInput]
                DummyInput $input,
            ) {
            }
        };
        $reflection = new \ReflectionMethod($command, '__invoke');
        $parameter = $reflection->getParameters()[0];
        $member = new ReflectionMember($parameter);

        $result = $resolver->resolve('input', $input, $member);

        $this->assertCount(1, $result);
        $this->assertInstanceOf(DummyInput::class, $result[0]);
        $this->assertSame('john', $result[0]->username);
        $this->assertSame('john@example.com', $result[0]->email);
    }

    public function testDoesNotResolveWithoutAttribute()
    {
        $resolver = new MapInputValueResolver(new BuiltinTypeValueResolver(), new BackedEnumValueResolver(), new DateTimeValueResolver());

        $input = new ArrayInput(['username' => 'john'], new InputDefinition([
            new InputArgument('username'),
        ]));

        $function = static fn (string $username): null => null;
        $reflection = new \ReflectionFunction($function);
        $parameter = $reflection->getParameters()[0];
        $member = new ReflectionMember($parameter);

        $result = $resolver->resolve('username', $input, $member);

        $this->assertSame([], $result);
    }

    public function testDoesNotResolveBuiltinTypes()
    {
        $resolver = new MapInputValueResolver(new BuiltinTypeValueResolver(), new BackedEnumValueResolver(), new DateTimeValueResolver());

        $input = new ArrayInput(['count' => '5'], new InputDefinition([
            new InputArgument('count'),
        ]));

        $function = static fn (int $count): null => null;
        $reflection = new \ReflectionFunction($function);
        $parameter = $reflection->getParameters()[0];
        $member = new ReflectionMember($parameter);

        $result = $resolver->resolve('count', $input, $member);

        $this->assertSame([], $result);
    }

    public function testResolvesDateTimeAndBackedEnum()
    {
        $resolver = new MapInputValueResolver(new BuiltinTypeValueResolver(), new BackedEnumValueResolver(), new DateTimeValueResolver());

        $input = new ArrayInput([
            'created-at' => '2024-01-15',
            '--status' => 'active',
        ], new InputDefinition([
            new InputArgument('created-at'),
            new InputOption('status'),
        ]));

        $command = new class {
            public function __invoke(
                #[MapInput]
                DummyInputWithDateTimeAndEnum $input,
            ) {
            }
        };
        $reflection = new \ReflectionMethod($command, '__invoke');
        $parameter = $reflection->getParameters()[0];
        $member = new ReflectionMember($parameter);

        $result = $resolver->resolve('input', $input, $member);

        $this->assertCount(1, $result);
        $this->assertInstanceOf(DummyInputWithDateTimeAndEnum::class, $result[0]);
        $this->assertInstanceOf(\DateTimeImmutable::class, $result[0]->createdAt);
        $this->assertSame('2024-01-15', $result[0]->createdAt->format('Y-m-d'));
        $this->assertSame(DummyStatus::Active, $result[0]->status);
    }

    public function testResolvesBackedEnumList()
    {
        $resolver = new MapInputValueResolver(new BuiltinTypeValueResolver(), new BackedEnumValueResolver(), new DateTimeValueResolver());

        $input = new ArrayInput([
            '--statuses' => ['active', 'pending'],
        ], new InputDefinition([
            new InputOption('statuses', null, InputOption::VALUE_REQUIRED | InputOption::VALUE_IS_ARRAY),
        ]));

        $command = new class {
            public function __invoke(
                #[MapInput]
                DummyInputWithEnumList $input,
            ) {
            }
        };
        $reflection = new \ReflectionMethod($command, '__invoke');
        $parameter = $reflection->getParameters()[0];
        $member = new ReflectionMember($parameter);

        $result = $resolver->resolve('input', $input, $member);

        $this->assertCount(1, $result);
        $this->assertInstanceOf(DummyInputWithEnumList::class, $result[0]);
        $this->assertSame([DummyStatus::Active, DummyStatus::Pending], $result[0]->statuses);
    }

    public function testResolvesUid()
    {
        $resolver = new MapInputValueResolver(new BuiltinTypeValueResolver(), new BackedEnumValueResolver(), new DateTimeValueResolver(), null, null, new UidValueResolver());

        $input = new ArrayInput([
            'id' => '019a4bd4-a1e5-7c3f-9d2e-2f6a8b1c3d4e',
            '--ref' => '01JBJ1H0FCGQW2YDNKD9GAV9V5',
        ], new InputDefinition([
            new InputArgument('id'),
            new InputOption('ref', null, InputOption::VALUE_REQUIRED),
        ]));

        $command = new class {
            public function __invoke(
                #[MapInput]
                DummyInputWithUid $input,
            ) {
            }
        };
        $reflection = new \ReflectionMethod($command, '__invoke');
        $parameter = $reflection->getParameters()[0];
        $member = new ReflectionMember($parameter);

        $result = $resolver->resolve('input', $input, $member);

        $this->assertCount(1, $result);
        $this->assertInstanceOf(DummyInputWithUid::class, $result[0]);
        $this->assertInstanceOf(UuidV7::class, $result[0]->id);
        $this->assertTrue($result[0]->id->equals(UuidV7::fromString('019a4bd4-a1e5-7c3f-9d2e-2f6a8b1c3d4e')));
        $this->assertInstanceOf(Ulid::class, $result[0]->ref);
        $this->assertTrue($result[0]->ref->equals(Ulid::fromString('01JBJ1H0FCGQW2YDNKD9GAV9V5')));
    }

    public function testResolvesInputFile()
    {
        $resolver = new MapInputValueResolver(new BuiltinTypeValueResolver(), new BackedEnumValueResolver(), new DateTimeValueResolver(), null, new InputFileValueResolver());

        $input = new ArrayInput(['file' => __FILE__], new InputDefinition([
            new InputArgument('file'),
        ]));

        $command = new class {
            public function __invoke(
                #[MapInput]
                DummyInputWithInputFile $input,
            ) {
            }
        };
        $reflection = new \ReflectionMethod($command, '__invoke');
        $parameter = $reflection->getParameters()[0];
        $member = new ReflectionMember($parameter);

        $result = $resolver->resolve('input', $input, $member);

        $this->assertCount(1, $result);
        $this->assertInstanceOf(InputFile::class, $result[0]->file);
        $this->assertSame(__FILE__, $result[0]->file->getPathname());
    }

    public function testValidationPassesWithValidInput()
    {
        $validator = Validation::createValidatorBuilder()->enableAttributeMapping()->getValidator();
        $resolver = new MapInputValueResolver(new BuiltinTypeValueResolver(), new BackedEnumValueResolver(), new DateTimeValueResolver(), $validator);

        $input = new ArrayInput(['username' => 'john', '--email' => 'john@example.com'], new InputDefinition([
            new InputArgument('username'),
            new InputOption('email'),
        ]));

        $command = new class {
            public function __invoke(
                #[MapInput]
                DummyValidatedInput $input,
            ) {
            }
        };
        $reflection = new \ReflectionMethod($command, '__invoke');
        $member = new ReflectionMember($reflection->getParameters()[0]);

        $result = $resolver->resolve('input', $input, $member);

        $this->assertCount(1, $result);
        $this->assertSame('john', $result[0]->username);
        $this->assertSame('john@example.com', $result[0]->email);
    }

    public function testValidationFailsWithInvalidInput()
    {
        $validator = Validation::createValidatorBuilder()->enableAttributeMapping()->getValidator();
        $resolver = new MapInputValueResolver(new BuiltinTypeValueResolver(), new BackedEnumValueResolver(), new DateTimeValueResolver(), $validator);

        $input = new ArrayInput(['username' => '', '--email' => 'not-an-email'], new InputDefinition([
            new InputArgument('username'),
            new InputOption('email'),
        ]));

        $command = new class {
            public function __invoke(
                #[MapInput]
                DummyValidatedInput $input,
            ) {
            }
        };
        $reflection = new \ReflectionMethod($command, '__invoke');
        $member = new ReflectionMember($reflection->getParameters()[0]);

        try {
            $resolver->resolve('input', $input, $member);
            $this->fail('Expected InputValidationFailedException was not thrown.');
        } catch (InputValidationFailedException $e) {
            $this->assertGreaterThan(0, \count($e->getViolations()));
            $this->assertStringContainsString('username:', $e->getMessage());
            $this->assertStringContainsString('--email:', $e->getMessage());
            $this->assertStringNotContainsString('Object(', $e->getMessage());
        }
    }

    public function testValidationSkippedWhenNoValidator()
    {
        $resolver = new MapInputValueResolver(new BuiltinTypeValueResolver(), new BackedEnumValueResolver(), new DateTimeValueResolver());

        $input = new ArrayInput(['username' => '', '--email' => 'not-an-email'], new InputDefinition([
            new InputArgument('username'),
            new InputOption('email'),
        ]));

        $command = new class {
            public function __invoke(
                #[MapInput]
                DummyValidatedInput $input,
            ) {
            }
        };
        $reflection = new \ReflectionMethod($command, '__invoke');
        $member = new ReflectionMember($reflection->getParameters()[0]);

        $result = $resolver->resolve('input', $input, $member);

        $this->assertCount(1, $result);
        $this->assertSame('', $result[0]->username);
    }

    public function testValidationWithGroupsSkipsNonMatchingConstraints()
    {
        $validator = Validation::createValidatorBuilder()->enableAttributeMapping()->getValidator();
        $resolver = new MapInputValueResolver(new BuiltinTypeValueResolver(), new BackedEnumValueResolver(), new DateTimeValueResolver(), $validator);

        $input = new ArrayInput(['username' => '', '--email' => 'john@example.com'], new InputDefinition([
            new InputArgument('username'),
            new InputOption('email'),
        ]));

        $command = new class {
            public function __invoke(
                #[MapInput(validationGroups: ['strict'])]
                DummyGroupValidatedInput $input,
            ) {
            }
        };
        $reflection = new \ReflectionMethod($command, '__invoke');
        $member = new ReflectionMember($reflection->getParameters()[0]);

        $result = $resolver->resolve('input', $input, $member);

        $this->assertCount(1, $result);
        $this->assertSame('', $result[0]->username);
    }

    public function testValidationWithGroupsEnforcesMatchingConstraints()
    {
        $validator = Validation::createValidatorBuilder()->enableAttributeMapping()->getValidator();
        $resolver = new MapInputValueResolver(new BuiltinTypeValueResolver(), new BackedEnumValueResolver(), new DateTimeValueResolver(), $validator);

        $input = new ArrayInput(['username' => '', '--email' => 'not-an-email'], new InputDefinition([
            new InputArgument('username'),
            new InputOption('email'),
        ]));

        $command = new class {
            public function __invoke(
                #[MapInput(validationGroups: ['strict'])]
                DummyGroupValidatedInput $input,
            ) {
            }
        };
        $reflection = new \ReflectionMethod($command, '__invoke');
        $member = new ReflectionMember($reflection->getParameters()[0]);

        $this->expectException(InputValidationFailedException::class);
        $resolver->resolve('input', $input, $member);
    }
}

class DummyInput
{
    #[Argument]
    public string $username;

    #[Option]
    public ?string $email = null;
}

class DummyInputWithDateTimeAndEnum
{
    #[Argument]
    public \DateTimeImmutable $createdAt;

    #[Option]
    public DummyStatus $status = DummyStatus::Pending;
}

class DummyInputWithEnumList
{
    /** @var list<DummyStatus> */
    #[Option]
    public array $statuses = [];
}

class DummyInputWithUid
{
    #[Argument]
    public UuidV7 $id;

    #[Option]
    public ?Ulid $ref = null;
}

class DummyInputWithInputFile
{
    #[Argument]
    public InputFile $file;
}

enum DummyStatus: string
{
    case Pending = 'pending';
    case Active = 'active';
    case Inactive = 'inactive';
}

class DummyValidatedInput
{
    #[Argument]
    #[\Symfony\Component\Validator\Constraints\NotBlank]
    public string $username;

    #[Option]
    #[\Symfony\Component\Validator\Constraints\Email]
    public ?string $email = null;
}

class DummyGroupValidatedInput
{
    #[Argument]
    #[\Symfony\Component\Validator\Constraints\NotBlank]
    public string $username;

    #[Option]
    #[\Symfony\Component\Validator\Constraints\Email(groups: ['strict'])]
    public ?string $email = null;
}
