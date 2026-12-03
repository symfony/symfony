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

use PHPUnit\Framework\Attributes\RequiresPhp;
use PHPUnit\Framework\Attributes\TestWith;
use PHPUnit\Framework\TestCase;
use Symfony\Component\Clock\DatePoint;
use Symfony\Component\DependencyInjection\Argument\IteratorArgument;
use Symfony\Component\DependencyInjection\ContainerBuilder;
use Symfony\Component\DependencyInjection\Dumper\PhpDumper;
use Symfony\Component\DependencyInjection\Reference;
use Symfony\Component\Form\AbstractTypeExtension;
use Symfony\Component\Form\Attribute\AsFormType;
use Symfony\Component\Form\Attribute\FormField;
use Symfony\Component\Form\DataTransformerInterface;
use Symfony\Component\Form\DependencyInjection\FormPass;
use Symfony\Component\Form\Exception\InvalidArgumentException;
use Symfony\Component\Form\Extension\Core\Type\ChoiceType;
use Symfony\Component\Form\Extension\Core\Type\DateTimeType;
use Symfony\Component\Form\Extension\Core\Type\IntegerType;
use Symfony\Component\Form\Extension\Core\Type\TextType;
use Symfony\Component\Form\Extension\DependencyInjection\DependencyInjectionExtension;
use Symfony\Component\Form\FormBuilderInterface;
use Symfony\Component\Form\FormFactoryInterface;
use Symfony\Component\Form\Forms;
use Symfony\Component\Form\Tests\Fixtures\AsFormType\AdminData;
use Symfony\Component\Form\Tests\Fixtures\AsFormType\CarData;
use Symfony\Component\Form\Tests\Fixtures\AsFormType\KeynoteSpeakerData;
use Symfony\Component\Form\Tests\Fixtures\AsFormType\PaletteData;
use Symfony\Component\Form\Tests\Fixtures\AsFormType\SpeakerData;
use Symfony\Component\Form\Tests\Fixtures\AsFormType\UserData;
use Symfony\Component\Form\Tests\Fixtures\AsFormType\VehicleData;
use Symfony\Component\Form\TypeInfoFormTypeGuesser;

class DataClassFormIntegrationTest extends TestCase
{
    public function testCreateFormFromDataClass()
    {
        $factory = $this->createFormFactory();

        $user = new UserData();
        $form = $factory->create(UserData::class, $user);

        $this->assertSame(['name', 'bio', 'publicName'], array_keys($form->all()));
        $this->assertSame('User', $form->getConfig()->getOption('label'));
        $this->assertSame(UserData::class, $form->getConfig()->getOption('data_class'));
        $this->assertContains('user_data', $form->createView()->vars['block_prefixes']);

        $form->submit(['name' => 'Ada', 'bio' => 'Hi', 'publicName' => 'ada']);

        $this->assertTrue($form->isSynchronized());
        $this->assertSame('Ada', $user->name);
        $this->assertSame('Hi', $user->bio);
        $this->assertSame('ada', $user->internalName);
    }

    public function testFieldsAreInheritedThroughTheParentType()
    {
        $factory = $this->createFormFactory();

        $admin = new AdminData();
        $form = $factory->create(AdminData::class, $admin);

        $this->assertSame(['name', 'bio', 'publicName', 'role'], array_keys($form->all()));
        $this->assertSame(AdminData::class, $form->getConfig()->getOption('data_class'));

        $form->submit(['name' => 'Ada', 'bio' => 'Hi', 'publicName' => 'ada', 'role' => 'admin']);

        $this->assertSame('admin', $admin->role);
        $this->assertSame('Ada', $admin->name);
    }

    public function testAbstractParentDataClass()
    {
        $factory = $this->createFormFactory();

        $car = new CarData();
        $form = $factory->create(CarData::class, $car);

        $this->assertSame(['name', 'seats'], array_keys($form->all()));

        $form->submit(['name' => 'Corvette', 'seats' => '2']);

        $this->assertSame('Corvette', $car->name);
        $this->assertSame(2, $car->seats);

        $blockPrefixes = $form->createView()->vars['block_prefixes'];
        $this->assertContains('car_data', $blockPrefixes);
        $this->assertContains('vehicle_data', $blockPrefixes);
    }

