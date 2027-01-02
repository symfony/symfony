<?php

/*
 * This file is part of the Symfony package.
 *
 * (c) Fabien Potencier <fabien@symfony.com>
 *
 * For the full copyright and license information, please view the LICENSE
 * file that was distributed with this source code.
 */

namespace Symfony\Component\Security\Http\Firewall;

use Psr\Log\LoggerInterface;
use Symfony\Component\EventDispatcher\EventDispatcherInterface;
use Symfony\Component\ExpressionLanguage\Expression;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpFoundation\Response;
use Symfony\Component\HttpKernel\Event\ExceptionEvent;
use Symfony\Component\HttpKernel\Exception\AccessDeniedHttpException;
use Symfony\Component\HttpKernel\Exception\HttpException;
use Symfony\Component\HttpKernel\HttpKernelInterface;
use Symfony\Component\HttpKernel\KernelEvents;
use Symfony\Component\Security\Core\Authentication\AuthenticationTrustResolverInterface;
use Symfony\Component\Security\Core\Authentication\Token\Storage\TokenStorageInterface;
use Symfony\Component\Security\Core\Authentication\Token\SwitchUserToken;
use Symfony\Component\Security\Core\Authorization\Voter\VoterInterface;
use Symfony\Component\Security\Core\Exception\AccessDeniedException;
use Symfony\Component\Security\Core\Exception\AccountStatusException;
use Symfony\Component\Security\Core\Exception\AuthenticationException;
use Symfony\Component\Security\Core\Exception\InsufficientAuthenticationException;
use Symfony\Component\Security\Core\Exception\LazyResponseException;
use Symfony\Component\Security\Core\Exception\LogoutException;
use Symfony\Component\Security\Http\Authorization\AccessDeniedHandlerInterface;
use Symfony\Component\Security\Http\EntryPoint\AuthenticationEntryPointInterface;
use Symfony\Component\Security\Http\EntryPoint\Exception\NotAnEntryPointException;
use Symfony\Component\Security\Http\EntryPoint\FallbackAuthenticationEntryPointInterface;
use Symfony\Component\Security\Http\EntryPoint\ReAuthenticationEntryPointInterface;
use Symfony\Component\Security\Http\HttpUtils;
use Symfony\Component\Security\Http\SecurityRequestAttributes;
use Symfony\Component\Security\Http\Util\TargetPathTrait;

/**
 * ExceptionListener catches authentication exception and converts them to
 * Response instances.
 *
 * @author Fabien Potencier <fabien@symfony.com>
 *
 * @final
 */
class ExceptionListener
{
    use TargetPathTrait;

    public function __construct(
        private TokenStorageInterface $tokenStorage,
        private AuthenticationTrustResolverInterface $authenticationTrustResolver,
        private HttpUtils $httpUtils,
        private string $firewallName,
        private ?AuthenticationEntryPointInterface $authenticationEntryPoint = null,
        private ?string $errorPage = null,
        private ?AccessDeniedHandlerInterface $accessDeniedHandler = null,
        private ?LoggerInterface $logger = null,
        private bool $stateless = false,
        private ?ReAuthenticationEntryPointInterface $reAuthenticationEntryPoint = null,
    ) {
    }

    /**
     * Registers a onKernelException listener to take care of security exceptions.
     *
     * @deprecated since Symfony 8.2, register "onKernelException()" on the "kernel.exception" event instead
     */
    public function register(EventDispatcherInterface $dispatcher): void
    {
        trigger_deprecation('symfony/security-http', '8.2', 'The "%s()" method is deprecated and will be removed in 9.0, register "onKernelException()" on the "kernel.exception" event instead.', __METHOD__);

        $dispatcher->addListener(KernelEvents::EXCEPTION, $this->onKernelException(...), 1);
    }

    /**
     * Unregisters the dispatcher.
     *
     * @deprecated since Symfony 8.2, register "onKernelException()" on the "kernel.exception" event instead
     */
    public function unregister(EventDispatcherInterface $dispatcher): void
    {
        trigger_deprecation('symfony/security-http', '8.2', 'The "%s()" method is deprecated and will be removed in 9.0, register "onKernelException()" on the "kernel.exception" event instead.', __METHOD__);

        $dispatcher->removeListener(KernelEvents::EXCEPTION, $this->onKernelException(...));
    }

