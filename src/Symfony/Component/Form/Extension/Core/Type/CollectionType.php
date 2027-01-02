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

use Symfony\Component\Form\AbstractType;
use Symfony\Component\Form\Extension\Core\EventListener\ResizeFormListener;
use Symfony\Component\Form\FormBuilderInterface;
use Symfony\Component\Form\FormInterface;
use Symfony\Component\Form\FormView;
use Symfony\Component\OptionsResolver\Options;
use Symfony\Component\OptionsResolver\OptionsResolver;
use Symfony\Component\PropertyAccess\PropertyPathInterface;

class CollectionType extends AbstractType
{
    public function buildForm(FormBuilderInterface $builder, array $options): void
    {
        $resizePrototypeOptions = null;
        if ($options['allow_add'] && $options['prototype']) {
            $resizePrototypeOptions = array_replace($options['entry_options'], $options['prototype_options']);

            $prototypeDefaults = [
                'label' => $options['prototype_name'].'label__',
            ];
            if ($options['inherit_required']) {
                $prototypeDefaults['required'] = $options['required'];
            }
            $prototypeOptions = array_replace($prototypeDefaults, $resizePrototypeOptions);

            if (null !== $options['prototype_data']) {
                $prototypeOptions['data'] = $options['prototype_data'];
            }

            $prototype = $builder->create($options['prototype_name'], $options['entry_type'], $prototypeOptions);
            $builder->setAttribute('prototype', $prototype->getForm());
        }

        $resizeListener = new ResizeFormListener(
            $options['entry_type'],
            $options['entry_options'],
            $options['allow_add'],
            $options['allow_delete'],
            $options['delete_empty'],
            $resizePrototypeOptions,
            $options['keep_as_list'],
            null,
            $options['entry_name'],
            $options['reuse_entry_prototype'],
        );

        $builder->addEventSubscriber($resizeListener);
    }

    public function buildView(FormView $view, FormInterface $form, array $options): void
    {
        $view->vars = array_replace($view->vars, [
            'allow_add' => $options['allow_add'],
            'allow_delete' => $options['allow_delete'],
        ]);

        if ($form->getConfig()->hasAttribute('prototype')) {
            $prototype = $form->getConfig()->getAttribute('prototype');
            $view->vars['prototype'] = $prototype->setParent($form)->createView($view);
        }
    }

    public function finishView(FormView $view, FormInterface $form, array $options): void
    {
        $entryPrefixes = array_unique(['collection_entry', ...array_map(static fn (string $prefix): string => $prefix.'_entry', \array_slice($view->vars['block_prefixes'], 1, -1))]);

        foreach ($view as $name => $entryView) {
            if (!isset($form[$name])) {
                continue;
            }

            array_splice($entryView->vars['block_prefixes'], $form[$name]->getConfig()->getOption('block_prefix') ? -3 : -2, 0, array_diff($entryPrefixes, $entryView->vars['block_prefixes']));
        }

        /** @var FormInterface $prototype */
        if ($prototype = $form->getConfig()->getAttribute('prototype')) {
            if ($view->vars['prototype']->vars['multipart']) {
                $view->vars['multipart'] = true;
            }

            array_splice($view->vars['prototype']->vars['block_prefixes'], $prototype->getConfig()->getOption('block_prefix') ? -3 : -2, 0, array_diff($entryPrefixes, $view->vars['prototype']->vars['block_prefixes']));
        }
    }

    public function configureOptions(OptionsResolver $resolver): void
    {
        $entryOptionsNormalizer = static function (Options $options, $value) {
            $value['block_name'] = 'entry';

            return $value;
        };

        $resolver->setDefaults([
            'allow_add' => false,
            'allow_delete' => false,
            'prototype' => true,
            'prototype_data' => null,
            'prototype_name' => '__name__',
            'entry_type' => TextType::class,
            'entry_options' => [],
            'entry_name' => null,
            'prototype_options' => [],
            'delete_empty' => false,
            'invalid_message' => 'The collection is invalid.',
            'keep_as_list' => false,
            'inherit_required' => true,
            'reuse_entry_prototype' => false,
        ]);

        $resolver->setNormalizer('entry_options', $entryOptionsNormalizer);

        $resolver->setAllowedTypes('entry_name', ['null', 'string', 'callable', PropertyPathInterface::class]);
        $resolver->setAllowedTypes('delete_empty', ['bool', 'callable']);
        $resolver->setAllowedTypes('prototype_options', 'array');
        $resolver->setAllowedTypes('keep_as_list', ['bool']);
        $resolver->setAllowedTypes('inherit_required', ['bool']);
        $resolver->setAllowedTypes('reuse_entry_prototype', 'bool');
        $resolver->setInfo('reuse_entry_prototype', 'Reuse entry configuration for rows added during submission. Enable only if the entry type, child types and extensions can share their configuration across rows.');
    }

    public function getBlockPrefix(): string
    {
        return 'collection';
    }
}
