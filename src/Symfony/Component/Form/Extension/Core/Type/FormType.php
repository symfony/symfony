<?php

/*
 * This file is part of the Symfony package.
 *
 * (c) Fabien Potencier <fabien@symfony.com>
 *
 * For the full copyright and license information, please view the LICENSE
 * file that was distributed with this source code.
 */

namespace Symfony\Component\Form\Extension\Core\Type;

use Symfony\Component\Form\Exception\LogicException;
use Symfony\Component\Form\Extension\Core\DataAccessor\CallbackAccessor;
use Symfony\Component\Form\Extension\Core\DataAccessor\ChainAccessor;
use Symfony\Component\Form\Extension\Core\DataAccessor\PropertyPathAccessor;
use Symfony\Component\Form\Extension\Core\DataMapper\ConstructorMapper;
use Symfony\Component\Form\Extension\Core\DataMapper\DataMapper;
use Symfony\Component\Form\Extension\Core\EventListener\TrimListener;
use Symfony\Component\Form\FormBuilderInterface;
use Symfony\Component\Form\FormInterface;
use Symfony\Component\Form\FormView;
use Symfony\Component\OptionsResolver\Options;
use Symfony\Component\OptionsResolver\OptionsResolver;
use Symfony\Component\PropertyAccess\PropertyAccess;
use Symfony\Component\PropertyAccess\PropertyAccessorInterface;
use Symfony\Contracts\Translation\TranslatableInterface;

class FormType extends BaseType
{
    private DataMapper $dataMapper;

    public function __construct(?PropertyAccessorInterface $propertyAccessor = null)
    {
        $this->dataMapper = new DataMapper(new ChainAccessor([
            new CallbackAccessor(),
            new PropertyPathAccessor($propertyAccessor ?? PropertyAccess::createPropertyAccessor()),
        ]));
    }

    public function buildForm(FormBuilderInterface $builder, array $options): void
    {
        parent::buildForm($builder, $options);

        $isDataOptionSet = \array_key_exists('data', $options);

        $builder
            ->setRequired($options['required'])
            ->setErrorBubbling($options['error_bubbling'])
            ->setEmptyData($options['empty_data'])
            ->setPropertyPath($options['property_path'])
            ->setMapped($options['mapped'])
            ->setByReference($options['by_reference'])
            ->setInheritData($options['inherit_data'])
            ->setCompound($options['compound'])
            ->setData($isDataOptionSet ? $options['data'] : null)
            ->setDataLocked($isDataOptionSet)
            ->setDataMapper($options['compound'] ? $this->dataMapper : null)
            ->setMethod($options['method'])
            ->setAction($options['action']);

        if ($options['trim']) {
            $builder->addEventSubscriber(new TrimListener());
        }

        $builder->setIsEmptyCallback($options['is_empty_callback']);
    }

    public function buildView(FormView $view, FormInterface $form, array $options): void
    {
        parent::buildView($view, $form, $options);

        $name = $form->getName();
        $helpTranslationParameters = $options['help_translation_parameters'];

        if ($view->parent) {
            if ('' === $name) {
                throw new LogicException('Form node with empty name can be used only as root form node.');
            }

            // Complex fields are read-only if they themselves or their parents are.
            if (!isset($view->vars['attr']['readonly']) && isset($view->parent->vars['attr']['readonly']) && false !== $view->parent->vars['attr']['readonly']) {
                $view->vars['attr']['readonly'] = true;
            }

            if (!$options['help'] instanceof TranslatableInterface) {
                $helpTranslationParameters = array_merge($view->parent->vars['help_translation_parameters'], $helpTranslationParameters);
            }
        }

        $formConfig = $form->getConfig();
        $view->vars = array_replace($view->vars, [
            'errors' => $form->getErrors(),
            'valid' => $form->isSubmitted() ? $form->isValid() : true,
            'value' => $form->getViewData(),
            'data' => $form->getNormData(),
            'required' => $form->isRequired(),
            'label_attr' => $options['label_attr'],
            'help' => $options['help'],
            'help_attr' => $options['help_attr'],
            'help_html' => $options['help_html'],
            'help_translation_parameters' => $helpTranslationParameters,
            'compound' => $formConfig->getCompound(),
            'method' => $formConfig->getMethod(),
            'action' => $formConfig->getAction(),
            'submitted' => $form->isSubmitted(),
        ]);
    }

