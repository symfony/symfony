<?php

/*
 * This file is part of the Symfony package.
 *
 * (c) Fabien Potencier <fabien@symfony.com>
 *
 * For the full copyright and license information, please view the LICENSE
 * file that was distributed with this source code.
 */

namespace Symfony\Component\Form\Tests\DependencyInjection;

use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\Attributes\RequiresPhp;
use PHPUnit\Framework\TestCase;
use Symfony\Component\Config\Resource\FileResource;
use Symfony\Component\DependencyInjection\Argument\IteratorArgument;
use Symfony\Component\DependencyInjection\Argument\ServiceClosureArgument;
use Symfony\Component\DependencyInjection\ContainerBuilder;
use Symfony\Component\DependencyInjection\Definition;
use Symfony\Component\DependencyInjection\Exception\InvalidArgumentException;
use Symfony\Component\DependencyInjection\Reference;
use Symfony\Component\DependencyInjection\ServiceLocator;
use Symfony\Component\Form\AbstractTypeExtension;
use Symfony\Component\Form\Attribute\AsFormType;
use Symfony\Component\Form\Attribute\FormField;
use Symfony\Component\Form\CacheWarmer\TypeInfoFormTypeGuesserCacheWarmer;
use Symfony\Component\Form\Command\DebugCommand;
use Symfony\Component\Form\DataClassType;
use Symfony\Component\Form\DependencyInjection\FormPass;
use Symfony\Component\Form\Extension\Core\Type\ChoiceType;
use Symfony\Component\Form\Extension\Core\Type\CollectionType;
use Symfony\Component\Form\Extension\Core\Type\FormType;
use Symfony\Component\Form\Extension\Core\Type\TextareaType;
use Symfony\Component\Form\Extension\Csrf\Type\FormTypeCsrfExtension;
use Symfony\Component\Form\FormRegistry;
use Symfony\Component\Form\Tests\Fixtures\AsFormType\AddressTrait;
use Symfony\Component\Form\Tests\Fixtures\AsFormType\AdminData;
use Symfony\Component\Form\Tests\Fixtures\AsFormType\CarData;
use Symfony\Component\Form\Tests\Fixtures\AsFormType\ContactData;
use Symfony\Component\Form\Tests\Fixtures\AsFormType\KeynoteSpeakerData;
use Symfony\Component\Form\Tests\Fixtures\AsFormType\PaletteData;
use Symfony\Component\Form\Tests\Fixtures\AsFormType\PersonData;
use Symfony\Component\Form\Tests\Fixtures\AsFormType\SpeakerData;
use Symfony\Component\Form\Tests\Fixtures\AsFormType\UserData;
use Symfony\Component\Form\Tests\Fixtures\AsFormType\VehicleData;

/**
 * @author Bernhard Schussek <bschussek@gmail.com>
 */
class FormPassTest extends TestCase
{
    public function testDoNothingIfFormExtensionNotLoaded()
    {
        $container = $this->createContainerBuilder();

        $container->compile();

        $this->assertFalse($container->hasDefinition('form.extension'));
    }

    public function testDoNothingIfDebugCommandNotLoaded()
    {
        $container = $this->createContainerBuilder();

        $container->compile();

        $this->assertFalse($container->hasDefinition('console.command.form_debug'));
    }

    public function testAddTaggedTypes()
    {
        $container = $this->createContainerBuilder();

        $container->setDefinition('form.extension', $this->createExtensionDefinition());
        $container->register('my.type1', __CLASS__.'_Type1')->addTag('form.type')->setPublic(true);
        $container->register('my.type2', __CLASS__.'_Type2')->addTag('form.type')->setPublic(true);

        $container->compile();

        $extDefinition = $container->getDefinition('form.extension');

        $locator = $extDefinition->getArgument(0);
        $this->assertTrue($locator->isPrivate());
        $this->assertEquals(
            (new Definition(ServiceLocator::class, [[
                __CLASS__.'_Type1' => new ServiceClosureArgument(new Reference('my.type1')),
                __CLASS__.'_Type2' => new ServiceClosureArgument(new Reference('my.type2')),
            ]]))->addTag('container.service_locator'),
            $locator
        );
    }

