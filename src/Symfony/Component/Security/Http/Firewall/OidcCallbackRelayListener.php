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

use Symfony\Component\HttpFoundation\Cookie;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpFoundation\Response;
use Symfony\Component\HttpKernel\Event\RequestEvent;
use Symfony\Component\Security\Http\Attribute\FirewallListenerOrder;
use Symfony\Component\Security\Http\HttpUtils;

/**
 * Posts an OIDC authorization response again from the site of the application when it arrived without the session cookie.
 *
 * A provider on another site posts a "form_post" response cross-site, which carries no "SameSite=Lax" cookie, so the login attempt kept in the session is out of reach.
 * The page answered here posts the same response from the application, and the browser sends the cookie with it; posted again without a session, the response fails at the authenticator.
 * Nothing is relayed when the session cookie is "SameSite=Strict", since the page would let any site have it sent with a POST.
 *
 * @author Florent Morselli <florent.morselli@spomky-labs.com>
 */
#[FirewallListenerOrder(before: AuthenticatorManagerListener::class)]
final class OidcCallbackRelayListener extends AbstractListener
{
    private const RELAYED_PARAMETER = '_oidc_relayed';

    /**
     * The parameters OidcLoginAuthenticator reads from a posted authorization response.
     */
    private const RESPONSE_PARAMETERS = ['state', 'code', 'iss', 'error', 'error_description'];

    private const SCRIPT = 'document.forms[0].submit()';

    public function __construct(
        private readonly HttpUtils $httpUtils,
        private readonly string $checkPath,
        private readonly ?string $sessionCookieSameSite = null,
    ) {
    }

    public function supports(Request $request): bool
    {
        return $request->isMethod('POST')
            && $request->hasSession()
            && !$request->hasPreviousSession()
            && !$request->request->has(self::RELAYED_PARAMETER)
            && Cookie::SAMESITE_STRICT !== strtolower($this->sessionCookieSameSite ?? '')
            && $this->httpUtils->checkRequestPath($request, $this->checkPath);
    }

    public function authenticate(RequestEvent $event): void
    {
        $request = $event->getRequest();
        $parameters = $request->request->all();

        $fields = '';
        foreach (self::RESPONSE_PARAMETERS as $name) {
            if (\is_string($parameters[$name] ?? null)) {
                $fields .= \sprintf('<input type="hidden" name="%s" value="%s">', $name, self::escape($parameters[$name]));
            }
        }

        $event->setResponse(new Response(
            \sprintf(
                '<!DOCTYPE html><html><head><meta charset="UTF-8"><meta name="referrer" content="no-referrer"><title>Logging in</title></head><body><form method="post" action="%s">%s<input type="hidden" name="%s" value="1"><button type="submit">Continue</button></form><script>%s</script></body></html>',
                self::escape($request->getBaseUrl().$request->getPathInfo()),
                $fields,
                self::RELAYED_PARAMETER,
                self::SCRIPT,
            ),
            200,
            [
                'Content-Type' => 'text/html; charset=UTF-8',
                'Cache-Control' => 'no-store',
                'Referrer-Policy' => 'no-referrer',
                'Content-Security-Policy' => \sprintf("default-src 'none'; script-src 'sha256-%s'; frame-ancestors 'none'", base64_encode(hash('sha256', self::SCRIPT, true))),
            ],
        ));
    }

    private static function escape(string $value): string
    {
        return htmlspecialchars($value, \ENT_QUOTES | \ENT_SUBSTITUTE, 'UTF-8');
    }
}