    public function finishView(FormView $view, FormInterface $form, array $options): void
    {
        $multipart = false;

        foreach ($view->children as $child) {
            if ($child->vars['multipart']) {
                $multipart = true;
                break;
            }
        }

        $view->vars['multipart'] = $multipart;

        if (!$view->parent) {
            self::resolveFormId($view, $form);

            if ($options['focus_first_error'] && $field = self::findFirstInvalidField($view)) {
                self::removeAutofocus($view);
                $field->vars['attr']['autofocus'] = true;
            }
        }
    }

    public function configureOptions(OptionsResolver $resolver): void
    {
        parent::configureOptions($resolver);

        // Derive "data_class" option from passed "data" object
        $dataClass = static fn (Options $options) => isset($options['data']) && \is_object($options['data']) ? $options['data']::class : null;

        // Derive "empty_data" closure from "data_class" option
        $emptyData = static function (Options $options) {
            $class = $options['data_class'];

            if (null !== $class) {
                return static fn (FormInterface $form) => $form->isEmpty() && !$form->isRequired() ? null : ConstructorMapper::instantiate($class, $form);
            }

            return static fn (FormInterface $form) => $form->getConfig()->getCompound() ? [] : '';
        };

        // Wrap "post_max_size_message" in a closure to translate it lazily
        $uploadMaxSizeMessage = static function (Options $options) {
            // Read the message here rather than in the returned closure: an arrow
            // function would capture $options and keep one Options instance alive
            // for every resolved form.
            $postMaxSizeMessage = $options['post_max_size_message'];

            return static fn () => $postMaxSizeMessage;
        };

        // For any form that is not represented by a single HTML control,
        // errors should bubble up by default
        $errorBubbling = static fn (Options $options) => $options['compound'] && !$options['inherit_data'];

        // If data is given, the form is locked to that data
        // (independent of its value)
        $resolver->setDefined([
            'data',
        ]);

        $resolver->setDefaults([
            'data_class' => $dataClass,
            'empty_data' => $emptyData,
            'trim' => true,
            'required' => true,
            'property_path' => null,
            'mapped' => true,
            'by_reference' => true,
            'error_bubbling' => $errorBubbling,
            'label_attr' => [],
            'inherit_data' => false,
            'compound' => true,
            'method' => 'POST',
            // According to RFC 2396 (http://www.ietf.org/rfc/rfc2396.txt)
            // section 4.2., empty URIs are considered same-document references
            'action' => '',
            'post_max_size_message' => 'The uploaded file was too large. Please try to upload a smaller file.',
            'upload_max_size_message' => $uploadMaxSizeMessage, // internal
            'allow_file_upload' => false,
            'allow_array_submission' => false,
            'help' => null,
            'help_attr' => [],
            'help_html' => false,
            'help_translation_parameters' => [],
            'invalid_message' => 'This value is not valid.',
            'invalid_message_parameters' => [],
            'is_empty_callback' => null,
            'getter' => null,
            'setter' => null,
            'error_translation_locale' => null,
            'focus_first_error' => false,
        ]);

        $resolver->setAllowedTypes('label_attr', 'array');
        $resolver->setAllowedTypes('action', 'string');
        $resolver->setAllowedTypes('upload_max_size_message', ['callable']);
        $resolver->setAllowedTypes('help', ['string', 'null', TranslatableInterface::class]);
        $resolver->setAllowedTypes('help_attr', 'array');
        $resolver->setAllowedTypes('help_html', 'bool');
        $resolver->setAllowedTypes('is_empty_callback', ['null', 'callable']);
        $resolver->setAllowedTypes('getter', ['null', 'callable']);
        $resolver->setAllowedTypes('setter', ['null', 'callable']);
        $resolver->setAllowedTypes('error_translation_locale', ['null', 'string']);
        $resolver->setAllowedTypes('focus_first_error', 'bool');

        $resolver->setInfo('getter', 'A callable that accepts two arguments (the view data and the current form field) and must return a value.');
        $resolver->setInfo('setter', 'A callable that accepts three arguments (a reference to the view data, the submitted value and the current form field).');
        $resolver->setInfo('error_translation_locale', 'The locale to translate the error messages of the form in, null to use the locale of the translator. Only the option of the root form is used.');
        $resolver->setInfo('focus_first_error', 'Whether the first invalid field gets the "autofocus" attribute when the form is displayed with errors. Only the option of the root form is used.');
    }

    public function getParent(): ?string
    {
        return null;
    }

    public function getBlockPrefix(): string
    {
        return 'form';
    }

