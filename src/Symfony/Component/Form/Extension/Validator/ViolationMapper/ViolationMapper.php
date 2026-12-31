<?php

/*
 * This file is part of the Symfony package.
 *
 * (c) Fabien Potencier <fabien@symfony.com>
 *
 * For the full copyright and license information, please view the LICENSE
 * file that was distributed with this source code.
 */

namespace Symfony\Component\Form\Extension\Validator\ViolationMapper;

use Symfony\Component\Form\FileUploadError;
use Symfony\Component\Form\FormError;
use Symfony\Component\Form\FormInterface;
use Symfony\Component\Form\FormRendererInterface;
use Symfony\Component\Form\Util\InheritDataAwareIterator;
use Symfony\Component\PropertyAccess\PropertyPathBuilder;
use Symfony\Component\PropertyAccess\PropertyPathInterface;
use Symfony\Component\PropertyAccess\PropertyPathIterator;
use Symfony\Component\PropertyAccess\PropertyPathIteratorInterface;
use Symfony\Component\Validator\Constraints\File;
use Symfony\Component\Validator\ConstraintViolation;
use Symfony\Component\Validator\Mapping\CascadingStrategy;
use Symfony\Component\Validator\Mapping\ClassMetadataInterface;
use Symfony\Component\Validator\Mapping\Factory\MetadataFactoryInterface;
use Symfony\Contracts\Service\ResetInterface;
use Symfony\Contracts\Translation\TranslatableInterface;
use Symfony\Contracts\Translation\TranslatorInterface;

/**
 * @author Bernhard Schussek <bschussek@gmail.com>
 */
class ViolationMapper implements ViolationMapperInterface, ResetInterface
{
    private bool $allowNonSynchronized = false;
    private ?FormInterface $root = null;
    private array $children = [];
    private array $camelizedChildren = [];

    public function __construct(
        private ?FormRendererInterface $formRenderer = null,
        private ?TranslatorInterface $translator = null,
        private ?MetadataFactoryInterface $metadataFactory = null,
    ) {
    }

