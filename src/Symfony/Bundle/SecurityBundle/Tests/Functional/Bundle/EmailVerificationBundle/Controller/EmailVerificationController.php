<?php

/*
 * This file is part of the Symfony package.
 *
 * (c) Fabien Potencier <fabien@symfony.com>
 *
 * For the full copyright and license information, please view the LICENSE
 * file that was distributed with this source code.
 */

namespace Symfony\Bundle\SecurityBundle\Tests\Functional\Bundle\EmailVerificationBundle\Controller;

use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpFoundation\Response;
use Symfony\Component\Security\Core\EmailVerification\EmailVerificationTokenManagerInterface;
use Symfony\Component\Security\Core\User\InMemoryUser;
use Symfony\Component\Security\Core\User\UserInterface;

class EmailVerificationController
{
    /** @var string[] */
    public array $emails = [];
    public ?string $email = 'old@example.com';
    private ?string $newEmail = null;
    private UserInterface $user;

    public function __construct(
        private EmailVerificationTokenManagerInterface $tokenManager,
    ) {
        $this->user = new InMemoryUser('jane', 'password-hash');
    }

    public function change(Request $request): Response
    {
        $this->newEmail = $request->request->getString('email');
        $this->emails[] = '/verify-email/'.$this->tokenManager->createToken($this->user, $this->newEmail)->getToken();

        return new Response('An email has been sent.');
    }

    public function verify(string $token): Response
    {
        $this->tokenManager->validateToken($token, $this->user, $this->newEmail);

        $this->email = $this->newEmail;
        $this->newEmail = null;

        return new Response('Email verified.');
    }
}