    /**
     * Fills the "form_id" view variable of a root form and points the descendants that use the
     * "form_attr" option at it.
     *
     * The option can sit on any descendant, so the id is only known once the whole view tree
     * exists, which is what finishView() guarantees.
     */
    private static function resolveFormId(FormView $view, FormInterface $form): void
    {
        $rootFormAttr = $form->getConfig()->getOption('form_attr');
        $identifier = null;
        $referencing = [];

        self::collectFormAttr($view, $form, (bool) $rootFormAttr, $identifier, $referencing);

        // the id is only worth rendering on the <form> element once something points at it, so
        // that forms that do not use "form_attr" keep the markup they had
        if (!$referencing) {
            return;
        }

        // a string "form_attr" on the root already went into vars["id"], and it wins over the one
        // of a descendant
        if (\is_string($rootFormAttr) && '' !== $rootFormAttr) {
            $identifier = $view->vars['id'];
        }

        // an explicit id is the one the theme renders, and a string "form_attr" is an identifier
        // the application chose for that very purpose, so only an id derived from the form name
        // needs a prefix to tell it apart from the id of the element wrapping the fields
        $explicitId = $view->vars['attr']['id'] ?? null;
        $formId = \is_string($explicitId) && '' !== $explicitId ? $explicitId : $identifier;

        if (null === $formId && '' !== $view->vars['id']) {
            $formId = 'form_'.$view->vars['id'];
        }

        if (null === $formId) {
            throw new LogicException('"form_attr" option must be a string identifier on root form when it has no id.');
        }

        $view->vars['form_id'] = $formId;

        foreach ($referencing as $child) {
            $child->vars['attr']['form'] = $formId;
        }
    }

    /**
     * @param list<FormView> $referencing
     */
    private static function collectFormAttr(FormView $view, FormInterface $form, bool $all, ?string &$identifier, array &$referencing): void
    {
        $children = [];

        foreach ($form as $name => $child) {
            if (isset($view->children[$name])) {
                $children[] = [$view->children[$name], $child];
            }
        }

        // the prototypes of a collection are not among its children
        if (isset($view->vars['prototype']) && $prototype = $form->getConfig()->getAttribute('prototype')) {
            $children[] = [$view->vars['prototype'], $prototype];
        }

        foreach ($form->getConfig()->getAttribute('prototypes', []) as $name => $prototype) {
            if (isset($view->vars['prototypes'][$name])) {
                $children[] = [$view->vars['prototypes'][$name], $prototype];
            }
        }

        foreach ($children as [$childView, $child]) {
            $formAttr = $child->getConfig()->getOption('form_attr', false);

            if ($all || $formAttr) {
                $referencing[] = $childView;
            }

            if (null === $identifier && \is_string($formAttr) && '' !== $formAttr) {
                $identifier = $formAttr;
            }

            self::collectFormAttr($childView, $child, $all, $identifier, $referencing);
        }
    }

    private static function findFirstInvalidField(FormView $view): ?FormView
    {
        foreach ($view->children as $child) {
            $field = self::findFirstInvalidField($child);

            if (!$field && \count($child->vars['errors'] ?? [])) {
                $field = self::findFirstFocusableField($child);
            }

            if ($field) {
                return $field;
            }
        }

        return null;
    }

    private static function findFirstFocusableField(FormView $view): ?FormView
    {
        // buttons don't have this variable
        if (!isset($view->vars['compound'])) {
            return null;
        }

        if (!$view->vars['compound']) {
            return $view->vars['disabled'] || \in_array('hidden', $view->vars['block_prefixes'], true) ? null : $view;
        }

        $children = $view->children;

        if (preg_match('/\w+/', $view->vars['date_pattern'] ?? '', $matches)) {
            // the fields of a date are displayed in the order of its pattern
            $children = [$children[$matches[0]], ...$children];
        } elseif (($view->vars['expanded'] ?? false) && !$view->vars['multiple']) {
            // the keyboard enters a list of radio buttons through the checked one
            $children = [...array_filter($children, static fn (FormView $child) => $child->vars['checked']), ...$children];
        }

        foreach ($children as $child) {
            if ($field = self::findFirstFocusableField($child)) {
                return $field;
            }
        }

        return null;
    }

    private static function removeAutofocus(FormView $view): void
    {
        unset($view->vars['attr']['autofocus']);

        foreach ($view->children as $child) {
            self::removeAutofocus($child);
        }
    }
}