    public function testAddTaggedTypesToDebugCommand()
    {
        $container = $this->createContainerBuilder();

        $container->register('form.registry', FormRegistry::class);
        $commandDefinition = new Definition(DebugCommand::class, [new Reference('form.registry')]);
        $commandDefinition->setPublic(true);

        $container->setDefinition('form.extension', $this->createExtensionDefinition());
        $container->setDefinition('console.command.form_debug', $commandDefinition);
        $container->register('my.type1', __CLASS__.'_Type1')->addTag('form.type')->setPublic(true);
        $container->register('my.type2', __CLASS__.'_Type2')->addTag('form.type')->setPublic(true);

        $container->compile();

        $cmdDefinition = $container->getDefinition('console.command.form_debug');

        $this->assertEquals(
            [
                'Symfony\Component\Form\Extension\Core\Type',
                __NAMESPACE__,
            ],
            $cmdDefinition->getArgument(1)
        );
    }

    public function testDataClassTypes()
    {
        $container = $this->createContainerBuilder();

        $container->setDefinition('form.extension', $this->createExtensionDefinition());
        $container->register(UserData::class, UserData::class)->addResourceTag('form.data_class');
        $container->register(AdminData::class, AdminData::class)->addResourceTag('form.data_class');
        $container->register('.abstract.'.VehicleData::class, VehicleData::class)->setAbstract(true)->addResourceTag('form.data_class');
        $container->register(CarData::class, CarData::class)->addResourceTag('form.data_class');

        $container->compile();

        $userType = $container->getDefinition('.form.data_class_type.'.UserData::class);
        $this->assertSame(DataClassType::class, $userType->getClass());
        $this->assertSame([
            UserData::class,
            FormType::class,
            'user_data',
            [
                'name' => [null, []],
                'bio' => [TextareaType::class, ['label' => 'Bio']],
                'publicName' => [null, ['property_path' => 'internalName']],
            ],
            ['label' => 'User'],
        ], $userType->getArguments());

        $this->assertSame(UserData::class, $container->getDefinition('.form.data_class_type.'.AdminData::class)->getArgument(1));
        $this->assertSame(FormType::class, $container->getDefinition('.form.data_class_type.'.VehicleData::class)->getArgument(1));
        $this->assertSame(VehicleData::class, $container->getDefinition('.form.data_class_type.'.CarData::class)->getArgument(1));
    }

    public function testDataClassTypesReadTheFieldsOfParentClassesWithoutAsFormType()
    {
        $container = $this->createContainerBuilder();

        $container->setDefinition('form.extension', $this->createExtensionDefinition());
        $container->register(SpeakerData::class, SpeakerData::class)->addResourceTag('form.data_class');
        $container->register(KeynoteSpeakerData::class, KeynoteSpeakerData::class)->addResourceTag('form.data_class');

        $container->compile();

        $this->assertSame([
            SpeakerData::class,
            FormType::class,
            'speaker_data',
            [
                'email' => [null, []],
                'phoneNumber' => [null, ['property_path' => 'phone']],
                'city' => [null, []],
                'name' => [null, []],
                'company' => [null, ['label' => 'Organization']],
                'bio' => [null, []],
            ],
            [],
        ], $container->getDefinition('.form.data_class_type.'.SpeakerData::class)->getArguments());

        $this->assertSame([
            KeynoteSpeakerData::class,
            SpeakerData::class,
            'keynote_speaker_data',
            ['talk' => [null, []]],
            [],
        ], $container->getDefinition('.form.data_class_type.'.KeynoteSpeakerData::class)->getArguments());
    }

    #[RequiresPhp('>=8.5.0')]
    public function testDataClassTypesReadTheClosuresOfTheirOptionsFromTheAttributes()
    {
        $container = $this->createContainerBuilder();

        $container->setDefinition('form.extension', $this->createExtensionDefinition());
        $container->register(PaletteData::class, PaletteData::class)->addResourceTag('form.data_class');

        $container->compile();

        $optionClosure = static fn (?string $property, array $keys) => (new Definition(\Closure::class, [PaletteData::class, $property, $keys]))
            ->setFactory([DataClassType::class, 'getOptionClosure']);

        $this->assertEquals([
            PaletteData::class,
            FormType::class,
            'palette_data',
            [
                'name' => [null, []],
                'primary' => [ChoiceType::class, [
                    'choices' => ['red', 'blue'],
                    'choice_label' => $optionClosure('primary', ['choice_label']),
                ]],
                'accents' => [CollectionType::class, [
                    'entry_type' => ChoiceType::class,
                    'entry_options' => [
                        'choices' => ['red', 'blue'],
                        'choice_label' => $optionClosure('accents', ['entry_options', 'choice_label']),
                    ],
                ]],
            ],
            ['empty_data' => $optionClosure(null, ['empty_data'])],
        ], $container->getDefinition('.form.data_class_type.'.PaletteData::class)->getArguments());
    }