    /**
     * Handles security related exceptions.
     */
    public function onKernelException(ExceptionEvent $event): void
    {
        $exception = $event->getThrowable();
        do {
            if ($exception instanceof AuthenticationException) {
                $this->handleAuthenticationException($event, $exception);

                return;
            }

            if ($exception instanceof AccessDeniedException) {
                $this->handleAccessDeniedException($event, $exception);

                return;
            }

            if ($exception instanceof LazyResponseException) {
                $event->setResponse($this->makePrivate($exception->getResponse()));

                return;
            }

            if ($exception instanceof LogoutException) {
                $this->handleLogoutException($event, $exception);

                return;
            }
        } while (null !== $exception = $exception->getPrevious());
    }

    private function handleAuthenticationException(ExceptionEvent $event, AuthenticationException $exception): void
    {
        $this->logger?->info('An AuthenticationException was thrown; redirecting to authentication entry point.', ['exception' => $exception]);

        try {
            $event->setResponse($this->makePrivate($this->startAuthentication($event->getRequest(), $exception)));
            $event->allowCustomResponseCode();
        } catch (\Exception $e) {
            $event->setThrowable($e);
        }
    }

    private function handleAccessDeniedException(ExceptionEvent $event, AccessDeniedException $exception): void
    {
        $event->setThrowable(new AccessDeniedHttpException($exception->getMessage(), $exception));

        $token = $this->tokenStorage->getToken();
        $isFullFledged = $this->authenticationTrustResolver->isFullFledged($token);

        // a firewall entry point that already knows how to force a fresh proof is used
        // without any configuration; one that only starts an ordinary login cannot be,
        // which is exactly what implementing the interface asserts
        $reAuthenticationEntryPoint = $this->reAuthenticationEntryPoint
            ?? ($this->authenticationEntryPoint instanceof ReAuthenticationEntryPointInterface ? $this->authenticationEntryPoint : null);

        // a remembered user is known too, so a re-authentication is enough when a vote asks for one
        // an impersonator cannot prove the credentials of the impersonated user, and logging in again ends the impersonation
        if (null !== $token && !$token instanceof SwitchUserToken && ($isFullFledged || $this->authenticationTrustResolver->isRememberMe($token)) && null !== $reAuthenticationEntryPoint && null !== $attribute = self::getReAuthenticationAttribute($exception)) {
            $this->logger?->debug('Starting a re-authentication for "{attribute}".', ['attribute' => $attribute, 'entry_point' => $reAuthenticationEntryPoint]);

            if (!$this->stateless) {
                $this->setTargetPath($event->getRequest());
            }

            $event->getRequest()->attributes->set(SecurityRequestAttributes::RE_AUTHENTICATION_ATTRIBUTE, $attribute);

            try {
                $event->setResponse($this->makePrivate($reAuthenticationEntryPoint->startReAuthentication($event->getRequest(), $token)));
            } catch (\Exception $e) {
                $event->setThrowable($e);
            }

            return;
        }

        if (!$isFullFledged) {
            $this->logger?->debug('Access denied, the user is not fully authenticated; redirecting to authentication entry point.', ['exception' => $exception]);

            try {
                $insufficientAuthenticationException = new InsufficientAuthenticationException('Full authentication is required to access this resource.', 0, $exception);
                if (null !== $token) {
                    $insufficientAuthenticationException->setToken($token);
                }

                $event->setResponse($this->makePrivate($this->startAuthentication($event->getRequest(), $insufficientAuthenticationException)));
            } catch (\Exception $e) {
                $event->setThrowable($e);
            }

            return;
        }

        $this->logger?->debug('Access denied, the user is neither anonymous, nor remember-me, nor asked to re-authenticate.', ['exception' => $exception]);

        try {
            if (null !== $this->accessDeniedHandler) {
                $response = $this->accessDeniedHandler->handle($event->getRequest(), $exception);

                if ($response instanceof Response) {
                    $event->setResponse($this->makePrivate($response));
                }
            } elseif (null !== $this->errorPage) {
                $subRequest = $this->httpUtils->createRequest($event->getRequest(), $this->errorPage);
                $subRequest->attributes->set(SecurityRequestAttributes::ACCESS_DENIED_ERROR, $exception);

                $event->setResponse($this->makePrivate($event->getKernel()->handle($subRequest, HttpKernelInterface::SUB_REQUEST, true)));
                $event->allowCustomResponseCode();
            }
        } catch (\Exception $e) {
            $this->logger?->error('An exception was thrown when handling an AccessDeniedException.', ['exception' => $e]);

            $event->setThrowable(new \RuntimeException('Exception thrown when handling an exception.', 0, $e));
        }
    }