    public function mapViolation(ConstraintViolation $violation, FormInterface $form, bool $allowNonSynchronized = false): void
    {
        $this->allowNonSynchronized = $allowNonSynchronized;

        if ($form !== $this->root || !$form->isSubmitted()) {
            $this->root = $form;
            $this->children = $this->camelizedChildren = [];
        }

        // The scope is the currently found most specific form that
        // an error should be mapped to. After setting the scope, the
        // mapper will try to continue to find more specific matches in
        // the children of scope. If it cannot, the error will be
        // mapped to this scope.
        $scope = null;

        $violationPath = null;
        $relativePath = null;
        $originForms = [];
        $match = false;

        // Don't create a ViolationPath instance for empty property paths
        if ('' !== $violation->getPropertyPath()) {
            $violationPath = new ViolationPath($violation->getPropertyPath());
            $relativePath = $this->reconstructPath($violationPath, $form, $originForms);
        }

        // This case happens if the violation path is empty and thus
        // the violation should be mapped to the root form
        if (null === $violationPath) {
            $scope = $form;
        }

        // In general, mapping happens from the root form to the leaf forms
        // First, the rules of the root form are applied to determine
        // the subsequent descendant. The rules of this descendant are then
        // applied to find the next and so on, until we have found the
        // most specific form that matches the violation.

        // If any of the forms found in this process is not synchronized,
        // mapping is aborted. Non-synchronized forms could not reverse
        // transform the value entered by the user, thus any further violations
        // caused by the (invalid) reverse transformed value should be
        // ignored.

        if (null !== $relativePath) {
            // Set the scope to the root of the relative path
            // This root will usually be $form. If the path contains
            // an unmapped form though, the last unmapped form found
            // will be the root of the path.
            $scope = $relativePath->getRoot();
            $it = new PropertyPathIterator($relativePath);

            while ($this->acceptsErrors($scope) && null !== ($child = $this->matchChild($scope, $it, $originForms))) {
                $scope = $child;
                $it->next();
                $match = true;
            }
        }

        // This case happens if an error happened in the data under a
        // form inheriting its parent data that does not match any of the
        // children of that form.
        if (null !== $violationPath && !$match) {
            // If we could not map the error to anything more specific
            // than the root element, map it to the innermost directly
            // mapped form of the violation path
            // e.g. "children[foo].children[bar].data.baz"
            // Here the innermost directly mapped child is "bar"

            $scope = $form;
            $it = new ViolationPathIterator($violationPath);

            // Note: acceptsErrors() will always return true for forms inheriting
            // their parent data, because these forms can never be non-synchronized
            // (they don't do any data transformation on their own)
            while ($this->acceptsErrors($scope) && $it->valid() && $it->mapsForm()) {
                if (!$scope->has($it->current())) {
                    // Break if we find a reference to a non-existing child
                    break;
                }

                $scope = $scope->get($it->current());
                $it->next();
            }
        }

        // Follow dot rules until we have the final target
        $mapping = $scope->getConfig()->getOption('error_mapping');

        while ($this->acceptsErrors($scope) && isset($mapping['.'])) {
            $dotRule = new MappingRule($scope, '.', $mapping['.']);
            $scope = $dotRule->getTarget();
            $mapping = $scope->getConfig()->getOption('error_mapping');
        }

        // Only add the error if the form is synchronized
        if ($this->acceptsErrors($scope)) {
            // the File constraint reports upload errors with their UPLOAD_ERR_* code
            if ($violation->getConstraint() instanceof File && ctype_digit((string) $violation->getCode())) {
                $errorsTarget = $scope;

                while (null !== $errorsTarget->getParent() && $errorsTarget->getConfig()->getErrorBubbling()) {
                    $errorsTarget = $errorsTarget->getParent();
                }

                $errors = $errorsTarget->getErrors();
                $errorsTarget->clearErrors();

                foreach ($errors as $error) {
                    if (!$error instanceof FileUploadError) {
                        $errorsTarget->addError($error);
                    }
                }
            }

            $message = $violation->getMessage();
            $messageTemplate = $violation->getMessageTemplate();

            if (str_contains($message, '{{ label }}') || str_contains($messageTemplate, '{{ label }}')) {
                $form = $scope;

                do {
                    $labelFormat = $form->getConfig()->getOption('label_format');
                } while (null === $labelFormat && null !== $form = $form->getParent());

                if (null !== $labelFormat) {
                    $label = str_replace(
                        [
                            '%name%',
                            '%id%',
                        ],
                        [
                            $scope->getName(),
                            (string) $scope->getPropertyPath(),
                        ],
                        $labelFormat
                    );
                } else {
                    $label = $scope->getConfig()->getOption('label');
                }

                if (false !== $label) {
                    if (null === $label && null !== $this->formRenderer) {
                        $label = $this->formRenderer->humanize($scope->getName());
                    } else {
                        $label ??= $scope->getName();
                    }

                    if (null !== $this->translator) {
                        if ($label instanceof TranslatableInterface) {
                            $label = $label->trans($this->translator, $scope->getRoot()->getConfig()->getOption('error_translation_locale'));
                        } else {
                            $form = $scope;
                            $translationParameters[] = $form->getConfig()->getOption('label_translation_parameters', []);

                            do {
                                $translationDomain = $form->getConfig()->getOption('translation_domain');
                                array_unshift(
                                    $translationParameters,
                                    $form->getConfig()->getOption('label_translation_parameters', [])
                                );
                            } while (null === $translationDomain && null !== $form = $form->getParent());

                            $translationParameters = array_merge([], ...$translationParameters);

                            $label = $this->translator->trans(
                                $label,
                                $translationParameters,
                                $translationDomain,
                                $scope->getRoot()->getConfig()->getOption('error_translation_locale')
                            );
                        }
                    }

                    $message = str_replace('{{ label }}', $label, $message);
                    $messageTemplate = str_replace('{{ label }}', $label, $messageTemplate);
                }
            }

            $scope->addError(new FormError(
                $message,
                $messageTemplate,
                $violation->getParameters(),
                $violation->getPlural(),
                $violation
            ));
        }
    }

    public function reset(): void
    {
        $this->root = null;
        $this->children = $this->camelizedChildren = [];
    }

