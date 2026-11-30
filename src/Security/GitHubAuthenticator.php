<?php

declare(strict_types=1);

namespace Buddy\Repman\Security;

use Buddy\Repman\Service\Integration\GitHubApi;
use Buddy\Repman\Service\Integration\PrimaryEmailNotFound;
use Github\Exception\ExceptionInterface;
use KnpU\OAuth2ClientBundle\Client\ClientRegistry;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\Routing\RouterInterface;
use Symfony\Component\Security\Core\Exception\CustomUserMessageAuthenticationException;
use Symfony\Component\Security\Core\User\UserInterface;
use Symfony\Component\Security\Http\Authenticator\Passport\Badge\UserBadge;
use Symfony\Component\Security\Http\Authenticator\Passport\PassportInterface;
use Symfony\Component\Security\Http\Authenticator\Passport\SelfValidatingPassport;

final class GitHubAuthenticator extends OAuthAuthenticator
{
    private GitHubApi $gitHubApi;

    public function __construct(ClientRegistry $clientRegistry, GitHubApi $gitHubApi, RouterInterface $router, UserProvider $userProvider)
    {
        $this->clientRegistry = $clientRegistry;
        $this->gitHubApi = $gitHubApi;
        $this->userProvider = $userProvider;
        $this->router = $router;
    }

    public function supports(Request $request): bool
    {
        return $request->attributes->get('_route') === 'login_github_check';
    }

    public function authenticate(Request $request): PassportInterface
    {
        try {
            $email = $this->gitHubApi->primaryEmail($this->fetchAccessToken(
                $this->clientRegistry->getClient('github'),
                $request->attributes->get('_route')
            )->getToken());
        } catch (ExceptionInterface|PrimaryEmailNotFound $exception) {
            throw new CustomUserMessageAuthenticationException($exception->getMessage());
        }

        $user = $this->loadUser($email);

        return new SelfValidatingPassport(new UserBadge($email, function () use ($user): UserInterface {
            return $user;
        }));
    }
}