    private function handleLogoutException(ExceptionEvent $event, LogoutException $exception): void
    {
        $event->setThrowable(new AccessDeniedHttpException($exception->getMessage(), $exception));

        $this->logger?->info('A LogoutException was thrown; wrapping with AccessDeniedHttpException', ['exception' => $exception]);
    }

    private function startAuthentication(Request $request, AuthenticationException $authException): Response
    {
        if (null === $this->authenticationEntryPoint) {
            $this->throwUnauthorizedException($authException);
        }

        $this->logger?->debug('Calling Authentication entry point.', ['entry_point' => $this->authenticationEntryPoint]);

        // an entry point that only stands in has no authentication to start, so there is
        // nothing for the user to come back to and no reason to start a session for it
        if (!$this->stateless && !$this->authenticationEntryPoint instanceof FallbackAuthenticationEntryPointInterface) {
            $this->setTargetPath($request);
        }

        if ($authException instanceof AccountStatusException) {
            // remove the security token to prevent infinite redirect loops
            $this->tokenStorage->setToken(null);

            $this->logger?->info('The security token was removed due to an AccountStatusException.', ['exception' => $authException]);
        }

        try {
            $response = $this->authenticationEntryPoint->start($request, $authException);
        } catch (NotAnEntryPointException) {
            $this->throwUnauthorizedException($authException);
        }

        return $response;
    }

    protected function setTargetPath(Request $request): void
    {
        // session isn't required when using HTTP basic authentication mechanism for example
        if ($request->hasSession() && $request->isMethodSafe() && !$request->isXmlHttpRequest() && 'no-cors' !== $request->headers->get('Sec-Fetch-Mode')) {
            $this->saveTargetPath($request->getSession(), $this->firewallName, $request->getUri());
        }
    }

    /**
     * Returns the attribute a voter that denied the single denied attribute requested a re-authentication for.
     *
     * Several attributes are left alone, as deciding them at once is deprecated since Symfony 8.2.
     * The votes of the checks a voter makes on other attributes land in the same decision, so the request has to name the denied attribute for the denial to be told apart from them.
     * An expression or a closure decides its checks apart, so the request of its voter names the check a re-authentication could grant.
     */
    private static function getReAuthenticationAttribute(AccessDeniedException $exception): ?string
    {
        $attributes = $exception->getAttributes();

        if (1 !== \count($attributes)) {
            return null;
        }

        $checksApart = $attributes[0] instanceof Expression || $attributes[0] instanceof \Closure;

        foreach ($exception->getAccessDecision()?->votes ?? [] as $vote) {
            if (VoterInterface::ACCESS_DENIED === $vote->result && null !== $vote->reAuthenticationAttribute && ($checksApart || $attributes[0] === $vote->reAuthenticationAttribute)) {
                return $vote->reAuthenticationAttribute;
            }
        }

        return null;
    }

    private function throwUnauthorizedException(AuthenticationException $authException): never
    {
        $this->logger?->notice(\sprintf('No Authentication entry point configured, returning a %s HTTP response. Configure "entry_point" on the firewall "%s" if you want to modify the response.', Response::HTTP_UNAUTHORIZED, $this->firewallName));

        throw new HttpException(Response::HTTP_UNAUTHORIZED, $authException->getMessage(), $authException, [], $authException->getCode());
    }

    private function makePrivate(Response $response): Response
    {
        // Set the computed header explicitly, so that nothing makes the response public after the listener
        $response->headers->set('Cache-Control', $response->headers->get('Cache-Control', 'private'));

        return $response->setPrivate();
    }
}
