<?php

/*
 * This file is part of the Symfony package.
 *
 * (c) Fabien Potencier <fabien@symfony.com>
 *
 * For the full copyright and license information, please view the LICENSE
 * file that was distributed with this source code.
 */

namespace Symfony\Component\Form\Flow;

use Symfony\Component\Form\Exception\BadMethodCallException;
use Symfony\Component\Form\Exception\InvalidArgumentException;
use Symfony\Component\Form\Exception\LogicException;
use Symfony\Component\Form\Extension\Core\Type\FormType;
use Symfony\Component\Form\Flow\DataStorage\DataStorageInterface;
use Symfony\Component\Form\Flow\StepAccessor\StepAccessorInterface;
use Symfony\Component\Form\FormBuilder;
use Symfony\Component\Form\FormBuilderInterface;

/**
 * A builder for creating {@link FormFlow} instances.
 *
 * @author Yonel Ceruto <open@yceruto.dev>
 *
 * @implements \IteratorAggregate<string, FormBuilderInterface>
 */
class FormFlowBuilder extends FormBuilder implements FormFlowBuilderInterface
{
    /**
     * @var array<string, StepFlowBuilderConfigInterface>
     */
    private array $steps = [];
    private array $initialOptions = [];
    private DataStorageInterface $dataStorage;
    private StepAccessorInterface $stepAccessor;

    public function createStepGroup(string $name): StepFlowBuilderConfigInterface
    {
        if ($this->locked) {
            throw new BadMethodCallException('FormFlowBuilder methods cannot be accessed anymore once the builder is turned into a FormFlowConfigInterface instance.');
        }

        return new StepFlowBuilder($name)->setGroup(true);
    }

    public function createStep(string $name, string $type = FormType::class, array $options = []): StepFlowBuilderConfigInterface
    {
        if ($this->locked) {
            throw new BadMethodCallException('FormFlowBuilder methods cannot be accessed anymore once the builder is turned into a FormFlowConfigInterface instance.');
        }

        return new StepFlowBuilder($name, $type, $options);
    }

    public function addStep(StepFlowBuilderConfigInterface|string $name, string $type = FormType::class, array $options = [], ?callable $skip = null, int $priority = 0): static
    {
        if ($this->locked) {
            throw new BadMethodCallException('FormFlowBuilder methods cannot be accessed anymore once the builder is turned into a FormFlowConfigInterface instance.');
        }

        if ($name instanceof StepFlowBuilderConfigInterface) {
            $this->steps[$name->getName()] = $name;

            return $this;
        }

        $this->steps[$name] = $this->createStep($name, $type, $options)
            ->setSkip($skip ? $skip(...) : null)
            ->setPriority($priority)
        ;

        return $this;
    }

    public function removeStep(string $name): static
    {
        if ($this->locked) {
            throw new BadMethodCallException('FormFlowBuilder methods cannot be accessed anymore once the builder is turned into a FormFlowConfigInterface instance.');
        }

        unset($this->steps[$name]);

        return $this;
    }

    public function hasStep(string $name): bool
    {
        if (isset($this->steps[$name])) {
            return true;
        }

        foreach ($this->steps as $step) {
            if ($step->hasStep($name)) {
                return true;
            }
        }

        return false;
    }

    public function getStep(string $name): StepFlowBuilderConfigInterface
    {
        if (isset($this->steps[$name])) {
            return $this->steps[$name];
        }

        foreach ($this->steps as $step) {
            try {
                return $step->getStep($name);
            } catch (InvalidArgumentException) {
                // Continue searching
            }
        }

        throw new InvalidArgumentException(\sprintf('Step "%s" does not exist.', $name));
    }

    public function getSteps(): array
    {
        return $this->steps;
    }

    public function setInitialOptions(array $options): static
    {
        if ($this->locked) {
            throw new BadMethodCallException('FormFlowBuilder methods cannot be accessed anymore once the builder is turned into a FormFlowConfigInterface instance.');
        }

        $this->initialOptions = $options;

        return $this;
    }

    public function getInitialStep(): string
    {
        $defaultStep = $this->resolveFirstStep();

        if (!isset($this->initialOptions['data'])) {
            return $defaultStep;
        }

        $initialStep = (string) $this->stepAccessor->getStep($this->initialOptions['data'], $defaultStep);

        return $this->hasStep($initialStep) ? $initialStep : $defaultStep;
    }

    public function getInitialOptions(): array
    {
        return $this->initialOptions;
    }

    public function setDataStorage(DataStorageInterface $dataStorage): static
    {
        if ($this->locked) {
            throw new BadMethodCallException('FormFlowBuilder methods cannot be accessed anymore once the builder is turned into a FormFlowConfigInterface instance.');
        }

        $this->dataStorage = $dataStorage;

        // make sure the current data is available immediately
        $this->setData($dataStorage->load($this->getData()));

        return $this;
    }

    public function getDataStorage(): DataStorageInterface
    {
        return $this->dataStorage;
    }

    public function setStepAccessor(StepAccessorInterface $stepAccessor): static
    {
        if ($this->locked) {
            throw new BadMethodCallException('FormFlowBuilder methods cannot be accessed anymore once the builder is turned into a FormFlowConfigInterface instance.');
        }

        $this->stepAccessor = $stepAccessor;

        return $this;
    }