    public function testDataClassTypesTrackTheFilesOfTheClassesAndTraitsTheyRead()
    {
        $container = $this->createContainerBuilder();

        $container->setDefinition('form.extension', $this->createExtensionDefinition());
        $container->register(SpeakerData::class, SpeakerData::class)->addResourceTag('form.data_class');

        $container->compile();

        foreach ([SpeakerData::class, PersonData::class, ContactData::class, AddressTrait::class] as $class) {
            $this->assertContainsEquals(new FileResource((new \ReflectionClass($class))->getFileName()), $container->getResources());
        }
    }

    public function testDataClassTypesListTheGuessedFieldsToTheTypeInfoCacheWarmer()
    {
        $container = $this->createContainerBuilder();

        $container->setDefinition('form.extension', $this->createExtensionDefinition());
        $container->register('form.type_guesser.type_info.cache_warmer', TypeInfoFormTypeGuesserCacheWarmer::class)->setArguments([[], 'form_type_guesser.php'])->setPublic(true);
        $container->register(UserData::class, UserData::class)->addResourceTag('form.data_class');
        $container->register(AdminData::class, AdminData::class)->addResourceTag('form.data_class');
        $container->register('.abstract.'.VehicleData::class, VehicleData::class)->setAbstract(true)->addResourceTag('form.data_class');
        $container->register(CarData::class, CarData::class)->addResourceTag('form.data_class');
        $container->register(SpeakerData::class, SpeakerData::class)->addResourceTag('form.data_class');
        $container->register(KeynoteSpeakerData::class, KeynoteSpeakerData::class)->addResourceTag('form.data_class');

        $container->compile();

        $this->assertSame([
            UserData::class => ['name', 'internalName'],
            AdminData::class => ['role', 'name', 'internalName'],
            VehicleData::class => ['name'],
            CarData::class => ['name'],
            SpeakerData::class => ['email', 'phone', 'city', 'name', 'company', 'bio'],
            KeynoteSpeakerData::class => ['talk', 'email', 'phone', 'city', 'name', 'company', 'bio'],
        ], $container->getDefinition('form.type_guesser.type_info.cache_warmer')->getArgument(0));
    }

    public function testDataClassTypesAreAddedToTheDebugCommand()
    {
        $container = $this->createContainerBuilder();

        $container->register('form.registry', FormRegistry::class);
        $commandDefinition = new Definition(DebugCommand::class, [new Reference('form.registry')]);
        $commandDefinition->setPublic(true);

        $container->setDefinition('form.extension', $this->createExtensionDefinition());
        $container->setDefinition('console.command.form_debug', $commandDefinition);
        $container->register(UserData::class, UserData::class)->addResourceTag('form.data_class');

        $container->compile();

        $arguments = $container->getDefinition('console.command.form_debug')->getArguments();
        $this->assertContains([UserData::class], $arguments);
        $this->assertContains([
            'Symfony\Component\Form\Extension\Core\Type',
            'Symfony\Component\Form\Tests\Fixtures\AsFormType',
        ], $arguments);
    }

    #[DataProvider('invalidDataClassProvider')]
    public function testInvalidDataClass(string $class, string $message)
    {
        $container = $this->createContainerBuilder();

        $container->setDefinition('form.extension', $this->createExtensionDefinition());
        $container->register($class, $class)->addResourceTag('form.data_class');

        $this->expectException(InvalidArgumentException::class);
        $this->expectExceptionMessage($message);

        $container->compile();
    }