    public function testFieldsAreReadFromParentClassesWithoutAsFormType()
    {
        $factory = $this->createFormFactory(static function (ContainerBuilder $container) {
            $container->register(SpeakerData::class, SpeakerData::class)->addResourceTag('form.data_class');
            $container->register(KeynoteSpeakerData::class, KeynoteSpeakerData::class)->addResourceTag('form.data_class');
        });

        $speaker = new KeynoteSpeakerData();
        $form = $factory->create(KeynoteSpeakerData::class, $speaker);

        $this->assertSame(['email', 'phoneNumber', 'city', 'name', 'company', 'bio', 'talk'], array_keys($form->all()));
        $this->assertSame('Organization', $form->get('company')->getConfig()->getOption('label'));

        $form->submit([
            'email' => 'ada@example.com',
            'phoneNumber' => '555',
            'city' => 'London',
            'name' => 'Ada',
            'company' => 'Analytical',
            'bio' => 'Hi',
            'talk' => 'Engines',
        ]);

        $this->assertTrue($form->isSynchronized());
        $this->assertSame('ada@example.com', $speaker->email);
        $this->assertSame('555', $speaker->getPhone());
        $this->assertSame('London', $speaker->city);
        $this->assertSame('Ada', $speaker->name);
        $this->assertSame('Analytical', $speaker->company);
        $this->assertSame('Engines', $speaker->talk);
    }

    public function testTypeExtensionsApplyToDataClassTypes()
    {
        $factory = $this->createFormFactory(static function (ContainerBuilder $container) {
            $container->register(UserDataExtension::class, UserDataExtension::class)->addTag('form.type_extension');
        });

        $form = $factory->create(UserData::class);

        $this->assertTrue($form->has('extra'));
        $this->assertFalse($form->get('extra')->getConfig()->getMapped());
    }

    public function testLiteralPercentSignsInOptions()
    {
        $factory = $this->createFormFactory(static function (ContainerBuilder $container) {
            $container->register(PercentData::class, PercentData::class)->addResourceTag('form.data_class');
        });

        $form = $factory->create(PercentData::class);

        $this->assertSame('%root%', $form->getConfig()->getOption('label'));
        $this->assertSame('100% of %value%', $form->get('rate')->getConfig()->getOption('label'));
    }

    public function testServiceReferenceInOptions()
    {
        $factory = $this->createFormFactory(static function (ContainerBuilder $container) {
            $container->register('color_labeler', ColorLabeler::class);
            $container->register(ReferenceData::class, ReferenceData::class)->addResourceTag('form.data_class');
        });

        $form = $factory->create(ReferenceData::class);
        $choices = $form->get('color')->createView()->vars['choices'];

        $this->assertSame(['RED', 'BLUE'], array_map(static fn ($choice) => $choice->label, $choices));
    }

    #[RequiresPhp('>=8.5.0')]
    #[TestWith([false])]
    #[TestWith([true])]
    public function testClosuresInOptions(bool $dumpContainer)
    {
        $factory = $this->createFormFactory(static function (ContainerBuilder $container) {
            $container->register(PaletteData::class, PaletteData::class)->addResourceTag('form.data_class');
        }, $dumpContainer);

        $palette = new PaletteData();
        $palette->accents = ['red'];
        $view = $factory->create(PaletteData::class, $palette)->createView();

        $this->assertSame(['RED', 'BLUE'], array_map(static fn ($choice) => $choice->label, $view['primary']->vars['choices']));
        $this->assertSame(['Red', 'Blue'], array_map(static fn ($choice) => $choice->label, $view['accents'][0]->vars['choices']));

        $form = $factory->create(PaletteData::class);
        $form->submit(['primary' => 'blue'], false);

        $this->assertTrue($form->isSynchronized());
        $this->assertSame('Untitled', $form->getData()->name);
        $this->assertSame('blue', $form->getData()->primary);
    }

    #[TestWith([false])]
    #[TestWith([true])]
    public function testClosuresInOptionsOfFormFieldSubclasses(bool $dumpContainer)
    {
        $factory = $this->createFormFactory(static function (ContainerBuilder $container) {
            $container->register(ColorChoiceData::class, ColorChoiceData::class)->addResourceTag('form.data_class');
        }, $dumpContainer);

        $choices = $factory->create(ColorChoiceData::class)->get('color')->createView()->vars['choices'];

        $this->assertSame(['RED', 'BLUE'], array_map(static fn ($choice) => $choice->label, $choices));
    }

