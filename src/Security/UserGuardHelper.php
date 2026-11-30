<?php

declare(strict_types=1);

namespace Buddy\Repman\Security;

use Buddy\Repman\Security\Model\User;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\Security\Core\Authentication\Token\Storage\TokenStorageInterface;
use Symfony\Component\Security\Core\User\UserInterface;
use Symfony\Component\Security\Http\Authenticator\Passport\Badge\UserBadge;
use Symfony\Component\Security\Http\Authenticator\Passport\SelfValidatingPassport;

final class UserGuardHelper
{
    public const EMAIL_NOT_CONFIRMED = 'An account with this e-mail address already exists, but the address has never been confirmed. Log in with its password and confirm the address, or reset the password first.';

    private UserProvider $userProvider;
    private LoginFormAuthenticator $authenticator;
    private TokenStorageInterface $tokenStorage;

    public function __construct(UserProvider $userProvider, LoginFormAuthenticator $authenticator, TokenStorageInterface $tokenStorage)
    {
        $this->userProvider = $userProvider;
        $this->authenticator = $authenticator;
        $this->tokenStorage = $tokenStorage;
    }

    public function userExists(string $email): bool
    {
        return $this->userProvider->emailExist($email);
    }

    public function isEmailConfirmed(string $email): bool
    {
        $user = $this->userProvider->loadUserByIdentifier($email);

        return $user instanceof User && $user->isEmailConfirmed();
    }

    /**
     * GitLab reports the primary address of an account also before its owner has
     * confirmed it (self-hosted instances may not require confirmation at all).
     *
     * @param mixed[] $gitLabUser
     */
    public static function isGitLabEmailConfirmed(array $gitLabUser): bool
    {
        return !array_key_exists('confirmed_at', $gitLabUser) || $gitLabUser['confirmed_at'] !== null;
    }

    public function authenticateUser(string $email, Request $request): void
    {
        $token = $this->authenticator->createToken(new SelfValidatingPassport(new UserBadge($email, function (string $email): UserInterface {
            return $this->userProvider->loadUserByIdentifier($email);
        })), 'main');
        $this->tokenStorage->setToken($token);
        $request->getSession()->set('_security_main', serialize($token));
    }
}