    public static function invalidDataClassProvider(): iterable
    {
        yield 'missing attribute' => [
            \stdClass::class,
            'The class "stdClass" is tagged "form.data_class" but has no #[AsFormType] attribute.',
        ];

        yield 'data_class option' => [
            FormPassTest_DataClassOption::class,
            'The "data_class" option cannot be set on the #[AsFormType] attribute of class "'.FormPassTest_DataClassOption::class.'", the class itself is the data class.',
        ];

        yield 'field type does not exist' => [
            FormPassTest_BadFieldType::class,
            'The form type "Symfony\Component\Form\Tests\DependencyInjection\NotAClass" declared on the #[FormField] attribute of property "'.FormPassTest_BadFieldType::class.'::$name" does not exist.',
        ];

        yield 'name combined with property_path' => [
            FormPassTest_NamePathConflict::class,
            'The "name" argument of the #[FormField] attribute of property "'.FormPassTest_NamePathConflict::class.'::$name" cannot be combined with the "property_path" option.',
        ];

        yield 'duplicate field name' => [
            FormPassTest_DuplicateField::class,
            'Duplicate field "email" declared on the #[FormField] attribute of property "'.FormPassTest_DuplicateField::class.'::$contact".',
        ];

        yield 'duplicate field name in parent classes' => [
            FormPassTest_DuplicateParentField::class,
            'Duplicate field "email" declared on the #[FormField] attribute of property "'.FormPassTest_ParentWithPublicField::class.'::$email".',
        ];

        yield 'object option value' => [
            FormPassTest_ObjectOption::class,
            'The "choice_filter" option declared on the #[FormField] attribute of property "'.FormPassTest_ObjectOption::class.'::$name" contains a value of type "stdClass"; only scalar, array, enum, closure and service reference values can be compiled. Use a form type class or a type extension for dynamic options.',
        ];

        yield 'nested object option value' => [
            FormPassTest_NestedObjectOption::class,
            'The "entry_options[choice_filter]" option declared on the #[FormField] attribute of property "'.FormPassTest_NestedObjectOption::class.'::$names" contains a value of type "stdClass"; only scalar, array, enum, closure and service reference values can be compiled. Use a form type class or a type extension for dynamic options.',
        ];

        yield 'object option value on the class' => [
            FormPassTest_ClassObjectOption::class,
            'The "empty_data" option declared on the #[AsFormType] attribute of class "'.FormPassTest_ClassObjectOption::class.'" contains a value of type "stdClass"; only scalar, array, enum, closure and service reference values can be compiled. Use a form type class or a type extension for dynamic options.',
        ];

        yield 'model transformer without the interface' => [
            FormPassTest_InvalidModelTransformer::class,
            'The model transformer "stdClass" declared on the #[FormField] attribute of property "'.FormPassTest_InvalidModelTransformer::class.'::$name" must implement "Symfony\Component\Form\DataTransformerInterface".',
        ];
    }

    public function testAddTaggedTypesToCsrfTypeExtension()
    {
        $container = $this->createContainerBuilder();

        $container->register('form.registry', FormRegistry::class);
        $container->register('form.type_extension.csrf', FormTypeCsrfExtension::class)
            ->setArguments([null, true, '_token', null, 'validator.translation_domain', null, [], null])
            ->setPublic(true);

        $container->setDefinition('form.extension', $this->createExtensionDefinition());
        $container->register('my.type1', __CLASS__.'_Type1')->addTag('form.type', ['csrf_token_id' => 'the_token_id']);
        $container->register('my.type2', __CLASS__.'_Type2')->addTag('form.type');

        $container->compile();

        $csrfDefinition = $container->getDefinition('form.type_extension.csrf');
        $this->assertSame([__CLASS__.'_Type1' => 'the_token_id'], $csrfDefinition->getArgument(7));
    }

    #[DataProvider('addTaggedTypeExtensionsDataProvider')]
    public function testAddTaggedTypeExtensions(array $extensions, array $expectedRegisteredExtensions, array $parameters = [])
    {
        $container = $this->createContainerBuilder();

        foreach ($parameters as $name => $value) {
            $container->setParameter($name, $value);
        }

        $container->setDefinition('form.extension', $this->createExtensionDefinition());

        foreach ($extensions as $serviceId => $config) {
            $container->register($serviceId, $config['class'])->addTag('form.type_extension', $config['tag']);
        }

        $container->compile();

        $extDefinition = $container->getDefinition('form.extension');
        $this->assertEquals($expectedRegisteredExtensions, $extDefinition->getArgument(1));
    }

