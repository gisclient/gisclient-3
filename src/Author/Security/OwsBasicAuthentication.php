<?php

namespace GisClient\Author\Security;

use GisClient\Author\Security\Guard\BasicAuthAuthenticator;
use GisClient\Author\Security\Token\InMemoryTokenStorage;
use GisClient\Author\Security\User\UserProviderInterface;
use Symfony\Component\HttpFoundation\Request;

/** Explicit OWS Basic credentials belong to this request, never to the browser session. */
class OwsBasicAuthentication
{
    public static function isRequested(Request $request): bool
    {
        return $request->server->has('PHP_AUTH_USER')
            || preg_match('/^Basic(?:\s|$)/i', (string) $request->headers->get('Authorization')) === 1;
    }

    public static function authenticate(Request $request, UserProviderInterface $provider): AuthenticationHandler
    {
        $storage = new InMemoryTokenStorage();
        $handler = new AuthenticationHandler($storage, $provider, new BasicAuthAuthenticator());
        $handler->login($request);
        if (!$handler->isAuthenticated()) {
            throw new \RuntimeException('Invalid Basic credentials.');
        }
        // Install the same request-only token before the map factory resolves SETROLE.
        return \GCApp::getAuthenticationHandler($provider, new BasicAuthAuthenticator(), true, $storage);
    }
}