    /**
     * Tries to match the beginning of the property path at the
     * current position against the children of the scope.
     *
     * If a matching child is found, it is returned. Otherwise
     * null is returned.
     *
     * @param array<int, FormInterface> $originForms The originating forms indexed by their offset in the reconstructed property path
     */
    private function matchChild(FormInterface $form, PropertyPathIteratorInterface $it, array $originForms): ?FormInterface
    {
        $candidates = [];
        $chunk = '';
        $foundAtIndex = null;

        // Construct mapping rules for the given form
        /** @var MappingRule[] $rules */
        $rules = [];

        foreach ($form->getConfig()->getOption('error_mapping') as $propertyPath => $targetPath) {
            // Dot rules are considered at the very end
            if ('.' !== $propertyPath) {
                $rules[] = new MappingRule($form, $propertyPath, $targetPath);
            }
        }

        if (!isset($this->children[$id = spl_object_id($form)])) {
            $allChildren = iterator_to_array(new \RecursiveIteratorIterator(new InheritDataAwareIterator($form)), false);
            $children = $entries = [];

            foreach ($allChildren as $child) {
                $propertyPath = $child->getPropertyPath();
                $children[(string) $propertyPath][] = $child;

                if (1 === $propertyPath?->getLength() && $propertyPath->isIndex(0) && \is_object($data = $child->getData())) {
                    $entries[spl_object_id($data)] ??= $child;
                }
            }

            $this->children[$id] = [$allChildren, $children, $entries];
        }

        [, $children, $entries] = $this->children[$id];
        $startIndex = $it->valid() ? $it->key() : null;
        $origin = null !== $startIndex ? ($originForms[$startIndex] ?? null) : null;

        while ($it->valid()) {
            if ($it->isIndex()) {
                $chunk .= '['.$it->current().']';
            } else {
                $chunk .= ('' === $chunk ? '' : '.').$it->current();
            }

            // Test mapping rules as long as we have any
            foreach ($rules as $key => $rule) {
                // Mapping rule matches completely, terminate.
                if (null !== ($form = $rule->match($chunk))) {
                    return $form;
                }

                // Keep only rules that have $chunk as prefix
                if (!$rule->isPrefix($chunk)) {
                    unset($rules[$key]);
                }
            }

            if (isset($children[$chunk])) {
                $candidates = $children[$chunk];
                $foundAtIndex = $it->key();
            }

            $it->next();
        }

        // The keys of the validated collection can differ from the names of its entries, e.g. when an adder appended them
        if ($entries && null !== $startIndex && $startIndex === ($foundAtIndex ?? $startIndex)
            && \is_object($data = $this->getValidatedValue($it, $startIndex, $originForms))
            && null !== ($entry = $entries[spl_object_id($data)] ?? null)
            && !array_filter($candidates, static fn (FormInterface $candidate) => $data === $candidate->getData())
        ) {
            $it->seek($startIndex);

            return $entry;
        }

        // No child matched the violation path verbatim: retry with camelized paths.
        if (null === $foundAtIndex) {
            return null !== $startIndex ? $this->matchCamelizedChild($id, $it, $startIndex, $originForms) : null;
        }

        if (\in_array($origin, $candidates, true)) {
            $candidates = [$origin];
        }

        return $this->selectCandidate($candidates, $it, $foundAtIndex, $originForms);
    }

    /**
     * Tries to match the beginning of the property path at the current position
     * against the children of the scope, comparing camelized property paths.
     *
     * The property accessor camelizes property paths when it looks for getters and
     * setters, which makes a child named "discount_price" read and write the
     * "discountPrice" property the violation points at.
     *
     * @param array<int, FormInterface> $originForms
     */
    private function matchCamelizedChild(int $id, PropertyPathIteratorInterface $it, int $startIndex, array $originForms): ?FormInterface
    {
        $candidates = [];
        $chunk = '';
        $foundAtIndex = null;

        if (!isset($this->camelizedChildren[$id])) {
            $this->camelizedChildren[$id] = [];

            foreach ($this->children[$id][0] as $child) {
                $this->camelizedChildren[$id][self::camelizePath($child->getPropertyPath())][] = $child;
            }
        }

        for ($it->seek($startIndex); $it->valid(); $it->next()) {
            if ($it->isIndex()) {
                $chunk .= '['.$it->current().']';
            } else {
                $chunk .= ('' === $chunk ? '' : '.').self::camelize($it->current());
            }

            if (isset($this->camelizedChildren[$id][$chunk])) {
                $candidates = $this->camelizedChildren[$id][$chunk];
                $foundAtIndex = $it->key();
            }
        }

        return null !== $foundAtIndex ? $this->selectCandidate($candidates, $it, $foundAtIndex, $originForms) : null;
    }

    /**
     * Selects the candidate through which the longest part of the property path can be matched, the last one on a tie.
     *
     * @param non-empty-list<FormInterface> $candidates  The children whose property path matches the path up to $foundAtIndex
     * @param array<int, FormInterface>     $originForms
     */
    private function selectCandidate(array $candidates, PropertyPathIteratorInterface $it, int $foundAtIndex, array $originForms): FormInterface
    {
        $target = end($candidates);

        if (1 < \count($candidates)) {
            $deepestIndex = -1;

            foreach ($candidates as $candidate) {
                $it->seek($foundAtIndex);

                if ($deepestIndex <= $index = $this->matchDescendants($candidate, $it, $originForms)) {
                    $target = $candidate;
                    $deepestIndex = $index;
                }
            }
        }

        $it->seek($foundAtIndex);

        return $target;
    }

