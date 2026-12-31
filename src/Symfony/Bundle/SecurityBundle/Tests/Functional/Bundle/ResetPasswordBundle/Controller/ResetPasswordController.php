<?php

/*
 * This file is part of the Symfony package.
 *
 * (c) Fabien Potencier <fabien@symfony.com>
 *
 * For the full copyright and license information, please view the LICENSE
 * file that was distributed with this source code.
 */

namespace Symfony\Bundle\SecurityBundle\Tests\Functional\Bundle\ResetPasswordBundle\Controller;

use Symfony\Component\HttpFoundation\RedirectResponse;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpFoundation\Response;
use Symfony\Component\HttpKernel\Exception\NotFoundHttpException;
use Symfony\Component\PasswordHasher\Hasher\UserPasswordHasherInterface;
use Symfony\Component\Security\Core\Exception\UserNotFoundException;
use Symfony\Component\Security\Core\ResetPassword\Exception\TooManyResetPasswordRequestsException;
use Symfony\Component\Security\Core\ResetPassword\ResetPasswordTokenManagerInterface;
use Symfony\Component\Security\Core\User\UserProviderInterface;

class ResetPasswordController
{
    /** @var string[] */
    public array $emails = [];

    public function __construct(
        private ResetPasswordTokenManagerInterface $tokenManager,
        private UserProviderInterface $userProvider,
        private UserPasswordHasherInterface $passwordHasher,
    ) {
    }

    public function request(Request $request): Response
    {
        try {
            $user = $this->userProvider->loadUserByIdentifier($request->request->getString('email'));
            $this->emails[] = '/reset-password/'.$this->tokenManager->createToken($user)->getToken();
        } catch (UserNotFoundException|TooManyResetPasswordRequestsException) {
        }

        return new Response('If this account exists, an email has been sent.');
    }

    public function invite(Request $request): Response
    {
        $this->tokenManager->createToken($this->userProvider->loadUserByIdentifier($request->request->getString('email')), 7 * 86400);

        return new Response('Invitation sent.');
    }

    public function reset(Request $request, ?string $token): Response
    {
        $session = $request->getSession();

        if (null !== $token) {
            $session->set('reset_password_token', $token);

            return new RedirectResponse('/reset-password');
        }

        $user = $this->tokenManager->validateToken($session->get('reset_password_token') ?? throw new NotFoundHttpException());

        if (!$request->isMethod('POST')) {
            return new Response('Choose a new password.');
        }

        $user->setPassword($this->passwordHasher->hashPassword($user, $request->request->getString('password')));
        $this->tokenManager->removeTokens($user);

        return new Response('Password changed.');
    }
}
