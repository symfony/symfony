<?php

/*
 * This file is part of the Symfony package.
 *
 * (c) Fabien Potencier <fabien@symfony.com>
 *
 * For the full copyright and license information, please view the LICENSE
 * file that was distributed with this source code.
 */

namespace Symfony\Component\Security\Core\Authorization\Voter;

use Symfony\Component\Security\Core\Authentication\Token\TokenInterface;

/**
 * Voter is an abstract default implementation of a voter.
 *
 * @author Roman Marintšenko <inoryy@gmail.com>
 * @author Grégoire Pineau <lyrixx@lyrixx.info>
 *
 * @template TAttribute of string
 * @template TSubject of mixed
 */
abstract class Voter implements VoterInterface, CacheableVoterInterface
{
    public function vote(TokenInterface $token, mixed $subject, array $attributes, ?Vote $vote = null): int
    {
        // abstain vote by default in case none of the attributes are supported
        $voteResult = self::ACCESS_ABSTAIN;

        foreach ($attributes as $attribute) {
            try {
                if (!$this->supports($attribute, $subject)) {
                    continue;
                }
            } catch (\TypeError $e) {
                if ('supports' === ($e->getTrace()[0]['function'] ?? null) && str_contains($e->getMessage(), '(): Argument #1 (') && str_contains($e->getMessage(), ', called in '.__FILE__.' on line ')) {
                    continue;
                }

                throw $e;
            }

            if (null !== $vote) {
                $vote->result = $voteResult;
            }

            if (null === $result = $this->voteOnAttribute($attribute, $subject, $token, $vote)) {
                continue;
            }

            if ($result) {
                // grant access as soon as at least one attribute returns a positive response
                if (null !== $vote) {
                    $vote->result = self::ACCESS_GRANTED;
                }

                return self::ACCESS_GRANTED;
            }

            // deny access when no attribute grants it and at least one returns a negative response
            $voteResult = self::ACCESS_DENIED;
        }

        if (null !== $vote) {
            $vote->result = $voteResult;
        }

        return $voteResult;
    }

    /**
     * Return false if your voter doesn't support the given attribute. Symfony will cache
     * that decision and won't call your voter again for that attribute.
     */
    public function supportsAttribute(string $attribute): bool
    {
        return true;
    }

    /**
     * Return false if your voter doesn't support the given subject type. Symfony will cache
     * that decision and won't call your voter again for that subject type.
     *
     * @param string $subjectType The type of the subject inferred by `get_class()` or `get_debug_type()`
     */
    public function supportsType(string $subjectType): bool
    {
        return true;
    }

    /**
     * Determines if the attribute and subject are supported by this voter.
     *
     * @param mixed $subject The subject to secure, e.g. an object the user wants to access or any other PHP type
     *
     * @psalm-assert-if-true TSubject $subject
     * @psalm-assert-if-true TAttribute $attribute
     */
    abstract protected function supports(string $attribute, mixed $subject): bool;

    /**
     * Perform a single access check operation on a given attribute, subject and token.
     * It is safe to assume that $attribute and $subject already passed the "supports()" method check.
     *
     * Return true to grant access, false to deny it, or null to abstain when the rule doesn't apply,
     * e.g. when the user of the token isn't one this voter decides for.
     *
     * @param TAttribute $attribute
     * @param TSubject   $subject
     * @param Vote|null  $vote      Should be used to explain the vote
     */
    abstract protected function voteOnAttribute(string $attribute, mixed $subject, TokenInterface $token, ?Vote $vote = null): ?bool;
}