    public static function addTaggedTypeExtensionsDataProvider()
    {
        return [
            [
                [
                    Type1TypeExtension::class => [
                        'class' => Type1TypeExtension::class,
                        'tag' => ['extended_type' => 'type1'],
                    ],
                    Type1Type2TypeExtension::class => [
                        'class' => Type1Type2TypeExtension::class,
                        'tag' => ['extended_type' => 'type2'],
                    ],
                ],
                [
                    'type1' => new IteratorArgument([new Reference(Type1TypeExtension::class)]),
                    'type2' => new IteratorArgument([new Reference(Type1Type2TypeExtension::class)]),
                ],
            ],
            [
                [
                    Type1TypeExtension::class => [
                        'class' => Type1TypeExtension::class,
                        'tag' => [],
                    ],
                    Type1Type2TypeExtension::class => [
                        'class' => Type1Type2TypeExtension::class,
                        'tag' => [],
                    ],
                ],
                [
                    'type1' => new IteratorArgument([
                        new Reference(Type1TypeExtension::class),
                        new Reference(Type1Type2TypeExtension::class),
                    ]),
                    'type2' => new IteratorArgument([new Reference(Type1Type2TypeExtension::class)]),
                ],
            ],
            [
                [
                    'my.type_extension1' => [
                        'class' => Type1TypeExtension::class,
                        'tag' => ['extended_type' => 'type1', 'priority' => 1],
                    ],
                    'my.type_extension2' => [
                        'class' => Type1TypeExtension::class,
                        'tag' => ['extended_type' => 'type1', 'priority' => 2],
                    ],
                    'my.type_extension3' => [
                        'class' => Type1TypeExtension::class,
                        'tag' => ['extended_type' => 'type1', 'priority' => -1],
                    ],
                    'my.type_extension4' => [
                        'class' => Type2TypeExtension::class,
                        'tag' => ['extended_type' => 'type2', 'priority' => 2],
                    ],
                    'my.type_extension5' => [
                        'class' => Type2TypeExtension::class,
                        'tag' => ['extended_type' => 'type2', 'priority' => 1],
                    ],
                    'my.type_extension6' => [
                        'class' => Type2TypeExtension::class,
                        'tag' => ['extended_type' => 'type2', 'priority' => 1],
                    ],
                ],
                [
                    'type1' => new IteratorArgument([
                        new Reference('my.type_extension2'),
                        new Reference('my.type_extension1'),
                        new Reference('my.type_extension3'),
                    ]),
                    'type2' => new IteratorArgument([
                        new Reference('my.type_extension4'),
                        new Reference('my.type_extension5'),
                        new Reference('my.type_extension6'),
                    ]),
                ],
            ],
            [
                [
                    'my.type_extension1' => [
                        'class' => '%type1_extension_class%',
                        'tag' => ['extended_type' => 'type1'],
                    ],
                    'my.type_extension2' => [
                        'class' => '%type1_extension_class%',
                        'tag' => [],
                    ],
                ],
                [
                    'type1' => new IteratorArgument([
                        new Reference('my.type_extension1'),
                        new Reference('my.type_extension2'),
                    ]),
                ],
                [
                    'type1_extension_class' => Type1TypeExtension::class,
                ],
            ],
        ];
    }

    public function testAddTaggedFormTypeExtensionWithoutExtendingAnyType()
    {
        $this->expectException(\InvalidArgumentException::class);
        $this->expectExceptionMessage('The getExtendedTypes() method for service "my.type_extension" does not return any extended types.');
        $container = $this->createContainerBuilder();

        $container->setDefinition('form.extension', $this->createExtensionDefinition());
        $container->register('my.type_extension', WithoutExtendedTypesTypeExtension::class)
            ->setPublic(true)
            ->addTag('form.type_extension');

        $container->compile();
    }

    public function testAddTaggedGuessers()
    {
        $container = $this->createContainerBuilder();

        $definition1 = new Definition('stdClass');
        $definition1->addTag('form.type_guesser');
        $definition2 = new Definition('stdClass');
        $definition2->addTag('form.type_guesser');

        $container->setDefinition('form.extension', $this->createExtensionDefinition());
        $container->setDefinition('my.guesser1', $definition1)->setPublic(true);
        $container->setDefinition('my.guesser2', $definition2)->setPublic(true);

        $container->compile();

        $extDefinition = $container->getDefinition('form.extension');

        $this->assertEquals(
            new IteratorArgument([
                new Reference('my.guesser1'),
                new Reference('my.guesser2'),
            ]),
            $extDefinition->getArgument(2)
        );
    }

    public function testTypeExtensionClassIsTrackedAsResource()
    {
        $container = $this->createContainerBuilder();

        $container->setDefinition('form.extension', $this->createExtensionDefinition());
        $container->register('my.type_extension', Type1TypeExtension::class)
            ->addTag('form.type_extension');

        $container->compile();

        $resources = array_map('strval', $container->getResources());
        $this->assertContains('reflection.'.Type1TypeExtension::class, $resources);
    }