    #[TestWith([false])]
    #[TestWith([true])]
    public function testClosuresInOptionsOfPrivatePropertiesOfParentClasses(bool $dumpContainer)
    {
        $factory = $this->createFormFactory(static function (ContainerBuilder $container) {
            $container->register(ChildColorChoiceData::class, ChildColorChoiceData::class)->addResourceTag('form.data_class');
        }, $dumpContainer);

        $choices = $factory->create(ChildColorChoiceData::class)->get('color')->createView()->vars['choices'];

        $this->assertSame(['RED', 'BLUE'], array_map(static fn ($choice) => $choice->label, $choices));
    }

    public function testModelTransformer()
    {
        $factory = $this->createFormFactory(static function (ContainerBuilder $container) {
            $container->register(TagsTransformer::class, TagsTransformer::class);
            $container->register(TagsData::class, TagsData::class)->addResourceTag('form.data_class');
        });

        $data = new TagsData();
        $data->tags = ['php', 'symfony'];
        $form = $factory->create(TagsData::class, $data);

        $this->assertSame('php, symfony', $form->get('tags')->getViewData());

        $form->submit(['tags' => 'forms, attributes']);

        $this->assertTrue($form->isSynchronized());
        $this->assertSame(['forms', 'attributes'], $data->tags);
    }

    public function testTypeExtensionCanTargetADataClass()
    {
        $factory = $this->createFormFactory(static function (ContainerBuilder $container) {
            $container->register(CompanionExtension::class, CompanionExtension::class)->addTag('form.type_extension');
            $container->register(CompanionData::class, CompanionData::class)->addResourceTag('form.data_class');
        });

        $form = $factory->create(CompanionData::class);

        $this->assertTrue($form->has('companion'));
        $this->assertFalse($form->get('companion')->getConfig()->getMapped());
    }

    public function testTheEmptyDataOfARenamedFieldIsGuessedFromTheProperty()
    {
        $factory = $this->createFormFactory(static function (ContainerBuilder $container) {
            $container->register(RenamedFieldData::class, RenamedFieldData::class)->addResourceTag('form.data_class');
        });

        $data = new RenamedFieldData();
        $form = $factory->create(RenamedFieldData::class, $data);

        $this->assertSame('', $form->get('publicName')->getConfig()->getEmptyData());
        $this->assertInstanceOf(\Closure::class, $form->get('publicNickname')->getConfig()->getEmptyData());

        $form->submit(['publicName' => '', 'publicNickname' => '']);

        $this->assertTrue($form->isSynchronized());
        $this->assertSame('', $data->internalName);
        $this->assertNull($data->internalNickname);
    }

    public function testFieldTypesAreGuessedFromTheDeclaredTypesOfTheProperties()
    {
        $factory = $this->createFormFactory(static function (ContainerBuilder $container) {
            $container->register('form.type_guesser.type_info', TypeInfoFormTypeGuesser::class)->addTag('form.type_guesser');
            $container->register(TypedFieldsData::class, TypedFieldsData::class)->addResourceTag('form.data_class');
        });

        $data = new TypedFieldsData();
        $form = $factory->create(TypedFieldsData::class, $data);

        $this->assertInstanceOf(IntegerType::class, $form->get('minutes')->getConfig()->getType()->getInnerType());
        $this->assertFalse($form->get('minutes')->isRequired());
        $this->assertInstanceOf(IntegerType::class, $form->get('publicAge')->getConfig()->getType()->getInnerType());
        $this->assertFalse($form->get('publicAge')->isRequired());
        $this->assertInstanceOf(DateTimeType::class, $form->get('startsAt')->getConfig()->getType()->getInnerType());

        $form->submit(['minutes' => '90', 'publicAge' => '42', 'startsAt' => '2026-10-10T18:30']);

        $this->assertTrue($form->isSynchronized());
        $this->assertSame(90, $data->minutes);
        $this->assertSame(42, $data->internalAge);
        $this->assertInstanceOf(DatePoint::class, $data->startsAt);
        $this->assertSame('2026-10-10 18:30', $data->startsAt->format('Y-m-d H:i'));
    }