    /**
     * Returns the index of the last element of the property path that the mapping can reach through the descendants of the form.
     *
     * @param array<int, FormInterface> $originForms
     */
    private function matchDescendants(FormInterface $form, PropertyPathIteratorInterface $it, array $originForms): int
    {
        $index = $it->key();

        for ($it->next(); $this->acceptsErrors($form) && $it->valid() && null !== $form = $this->matchChild($form, $it, $originForms); $it->next()) {
            $index = $it->key();
        }

        return $index;
    }

    /**
     * Reads the value that the validator found at the given offset of the path, or null if the path has the name of a form there.
     *
     * @param array<int, FormInterface> $originForms
     */
    private function getValidatedValue(PropertyPathIteratorInterface $it, int $index, array $originForms): mixed
    {
        $form = $this->root;
        $start = 0;

        // The path starts with the property paths of the origin forms, what follows is relative to the data of the last one
        if ($originForms) {
            $start = array_key_last($originForms);
            $form = $originForms[$start];
            $start += $form->getPropertyPath()->getLength();
        }

        if ($index < $start) {
            return null;
        }

        $value = $form->getData();

        for ($it->seek($start); $it->valid() && $it->key() <= $index; $it->next()) {
            $element = $it->current();

            if ($it->isIndex()) {
                try {
                    $value = \is_array($value) || $value instanceof \ArrayAccess ? $value[$element] ?? null : null;
                } catch (\Throwable) {
                    // Some collections reject string keys, e.g. \SplObjectStorage
                    return null;
                }

                continue;
            }

            $metadata = \is_object($value) ? $this->metadataFactory?->getMetadataFor($value) : null;

            if (!$metadata instanceof ClassMetadataInterface) {
                return null;
            }

            $member = null;

            foreach ($metadata->getPropertyMetadata($element) as $candidate) {
                // When both a property and its getter have constraints, the path of an entry comes from the one that cascades
                if (null === $member || CascadingStrategy::CASCADE === $candidate->getCascadingStrategy()) {
                    $member = $candidate;
                }
            }

            $value = $member?->getPropertyValue($value);
        }

        return $value;
    }

    /**
     * Reconstructs a property path from a violation path and a form tree.
     *
     * @param array<int, FormInterface> $originForms The originating forms indexed by their offset in the reconstructed property path
     */
    private function reconstructPath(ViolationPath $violationPath, FormInterface $origin, array &$originForms): ?RelativePath
    {
        $propertyPathBuilder = new PropertyPathBuilder($violationPath);
        $it = $violationPath->getIterator();
        $scope = $origin;

        // Remember the current index in the builder
        $i = 0;

        // Expand elements that map to a form (like "children[address]")
        for ($it->rewind(); $it->valid() && $it->mapsForm(); $it->next()) {
            if (!$scope->has($it->current())) {
                // Scope relates to a form that does not exist
                // Bail out
                break;
            }

            // Process child form
            $scope = $scope->get($it->current());

            if ($scope->getConfig()->getInheritData()) {
                // Form inherits its parent data
                // Cut the piece out of the property path and proceed
                $propertyPathBuilder->remove($i);
            } else {
                /** @var PropertyPathInterface $propertyPath */
                $propertyPath = $scope->getPropertyPath();

                if (null === $propertyPath) {
                    // Property path of a mapped form is null
                    // Should not happen, bail out
                    break;
                }

                $originForms[$i] = $scope;
                $propertyPathBuilder->replace($i, 1, $propertyPath);
                $i += $propertyPath->getLength();
            }
        }

        $finalPath = $propertyPathBuilder->getPropertyPath();

        return null !== $finalPath ? new RelativePath($origin, $finalPath) : null;
    }

    private function acceptsErrors(FormInterface $form): bool
    {
        return $this->allowNonSynchronized || $form->isSynchronized();
    }

    private static function camelizePath(?PropertyPathInterface $path): string
    {
        if (null === $path) {
            return '';
        }

        $camelized = '';

        foreach ($path->getElements() as $i => $element) {
            if ($path->isIndex($i)) {
                $camelized .= '['.$element.']';
            } else {
                $camelized .= ('' === $camelized ? '' : '.').self::camelize($element);
            }
        }

        return $camelized;
    }

    private static function camelize(string $string): string
    {
        if ('' === ltrim($string, '_')) {
            return $string;
        }

        return str_replace(' ', '', ucwords(str_replace('_', ' ', $string)));
    }
}