    #[DataProvider('privateTaggedServicesProvider')]
    public function testPrivateTaggedServices($id, $class, $tagName, callable $assertion, array $tagAttributes = [])
    {
        $formPass = new FormPass();
        $container = new ContainerBuilder();

        $container->setDefinition('form.extension', $this->createExtensionDefinition());
        $container->register($id, $class)->setPublic(false)->addTag($tagName, $tagAttributes);
        $formPass->process($container);

        $assertion($container);
    }

    public static function privateTaggedServicesProvider()
    {
        return [
            [
                'my.type',
                'stdClass',
                'form.type',
                static function (ContainerBuilder $container) {
                    $formTypes = $container->getDefinition('form.extension')->getArgument(0);

                    self::assertInstanceOf(Reference::class, $formTypes);

                    $locator = $container->getDefinition((string) $formTypes);
                    $expectedLocatorMap = [
                        'stdClass' => new ServiceClosureArgument(new Reference('my.type')),
                    ];

                    self::assertInstanceOf(Definition::class, $locator);
                    self::assertEquals($expectedLocatorMap, $locator->getArgument(0));
                },
            ],
            [
                'my.type_extension',
                Type1TypeExtension::class,
                'form.type_extension',
                static function (ContainerBuilder $container) {
                    self::assertEquals(
                        ['Symfony\Component\Form\Extension\Core\Type\FormType' => new IteratorArgument([new Reference('my.type_extension')])],
                        $container->getDefinition('form.extension')->getArgument(1)
                    );
                },
                ['extended_type' => 'Symfony\Component\Form\Extension\Core\Type\FormType'],
            ],
            ['my.guesser', 'stdClass', 'form.type_guesser', static function (ContainerBuilder $container) {
                self::assertEquals(new IteratorArgument([new Reference('my.guesser')]), $container->getDefinition('form.extension')->getArgument(2));
            }],
        ];
    }

    private function createExtensionDefinition()
    {
        $definition = new Definition('Symfony\Component\Form\Extension\DependencyInjection\DependencyInjectionExtension');
        $definition->setPublic(true);
        $definition->setArguments([
            [],
            [],
            new IteratorArgument([]),
        ]);

        return $definition;
    }

    private function createContainerBuilder()
    {
        $container = new ContainerBuilder();
        $container->addCompilerPass(new FormPass());

        return $container;
    }
}

class Type1TypeExtension extends AbstractTypeExtension
{
    public static function getExtendedTypes(): iterable
    {
        return ['type1'];
    }
}

class Type2TypeExtension extends AbstractTypeExtension
{
    public static function getExtendedTypes(): iterable
    {
        return ['type2'];
    }
}

class Type1Type2TypeExtension extends AbstractTypeExtension
{
    public static function getExtendedTypes(): iterable
    {
        yield 'type1';
        yield 'type2';
    }
}

class WithoutExtendedTypesTypeExtension extends AbstractTypeExtension
{
    public static function getExtendedTypes(): iterable
    {
        return [];
    }
}

#[AsFormType(options: ['data_class' => 'Foo'])]
class FormPassTest_DataClassOption
{
}

#[AsFormType]
class FormPassTest_BadFieldType
{
    #[FormField(NotAClass::class)]
    public ?string $name = null;
}

#[AsFormType]
class FormPassTest_NamePathConflict
{
    #[FormField(name: 'other', options: ['property_path' => 'name'])]
    public ?string $name = null;
}

#[AsFormType]
class FormPassTest_DuplicateField
{
    #[FormField]
    public ?string $email = null;

    #[FormField(name: 'email')]
    public ?string $contact = null;
}

#[AsFormType]
class FormPassTest_ObjectOption
{
    #[FormField(options: ['choice_filter' => new \stdClass()])]
    public ?string $name = null;
}

#[AsFormType]
class FormPassTest_NestedObjectOption
{
    #[FormField(options: ['entry_options' => ['choice_filter' => new \stdClass()]])]
    public array $names = [];
}

#[AsFormType(options: ['empty_data' => new \stdClass()])]
class FormPassTest_ClassObjectOption
{
}

#[AsFormType]
class FormPassTest_InvalidModelTransformer
{
    #[FormField(modelTransformer: \stdClass::class)]
    public ?string $name = null;
}

abstract class FormPassTest_ParentWithPrivateField
{
    #[FormField]
    private ?string $email = null;
}

abstract class FormPassTest_ParentWithPublicField extends FormPassTest_ParentWithPrivateField
{
    #[FormField]
    public ?string $email = null;
}

#[AsFormType]
class FormPassTest_DuplicateParentField extends FormPassTest_ParentWithPublicField
{
}
