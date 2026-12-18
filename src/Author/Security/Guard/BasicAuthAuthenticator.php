<?php

namespace GisClient\Author\Security\Guard;

use GisClient\Author\Security\Token\PostAuthenticationToken;
use GisClient\Author\Security\Token\TokenInterface;
use GisClient\Author\Security\Token\UsernamePasswordToken;
use GisClient\Author\Security\User\UserInterface;
use GisClient\Author\Security\User\UserProviderInterface;
use Symfony\Component\HttpFoundation\Request;

class BasicAuthAuthenticator implements GuardAuthenticatorInterface
{
    public function getToken(Request $request)
    {
        // Symfony also decodes Authorization when FastCGI did not populate PHP_AUTH_*.
        $username = $request->getUser();
        $password = $request->getPassword();
        if (!empty($username) && !empty($password)) {
            $token = new UsernamePasswordToken($username, md5($password));
            
            return $token;
        }
        
        return null;
    }
    
    public function getUser(TokenInterface $token, UserProviderInterface $userProvider)
    {
        return $userProvider->loadUserByUsername($token->getUsername());
    }
    
    public function checkCredentials(TokenInterface $token, UserInterface $user)
    {
        return $user->getPassword() === $token->getCredentials();
    }
    
    public function createAuthenticatedToken(UserInterface $user)
    {
        return new PostAuthenticationToken($user);
    }
}
