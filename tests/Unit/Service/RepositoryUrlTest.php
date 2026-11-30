<?php

declare(strict_types=1);

namespace Buddy\Repman\Tests\Unit\Service;

use Buddy\Repman\Service\RepositoryUrl;
use PHPUnit\Framework\TestCase;

final class RepositoryUrlTest extends TestCase
{
    /**
     * @dataProvider remoteUrlProvider
     */
    public function testRemote(string $url): void
    {
        self::assertTrue(RepositoryUrl::isRemote($url));
    }

    /**
     * @return array<int,string[]>
     */
    public function remoteUrlProvider(): array
    {
        return [
            ['https://github.com/repman-io/repman'],
            ['http://git.internal.example/vendor/package.git'],
            ['HTTPS://github.com/repman-io/repman.git'],
            ['ssh://git@github.com/repman-io/repman.git'],
            ['git://github.com/repman-io/repman.git'],
            ['git@github.com:repman-io/repman.git'],
            ['svn://svn.example.com/project'],
            ['svn+ssh://svn.example.com/project'],
            ['https://pear.php.net'],
            ['gitserver.internal:team/lib.git'],
            ['git-alias:lib.git'],
            ['git@git_server:team/lib.git'],
            ['git_server:team/lib.git'],
            ['git@[2001:db8::10]:team/lib.git'],
            ['git@host.example:/srv/git/lib.git'],
            ['ftps://host.example/repo'],
            ['git+https://host.example/repo.git'],
        ];
    }

    /**
     * @dataProvider hostProvider
     */
    public function testHost(?string $expected, string $url): void
    {
        self::assertSame($expected, RepositoryUrl::host($url));
    }

    /**
     * @return array<int,array{0:string|null,1:string}>
     */
    public function hostProvider(): array
    {
        return [
            ['github.com', 'https://github.com/repman-io/repman'],
            ['169.254.169.254', 'http://169.254.169.254/latest/meta-data/'],
            ['localhost', 'http://user:pass@localhost:9200/'],
            ['::1', 'ssh://git@[::1]:2222/team/lib.git'],
            ['github.com', 'git@github.com:repman-io/repman.git'],
            ['git_server', 'git_server:team/lib.git'],
            ['2001:db8::10', 'git@[2001:db8::10]:team/lib.git'],
            [null, '/app/var/repo'],
            [null, 'file:///app/var/repo'],
        ];
    }

    /**
     * @dataProvider localUrlProvider
     */
    public function testNotRemote(string $url): void
    {
        self::assertFalse(RepositoryUrl::isRemote($url));
    }

    /**
     * @return array<int,string[]>
     */
    public function localUrlProvider(): array
    {
        return [
            ['/app/var/repo/victim'],
            ['../../var/repo/victim'],
            ['var/repo'],
            ['file:///app/var/repo/victim'],
            ['FILE:///app/var/repo/victim'],
            ['C:\\repos\\package'],
            ['C:/repos/package'],
            ['file:/app/var/repo'],
            ['FILE:/app/var/repo'],
            ['php://filter/resource=x'],
            ['ext::sh'],
            ['-oProxyCommand=id:x'],
            ['ext::sh -c id'],
            ['--upload-pack=id'],
            ['https://-oProxyCommand=id/x'],
            ['https://'],
            ["https://github.com/a/b\n/etc/passwd"],
            ['php://filter/resource=/etc/passwd'],
            [''],
        ];
    }
}
