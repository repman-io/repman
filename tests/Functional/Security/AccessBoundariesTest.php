<?php

declare(strict_types=1);

namespace Buddy\Repman\Tests\Functional\Security;

use Buddy\Repman\Tests\Functional\FunctionalTestCase;
use Ramsey\Uuid\Uuid;
use Symfony\Component\HttpFoundation\Response;

final class AccessBoundariesTest extends FunctionalTestCase
{
    private string $organizationId;
    private string $packageId;

    protected function setUp(): void
    {
        parent::setUp();

        $this->organizationId = $this->fixtures->createOrganization('buddy', $this->fixtures->createUser('owner@buddy.works'));
        $this->fixtures->createToken($this->organizationId, 'secret-org-token');
        $this->packageId = Uuid::uuid4()->toString();
        $this->fixtures->createPackage($this->packageId, 'buddy', $this->organizationId);
        $this->fixtures->syncPackageWithData($this->packageId, 'buddy-works/repman', 'Test', '1.1.1', new \DateTimeImmutable());
    }

    /**
     * @dataProvider lookalikeRepoHostProvider
     */
    public function testRepositoryIsNotServedOnHostThatOnlyResemblesRepoHost(string $host): void
    {
        foreach (['/packages.json', '/p2/buddy-works/repman.json', '/dists/buddy-works/repman/1.1.1.0/ac7dcaf888af2324cd14200769362129c8dd8550.zip'] as $path) {
            $this->client->request('GET', $path, [], [], ['HTTP_HOST' => $host]);

            self::assertEquals(Response::HTTP_NOT_FOUND, $this->client->getResponse()->getStatusCode(), $host.$path);
        }
    }

    /**
     * @return array<string,string[]>
     */
    public function lookalikeRepoHostProvider(): array
    {
        return [
            'other organization separator' => ['buddy-repo.repman.wip'],
            'other domain separator' => ['buddy.repo-repman.wip'],
            'both separators' => ['buddyxrepoxrepman.wip'],
            'dot of the domain as any character' => ['buddy.repo.repmanxwip'],
        ];
    }

    public function testOrganizationTokenDoesNotOpenApiOnRepoHost(): void
    {
        $this->client->request('GET', '/api/organization/buddy/token', [], [], [
            'HTTP_HOST' => 'buddy.repo.repman.wip',
            'PHP_AUTH_USER' => 'token',
            'PHP_AUTH_PW' => 'secret-org-token',
        ]);

        self::assertContains($this->client->getResponse()->getStatusCode(), [Response::HTTP_UNAUTHORIZED, Response::HTTP_FORBIDDEN]);
        self::assertStringNotContainsString('secret-org-token', $this->lastResponseBody());
    }

    public function testAnonymousAccessDoesNotOpenApiOnRepoHost(): void
    {
        $this->fixtures->enableAnonymousUserAccess($this->organizationId);

        foreach (['token', 'package'] as $resource) {
            $this->client->request('GET', '/api/organization/buddy/'.$resource, [], [], ['HTTP_HOST' => 'buddy.repo.repman.wip']);

            self::assertContains($this->client->getResponse()->getStatusCode(), [Response::HTTP_UNAUTHORIZED, Response::HTTP_FORBIDDEN]);
            self::assertStringNotContainsString('secret-org-token', $this->lastResponseBody());
        }
    }

    public function testAnonymousAccessDoesNotMakeLoggedInUserMember(): void
    {
        $this->fixtures->enableAnonymousUserAccess($this->organizationId);
        $this->fixtures->createUser('outsider@evil.corp', 'secret');
        $this->loginUser('outsider@evil.corp', 'secret');

        // what anonymous access is for
        $this->client->request('GET', $this->urlTo('organization_packages', ['organization' => 'buddy']));
        self::assertTrue($this->client->getResponse()->isOk());

        foreach (['organization_tokens', 'organization_members'] as $route) {
            $this->client->request('GET', $this->urlTo($route, ['organization' => 'buddy']));

            self::assertEquals(Response::HTTP_FORBIDDEN, $this->client->getResponse()->getStatusCode(), $route);
        }

        $this->client->request('GET', $this->urlTo('organization_token_new', ['organization' => 'buddy']));
        self::assertEquals(Response::HTTP_FORBIDDEN, $this->client->getResponse()->getStatusCode());
    }

    public function testAnonymousAccessDoesNotOpenApiToOtherUsers(): void
    {
        $this->fixtures->enableAnonymousUserAccess($this->organizationId);
        $this->fixtures->createApiToken($this->fixtures->createUser('outsider@evil.corp'), 'outsider-api-token');

        $this->loginApiUser('outsider-api-token');
        $this->client->request('GET', $this->urlTo('api_tokens', ['organization' => 'buddy']));

        self::assertEquals(Response::HTTP_FORBIDDEN, $this->client->getResponse()->getStatusCode());
        self::assertStringNotContainsString('secret-org-token', $this->lastResponseBody());
    }

    public function testApiTokenOfDisabledUserIsRefused(): void
    {
        $userId = $this->fixtures->createUser('leaver@buddy.works');
        $this->fixtures->createOrganization('leavers', $userId);
        $this->fixtures->createApiToken($userId, 'leaver-api-token');
        $this->loginApiUser('leaver-api-token');

        $this->client->request('GET', $this->urlTo('api_tokens', ['organization' => 'leavers']));
        self::assertTrue($this->client->getResponse()->isOk());

        $this->fixtures->disableUser($userId);

        $this->client->request('GET', $this->urlTo('api_tokens', ['organization' => 'leavers']));
        self::assertContains($this->client->getResponse()->getStatusCode(), [Response::HTTP_UNAUTHORIZED, Response::HTTP_FORBIDDEN]);
    }
}