    public function testUndiscoveredDataClassGetsADedicatedError()
    {
        $factory = $this->createFormFactory();

        $this->expectException(InvalidArgumentException::class);
        $this->expectExceptionMessage('Could not load type "Symfony\\Component\\Form\\Tests\\DependencyInjection\\ReferenceData": the class uses the #[AsFormType] attribute but is not registered as a form type. Make sure the class is discovered by the service container.');

        $factory->create(ReferenceData::class);
    }

    private function createFormFactory(?callable $configurator = null, bool $dumpContainer = false): FormFactoryInterface
    {
        $container = new ContainerBuilder();
        $container->register('form.extension', DependencyInjectionExtension::class)
            ->setPublic(true)
            ->setArguments([null, [], new IteratorArgument([])]);
        $container->addCompilerPass(new FormPass());

        $container->register(UserData::class, UserData::class)->addResourceTag('form.data_class');
        $container->register(AdminData::class, AdminData::class)->addResourceTag('form.data_class');
        $container->register('.abstract.'.VehicleData::class, VehicleData::class)->setAbstract(true)->addResourceTag('form.data_class');
        $container->register(CarData::class, CarData::class)->addResourceTag('form.data_class');

        if ($configurator) {
            $configurator($container);
        }

        $container->compile();

        if ($dumpContainer) {
            $class = 'DataClassFormIntegrationTestContainer'.md5($this->name().$this->dataName());
            eval('?>'.(new PhpDumper($container))->dump(['class' => $class]));
            $container = new $class();
        }

        return Forms::createFormFactoryBuilder()
            ->addExtension($container->get('form.extension'))
            ->getFormFactory();
    }
}

class UserDataExtension extends AbstractTypeExtension
{
    public static function getExtendedTypes(): iterable
    {
        yield UserData::class;
    }

    public function buildForm(FormBuilderInterface $builder, array $options): void
    {
        $builder->add('extra', null, ['mapped' => false]);
    }
}

#[AsFormType(options: ['label' => '%root%'])]
class PercentData
{
    #[FormField(options: ['label' => '100% of %value%'])]
    public ?string $rate = null;
}

class ColorLabeler
{
    public function label(string $choice): string
    {
        return strtoupper($choice);
    }
}

#[AsFormType]
class ReferenceData
{
    #[FormField(ChoiceType::class, [
        'choices' => ['red', 'blue'],
        'choice_label' => [new Reference('color_labeler'), 'label'],
    ])]
    public ?string $color = null;
}

class TagsTransformer implements DataTransformerInterface
{
    public function transform(mixed $value): string
    {
        return implode(', ', $value ?? []);
    }

    public function reverseTransform(mixed $value): array
    {
        return null === $value ? [] : explode(', ', $value);
    }
}

#[AsFormType]
class TagsData
{
    #[FormField(TextType::class, modelTransformer: TagsTransformer::class)]
    public array $tags = [];
}

class CompanionExtension extends AbstractTypeExtension
{
    public static function getExtendedTypes(): iterable
    {
        return [CompanionData::class];
    }

    public function buildForm(FormBuilderInterface $builder, array $options): void
    {
        $builder->add('companion', null, ['mapped' => false]);
    }
}

#[\Attribute(\Attribute::TARGET_PROPERTY)]
class ColorChoiceField extends FormField
{
    public function __construct()
    {
        parent::__construct(ChoiceType::class, [
            'choices' => ['red', 'blue'],
            'choice_label' => static fn (string $choice): string => strtoupper($choice),
        ]);
    }
}

#[AsFormType]
class ColorChoiceData
{
    #[ColorChoiceField]
    public ?string $color = null;
}

abstract class ParentColorChoiceData
{
    #[ColorChoiceField]
    private ?string $color = null;
}

#[AsFormType]
class ChildColorChoiceData extends ParentColorChoiceData
{
}

#[AsFormType]
class CompanionData
{
    #[FormField]
    public ?string $name = null;
}

#[AsFormType]
class RenamedFieldData
{
    #[FormField(name: 'publicName')]
    public string $internalName = 'foo';

    #[FormField(name: 'publicNickname')]
    public ?string $internalNickname = 'bar';
}

#[AsFormType]
class TypedFieldsData
{
    #[FormField]
    public ?int $minutes = null;

    #[FormField(name: 'publicAge')]
    public ?int $internalAge = null;

    #[FormField]
    public ?DatePoint $startsAt = null;
}