    public function getStepAccessor(): StepAccessorInterface
    {
        return $this->stepAccessor;
    }

    public function isAutoReset(): bool
    {
        return $this->getOption('auto_reset');
    }

    public function getFormConfig(): FormFlowConfigInterface
    {
        /** @var self $config */
        $config = parent::getFormConfig();

        foreach ($config->steps as $name => $step) {
            $config->steps[$name] = $step->getStepConfig();
        }

        return $config;
    }

    public function getForm(): FormFlowInterface
    {
        if ($this->locked) {
            throw new BadMethodCallException('FormFlowBuilder methods cannot be accessed anymore once the builder is turned into a FormFlowConfigInterface instance.');
        }

        $flow = $this->createFormFlow();

        foreach ($this->all() as $child) {
            if ($child instanceof FormFlowBuilderInterface) {
                throw new LogicException('Nested form flows is not currently supported.');
            }

            // Automatic initialization is only supported on root forms
            $flow->add($child->setAutoInitialize(false)->getForm());
        }

        if ($this->getAutoInitialize()) {
            // Automatically initialize the form if it is configured so
            $flow->initialize();
        }

        return $flow;
    }

    private function createFormFlow(): FormFlowInterface
    {
        if (!$this->steps) {
            throw new InvalidArgumentException('Steps not configured.');
        }

        uasort($this->steps, static fn (StepFlowBuilderConfigInterface $a, StepFlowBuilderConfigInterface $b): int => $b->getPriority() <=> $a->getPriority());

        if (null === $this->getData()) {
            $this->setData($this->createEmptyData());
        }

        $currentStep = $this->resolveCurrentStep();
        $config = $this->getFormConfig();

        $step = $this->getStep($currentStep);
        $this->add($step->getName(), $step->getType(), $step->getOptions());

        $cursor = new FormFlowCursor($config->getSteps(), $currentStep, $this->getData());
        $this->pruneActionButtons($this, $cursor);

        return new FormFlow($config, $cursor);
    }

    /**
     * Creates the data of the flow when none was passed.
     *
     * A regular form creates its data lazily from the "empty_data" option on
     * submission, but a flow needs it before that to resolve the current step.
     */
    private function createEmptyData(): object|array
    {
        $emptyData = $this->getEmptyData();

        if ($emptyData instanceof \Closure) {
            // The closure expects the form it creates the data for, use a provisional flow built from the same config
            $config = $this->getFormConfig();
            $cursor = new FormFlowCursor($config->getSteps(), $this->resolveFirstNonGroupStep($this->steps) ?? (string) key($this->steps));

            $emptyData = $emptyData(new FormFlow($config, $cursor), null);
        } elseif (\is_object($emptyData)) {
            $emptyData = clone $emptyData;
        }

        if (\is_object($emptyData) || \is_array($emptyData)) {
            return $emptyData;
        }

        return null !== ($dataClass = $this->getDataClass()) ? new $dataClass() : [];
    }

    private function resolveCurrentStep(): string
    {
        $data = $this->getData();

        // fall back to the first step when no step is stored yet or when the stored one no longer exists
        if (!($currentStep = $this->getStepAccessor()->getStep($data)) || !$this->hasStep($currentStep)) {
            $currentStep = $this->resolveFirstStep();
            $this->getStepAccessor()->setStep($data, $currentStep);
            $this->setData($data);
        }

        return $currentStep;
    }

    /**
     * Finds the first navigable step in DFS pre-order.
     *
     * A step is navigable if it is neither a group nor skipped.
     */
    /**
     * Returns the first step that is not a group, or null when every step is one.
     *
     * Unlike resolveFirstStep(), this ignores skip conditions: it runs while the data
     * is still being created, so a skip closure cannot be evaluated yet.
     *
     * @param array<StepFlowBuilderConfigInterface> $steps
     */
    private function resolveFirstNonGroupStep(array $steps): ?string
    {
        foreach ($steps as $step) {
            if (!$step->isGroup()) {
                return $step->getName();
            }

            if (null !== $name = $this->resolveFirstNonGroupStep($step->getSteps())) {
                return $name;
            }
        }

        return null;
    }

    private function resolveFirstStep(?array $steps = null): string
    {
        foreach ($steps ?? $this->steps as $step) {
            if ($step->isSkipped($this->getData())) {
                // a skipped step takes its whole subtree with it
                continue;
            }

            if (!$step->isGroup()) {
                return $step->getName();
            }

            if ($children = $step->getSteps()) {
                try {
                    return $this->resolveFirstStep($children);
                } catch (LogicException) {
                    continue;
                }
            }
        }

        throw new LogicException('No navigable step found. All steps are groups or skipped.');
    }

    private function pruneActionButtons(FormBuilderInterface $builder, FormFlowCursor $cursor): void
    {
        foreach ($builder->all() as $child) {
            if ($child->count() > 0) {
                $this->pruneActionButtons($child, $cursor);

                continue;
            }

            if (!$child instanceof ButtonFlowBuilder || !\is_callable($include = $child->getOption('include_if'))) {
                continue;
            }

            if (!$include($cursor)) {
                $builder->remove($child->getName());
            }
        }
    }
}
