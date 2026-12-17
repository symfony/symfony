<?php

/*
 * This file is part of the Symfony package.
 *
 * (c) Fabien Potencier <fabien@symfony.com>
 *
 * For the full copyright and license information, please view the LICENSE
 * file that was distributed with this source code.
 */

namespace Symfony\Component\Form\Extension\Validator\EventListener;

use Symfony\Component\EventDispatcher\EventSubscriberInterface;
use Symfony\Component\Form\Button;
use Symfony\Component\Form\Event\PostValidateEvent;
use Symfony\Component\Form\Extension\Validator\Constraints\Form;
use Symfony\Component\Form\Extension\Validator\ViolationMapper\ViolationMapperInterface;
use Symfony\Component\Form\FormEvent;
use Symfony\Component\Form\FormEvents;
use Symfony\Component\Form\FormInterface;
use Symfony\Component\Validator\Validator\ValidatorInterface;

/**
 * @author Bernhard Schussek <bschussek@gmail.com>
 */
class ValidationListener implements EventSubscriberInterface
{
    public static function getSubscribedEvents(): array
    {
        return [FormEvents::POST_SUBMIT => 'validateForm'];
    }

    public function __construct(
        private readonly ValidatorInterface $validator,
        private readonly ViolationMapperInterface $violationMapper,
    ) {
    }

    public function validateForm(FormEvent $event): void
    {
        $form = $event->getForm();

        if ($form->isRoot()) {
            // Form groups are validated internally (FormValidator). Here we don't set groups as they are retrieved into the validator.
            foreach ($this->validator->validate($form) as $violation) {
                // Allow the "invalid" constraint to be put onto
                // non-synchronized forms
                $allowNonSynchronized = $violation->getConstraint() instanceof Form && Form::NOT_SYNCHRONIZED_ERROR === $violation->getCode();

                $this->violationMapper->mapViolation($violation, $form, $allowNonSynchronized);
            }

            $this->dispatchPostValidateEvent($form);
        }
    }

    /**
     * Each form has its own event dispatcher, so listeners on nested forms
     * can only be found by visiting every node of the tree.
     */
    private function dispatchPostValidateEvent(FormInterface $form): void
    {
        if ($form instanceof Button || !$form->isSubmitted()) {
            return;
        }

        foreach ($form as $child) {
            $this->dispatchPostValidateEvent($child);
        }

        $dispatcher = $form->getConfig()->getEventDispatcher();

        if ($dispatcher->hasListeners(FormEvents::POST_VALIDATE)) {
            $dispatcher->dispatch(new PostValidateEvent($form, $form->getData()), FormEvents::POST_VALIDATE);
        }
    }
}
