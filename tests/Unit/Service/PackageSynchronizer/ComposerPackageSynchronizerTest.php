<?php

declare(strict_types=1);

namespace Buddy\Repman\Tests\Unit\Service\PackageSynchronizer;

use Buddy\Repman\Entity\Organization\Package\Link;
use Buddy\Repman\Entity\Organization\Package\Metadata;
use Buddy\Repman\Entity\Organization\Package\Version;
use Buddy\Repman\Repository\PackageRepository;
use Buddy\Repman\Service\Dist\Storage;
use Buddy\Repman\Service\Downloader\InternalHosts;
use Buddy\Repman\Service\Organization\PackageManager;
use Buddy\Repman\Service\PackageNormalizer;
use Buddy\Repman\Service\PackageSynchronizer\ComposerPackageSynchronizer;
use Buddy\Repman\Service\User\UserOAuthTokenRefresher;
use Buddy\Repman\Tests\Doubles\FakeDownloader;
use Buddy\Repman\Tests\MotherObject\PackageMother;
use League\Flysystem\Adapter\Local;
use League\Flysystem\Filesystem;
use PHPUnit\Framework\MockObject\MockObject;
use PHPUnit\Framework\TestCase;
use Symfony\Component\Filesystem\Filesystem as SymfonyFilesystem;
use Symfony\Component\Process\Process;

final class ComposerPackageSynchronizerTest extends TestCase
{
    private ComposerPackageSynchronizer $synchronizer;
    /** @var PackageRepository|MockObject */
    private $repoMock;
    private string $baseDir;
    private string $resourcesDir;
    private FakeDownloader $downloader;
    /** @var string[] */
    private array $gitRepositories = [];

    protected function setUp(): void
    {
        $this->baseDir = sys_get_temp_dir().'/repman';
        $repoFilesystem = new Filesystem(new Local($this->baseDir));
        $this->downloader = new FakeDownloader();
        $distStorage = new Storage($this->downloader, $repoFilesystem);
        $this->synchronizer = new ComposerPackageSynchronizer(
            new PackageManager($distStorage, $repoFilesystem),
            new PackageNormalizer(),
            $this->repoMock = $this->createMock(PackageRepository::class),
            $distStorage,
            $this->createMock(UserOAuthTokenRefresher::class),
            'gitlab.com',
            ['git', 'github', 'gitlab', 'bitbucket', 'artifact', 'path'],
            new InternalHosts()
        );
        $this->resourcesDir = dirname(__DIR__, 3).'/Resources/';
    }

    protected function tearDown(): void
    {
        (new SymfonyFilesystem())->remove(array_merge($this->gitRepositories, [
            $this->baseDir.'/buddy/dist/evil',
            $this->baseDir.'/buddy/dist/acme',
            $this->baseDir.'/buddy/p/evil',
            $this->baseDir.'/buddy/p/acme',
            $this->baseDir.'/victim',
        ]));
        $this->gitRepositories = [];
    }

    public function testSynchronizePackageFromLocalPath(): void
    {
        $path = $this->baseDir.'/buddy/p/repman-io/repman.json';
        @unlink($path);

        $basePath = dirname(__DIR__, 4);
        $this->downloader->addContent($basePath, 'foobar');

        $package = PackageMother::withOrganization('path', $basePath, 'buddy');
        $this->synchronizer->synchronize($package);

        self::assertFileExists($path);

        $json = unserialize((string) file_get_contents($path));
        self::assertTrue($json['packages']['repman-io/repman'] !== []);
        @unlink($path);

        self::assertCount(1, $package->versions());
    }

    public function testSynchronizeError(): void
    {
        $this->synchronizer->synchronize($package = PackageMother::withOrganization('artifact', '/non/exist/path', 'buddy'));

        self::assertMatchesRegularExpression('/Error: RecursiveDirectoryIterator::__construct\(\/non\/exist\/path\): (F|f)ailed to open (dir|directory): No such file or directory/', $this->getProperty($package, 'lastSyncError'));
    }

    public function testSynchronizePackageFromArtifacts(): void
    {
        $path = $this->baseDir.'/buddy/p/buddy-works/alpha.json';
        @unlink($path);

        $this->downloader->addContent($this->resourcesDir.'artifacts', 'foobar');
        $package = PackageMother::withOrganization('artifact', $this->resourcesDir.'artifacts', 'buddy');
        $this->synchronizer->synchronize($package);

        self::assertFileExists($path);

        $json = unserialize((string) file_get_contents($path));
        self::assertCount(4, $json['packages']['buddy-works/alpha']);
        @unlink($path);

        self::assertCount(4, $package->versions());
        $versionStrings = array_map(function (Version $version): string {
            return $version->version();
        }, $package->versions()->toArray());
        sort($versionStrings, SORT_NATURAL);
        self::assertEquals(['1.0.0', '1.1.0', '1.1.1', '1.2.0'], $versionStrings);

        /** @var Link[] $links */
        $links = $package->links()->toArray();
        self::assertCount(6, $links);

        $linkStrings = array_map(
            fn (Link $link): string => $link->type().'-'.$link->target().'-'.$link->constraint(),
            $links
        );

        self::assertContains('requires-php-^7.4.1', $linkStrings);
        self::assertContains('devRequires-buddy-works/dev-^1.0', $linkStrings);
        self::assertContains('provides-buddy-works/provide-^1.0', $linkStrings);
        self::assertContains('replaces-buddy-works/replace-^1.0', $linkStrings);
        self::assertContains('conflicts-buddy-works/conflict-^1.0', $linkStrings);
        self::assertContains('suggests-buddy-works/suggests-You really should', $linkStrings);

        $referencestrings = array_map(function (Version $version): string {
            return $version->reference();
        }, $package->versions()->toArray());
        self::assertEquals(['', '', '', ''], $referencestrings);
    }

    public function testWithMostRecentUnstable(): void
    {
        $this->downloader->addContent($this->resourcesDir.'artifacts-mixed-sorting', 'foobar');
        $package = PackageMother::withOrganization('artifact', $this->resourcesDir.'artifacts-mixed-sorting', 'buddy');
        $this->synchronizer->synchronize($package);

        self::assertEquals('v1.0.0', $this->getProperty($package, 'latestReleasedVersion'));
    }

    public function testSynchronizePackageThatAlreadyExists(): void
    {
        $path = $this->baseDir.'/buddy/p/buddy-works/alpha.json';
        @unlink($path);
        $this->repoMock->method('packageExist')->willReturn(true);

        $this->synchronizer->synchronize(PackageMother::withOrganization('artifact', $this->resourcesDir.'artifacts', 'buddy'));

        self::assertFileDoesNotExist($path);
    }

    public function testSynchronizePackageWithGitLabToken(): void
    {
        $path = $this->baseDir.'/buddy/p/repman-io/repman.json';
        @unlink($path);

        $package = PackageMother::withOrganizationAndToken('gitlab', $this->resourcesDir.'artifacts', 'buddy');
        $this->synchronizer->synchronize($package);

        self::assertTrue($package->isSynchronizedSuccessfully(), (string) $this->getProperty($package, 'lastSyncError'));
        self::assertFileExists($path);

        $json = unserialize((string) file_get_contents($path));
        self::assertTrue($json['packages']['repman-io/repman'] !== []);
        @unlink($path);
    }

    public function testSynchronizePackageWithGitHubToken(): void
    {
        $path = $this->baseDir.'/buddy/p/repman-io/repman.json';
        @unlink($path);

        $package = PackageMother::withOrganizationAndToken('github', $this->resourcesDir.'artifacts', 'buddy');
        $this->synchronizer->synchronize($package);

        self::assertTrue($package->isSynchronizedSuccessfully(), (string) $this->getProperty($package, 'lastSyncError'));
        self::assertFileExists($path);

        $json = unserialize((string) file_get_contents($path));
        self::assertTrue($json['packages']['repman-io/repman'] !== []);
        @unlink($path);
    }

    public function testSynchronizePackageWithBitbucketToken(): void
    {
        $path = $this->baseDir.'/buddy/p/repman-io/repman.json';
        @unlink($path);

        $package = PackageMother::withOrganizationAndToken('bitbucket', $this->resourcesDir.'artifacts', 'buddy');
        $this->synchronizer->synchronize($package);

        self::assertTrue($package->isSynchronizedSuccessfully(), (string) $this->getProperty($package, 'lastSyncError'));
        self::assertFileExists($path);

        $json = unserialize((string) file_get_contents($path));
        self::assertTrue($json['packages']['repman-io/repman'] !== []);
        @unlink($path);
    }

    public function testSynchronizePackageWithInvalidName(): void
    {
        $package = PackageMother::withOrganization('path', $this->resourcesDir.'path/invalid-name', 'buddy');

        $this->synchronizer->synchronize($package);

        self::assertEquals('Error: Package name ../other/package is invalid', $this->getProperty($package, 'lastSyncError'));
    }

    public function testSynchronizePackageWithInvalidPath(): void
    {
        $package = PackageMother::withOrganization('path', $this->resourcesDir, 'buddy');

        $this->synchronizer->synchronize($package);

        self::assertEquals('Error: Package not found', $this->getProperty($package, 'lastSyncError'));
    }

    public function testSynchronizePackageWithNoStableRelease(): void
    {
        // prepare package in path without git
        $resPath = $this->resourcesDir.'path/unstable/composer.json';
        $tmpPath = sys_get_temp_dir().'/repman/path/unstable/composer.json';
        if (!is_dir(dirname($tmpPath))) {
            mkdir(dirname($tmpPath), 0777, true);
        }
        copy($resPath, $tmpPath);

        $package = PackageMother::withOrganization('path', dirname($tmpPath), 'buddy');

        /* @phpstan-ignore-next-line */
        $this->downloader->addContent(dirname($tmpPath), file_get_contents($tmpPath));
        $this->synchronizer->synchronize($package);

        self::assertEquals('no stable release', $this->getProperty($package, 'latestReleasedVersion'));
        @unlink($this->baseDir.'/buddy/p/some/package.json');
        @unlink($tmpPath);
    }

    public function testSynchronizePackageWithLimitedNumberOfVersions(): void
    {
        $path = $this->baseDir.'/buddy/p/buddy-works/alpha.json';
        @unlink($path);

        $limit = 2;

        $package = PackageMother::withOrganization('artifact', $this->resourcesDir.'artifacts', 'buddy', $limit);
        $this->synchronizer->synchronize($package);

        self::assertFileExists($path);

        $json = unserialize((string) file_get_contents($path));
        self::assertCount(4, $json['packages']['buddy-works/alpha']);
        @unlink($path);

        self::assertCount($limit, $package->versions());
        $versionStrings = array_map(function (Version $version): string {
            return $version->version();
        }, $package->versions()->toArray());
        sort($versionStrings, SORT_NATURAL);
        self::assertEquals(['1.1.1', '1.2.0'], $versionStrings);
    }

    public function testSynchronizePackageAbandonedWithReplacementPackage(): void
    {
        // prepare package in path without git
        $resPath = $this->resourcesDir.'path/abandoned-replacement-package/composer.json';
        $tmpPath = sys_get_temp_dir().'/repman/path/abandoned-replacement-package/composer.json';
        if (!is_dir(dirname($tmpPath))) {
            mkdir(dirname($tmpPath), 0777, true);
        }
        copy($resPath, $tmpPath);

        $package = PackageMother::withOrganization('path', dirname($tmpPath), 'buddy');

        /* @phpstan-ignore-next-line */
        $this->downloader->addContent(dirname($tmpPath), file_get_contents($tmpPath));
        $this->synchronizer->synchronize($package);

        self::assertEquals('foo/bar', $this->getProperty($package, 'replacementPackage'));
        @unlink($this->baseDir.'/buddy/p/some/package.json');
        @unlink($tmpPath);
    }

    public function testSynchronizePackageAbandonedWithoutReplacementPackage(): void
    {
        // prepare package in path without git
        $resPath = $this->resourcesDir.'path/abandoned-without-replacement-package/composer.json';
        $tmpPath = sys_get_temp_dir().'/repman/path/abandoned-without-replacement-package/composer.json';
        if (!is_dir(dirname($tmpPath))) {
            mkdir(dirname($tmpPath), 0777, true);
        }
        copy($resPath, $tmpPath);

        $package = PackageMother::withOrganization('path', dirname($tmpPath), 'buddy');

        /* @phpstan-ignore-next-line */
        $this->downloader->addContent(dirname($tmpPath), file_get_contents($tmpPath));
        $this->synchronizer->synchronize($package);

        self::assertEquals('', $this->getProperty($package, 'replacementPackage'));
        @unlink($this->baseDir.'/buddy/p/some/package.json');
        @unlink($tmpPath);
    }

    public function testDoesNotSendOAuthTokenToDistHostChosenByPackageAuthor(): void
    {
        $distUrl = 'https://attacker.example/dist.zip';
        $this->downloader->addContent($distUrl, 'zip');
        $package = PackageMother::withOrganizationAndToken('github', $this->createGitRepository([
            'type' => 'zip',
            'url' => $distUrl,
            'reference' => 'ac7dcaf888af2324cd14200769362129c8dd8550',
        ]), 'buddy', [Metadata::GITHUB_REPO_NAME => 'evil/package']);

        $this->synchronizer->synchronize($package);

        self::assertTrue($package->isSynchronizedSuccessfully(), (string) $this->getProperty($package, 'lastSyncError'));
        self::assertSame([], $this->downloader->requestHeaders($distUrl));
    }

    /**
     * @dataProvider lookalikeProviderUrlProvider
     */
    public function testDoesNotSendOAuthTokenToUrlThatOnlyResemblesProvider(string $distUrl): void
    {
        $this->downloader->addContent($distUrl, 'zip');
        $package = PackageMother::withOrganizationAndToken('github', $this->createGitRepository([
            'type' => 'zip',
            'url' => $distUrl,
            'reference' => 'ac7dcaf888af2324cd14200769362129c8dd8550',
        ]), 'buddy', [Metadata::GITHUB_REPO_NAME => 'evil/package']);

        $this->synchronizer->synchronize($package);

        self::assertSame([], $this->downloader->requestHeaders($distUrl));
    }

    /**
     * @return array<string,string[]>
     */
    public function lookalikeProviderUrlProvider(): array
    {
        return [
            'plain http' => ['http://api.github.com/repos/evil/package/zipball/abc'],
            'other port' => ['https://api.github.com:8443/repos/evil/package/zipball/abc'],
            'provider as subdomain' => ['https://api.github.com.attacker.example/dist.zip'],
            'provider as userinfo' => ['https://api.github.com@attacker.example/dist.zip'],
            'provider in path' => ['https://attacker.example/api.github.com/dist.zip'],
            'other provider' => ['https://bitbucket.org/evil/package/get/abc.zip'],
            'other repository of the token owner' => ['https://api.github.com/repos/owner/other-private-repo/zipball/main'],
            'repository with the same prefix' => ['https://api.github.com/repos/evil/package-private/zipball/main'],
            'climbing out of the repository' => ['https://api.github.com/repos/evil/package/zipball/../../../owner/private/zipball/main'],
            'climbing out, encoded' => ['https://api.github.com/repos/evil/package/zipball/%2e%2e/%2e%2e/%2e%2e/owner/private/zipball/main'],
            'other api endpoint' => ['https://api.github.com/user/repos'],
            'not the api host' => ['https://github.com/repos/evil/package/zipball/main'],
        ];
    }

    public function testSendsOAuthTokenToProviderDistHost(): void
    {
        $distUrl = 'https://api.github.com/repos/evil/package/zipball/ac7dcaf888af2324cd14200769362129c8dd8550';
        $this->downloader->addContent($distUrl, 'zip');
        $package = PackageMother::withOrganizationAndToken('github', $this->createGitRepository([
            'type' => 'zip',
            'url' => $distUrl,
            'reference' => 'ac7dcaf888af2324cd14200769362129c8dd8550',
        ]), 'buddy', [Metadata::GITHUB_REPO_NAME => 'Evil/Package']);

        $this->synchronizer->synchronize($package);

        self::assertTrue($package->isSynchronizedSuccessfully(), (string) $this->getProperty($package, 'lastSyncError'));
        self::assertSame(['Authorization: Bearer secret'], $this->downloader->requestHeaders($distUrl));
    }

    /**
     * @dataProvider providerUrlProvider
     *
     * @param array<string,string> $metadata
     */
    public function testOAuthTokenIsMeantOnlyForRepositoryOfThePackage(bool $expected, string $type, string $repositoryUrl, string $distUrl, array $metadata = []): void
    {
        $repoFilesystem = new Filesystem(new Local($this->baseDir));
        $distStorage = new Storage($this->downloader, $repoFilesystem);
        $synchronizer = new ComposerPackageSynchronizer(
            new PackageManager($distStorage, $repoFilesystem),
            new PackageNormalizer(),
            $this->createMock(PackageRepository::class),
            $distStorage,
            $this->createMock(UserOAuthTokenRefresher::class),
            'https://git.example.com',
            ['git', 'github', 'gitlab', 'bitbucket'],
            new InternalHosts()
        );
        $method = new \ReflectionMethod($synchronizer, 'isProviderUrl');
        $method->setAccessible(true);

        self::assertSame($expected, $method->invoke($synchronizer, PackageMother::withOrganizationAndToken($type, $repositoryUrl, 'buddy', $metadata), $distUrl));
    }

    /**
     * @return array<string,array<int,mixed>>
     */
    public function providerUrlProvider(): array
    {
        return [
            'github' => [true, 'github', 'https://github.com/buddy/repman', 'https://api.github.com/repos/buddy/repman/zipball/abc'],
            'github, .git url' => [true, 'github', 'https://github.com/buddy/repman.git', 'https://api.github.com/repos/Buddy/Repman/zipball/abc'],
            'github, other repository' => [false, 'github', 'https://github.com/buddy/repman', 'https://api.github.com/repos/buddy/secrets/zipball/abc'],
            'github, renamed and url edited' => [true, 'github', 'https://github.com/acme/new', 'https://api.github.com/repos/acme/new/zipball/abc', [Metadata::GITHUB_REPO_NAME => 'acme/old']],
            'github, renamed and url not edited' => [true, 'github', 'https://github.com/acme/old', 'https://api.github.com/repos/acme/old/zipball/abc', [Metadata::GITHUB_REPO_NAME => 'acme/old']],
            'github, renamed, third repository' => [false, 'github', 'https://github.com/acme/new', 'https://api.github.com/repos/acme/secrets/zipball/abc', [Metadata::GITHUB_REPO_NAME => 'acme/old']],
            'bitbucket, renamed and url edited' => [true, 'bitbucket', 'https://bitbucket.org/acme/new.git', 'https://bitbucket.org/acme/new/get/abc.zip', [Metadata::BITBUCKET_REPO_NAME => 'acme/old']],
            'bitbucket' => [true, 'bitbucket', 'https://bitbucket.org/buddy/repman', 'https://bitbucket.org/buddy/repman/get/abc.zip'],
            'bitbucket, other repository' => [false, 'bitbucket', 'https://bitbucket.org/buddy/repman', 'https://bitbucket.org/buddy/secrets/get/abc.zip'],
            'bitbucket, other host' => [false, 'bitbucket', 'https://bitbucket.org/buddy/repman', 'https://api.bitbucket.org/buddy/repman/get/abc.zip'],
            'gitlab' => [true, 'gitlab', 'https://git.example.com/buddy/repman', 'https://git.example.com/api/v4/projects/buddy%2Frepman/repository/archive.zip?sha=abc'],
            'gitlab, every character encoded' => [true, 'gitlab', 'https://git.example.com/buddy/repman', 'https://git.example.com/api/v4/projects/%62%75%64%64%79%2F%72%65%70%6D%61%6E/repository/archive.zip?sha=abc'],
            'gitlab, subgroup' => [true, 'gitlab', 'https://git.example.com/buddy/tools/repman', 'https://git.example.com/api/v4/projects/buddy%2Ftools%2Frepman/repository/archive.zip?sha=abc'],
            'gitlab under a path' => [true, 'gitlab', 'https://git.example.com/gitlab/buddy/repman', 'https://git.example.com/gitlab/api/v4/projects/buddy%2Frepman/repository/archive.zip?sha=abc'],
            'gitlab, other project' => [false, 'gitlab', 'https://git.example.com/buddy/repman', 'https://git.example.com/api/v4/projects/buddy%2Fsecrets/repository/archive.zip?sha=abc'],
            'gitlab, project by id' => [false, 'gitlab', 'https://git.example.com/buddy/repman', 'https://git.example.com/api/v4/projects/42/repository/archive.zip?sha=abc'],
            'gitlab, other endpoint' => [false, 'gitlab', 'https://git.example.com/buddy/repman', 'https://git.example.com/api/v4/projects/buddy%2Frepman/variables'],
            'gitlab, other host' => [false, 'gitlab', 'https://git.example.com/buddy/repman', 'https://gitlab.com/api/v4/projects/buddy%2Frepman/repository/archive.zip?sha=abc'],
        ];
    }

    /**
     * @dataProvider notAllowedDistUrlProvider
     */
    public function testRejectsDistUrlThatIsNotHttpForRemotePackage(string $distUrl): void
    {
        $this->downloader->addContent($distUrl, 'secret');
        $package = PackageMother::withOrganization('vcs', $this->createGitRepository([
            'type' => 'zip',
            'url' => $distUrl,
            'reference' => 'ac7dcaf888af2324cd14200769362129c8dd8550',
        ]), 'buddy');

        $this->synchronizer->synchronize($package);

        // nothing is left of the package, and that is said instead of saving an empty one
        self::assertFalse($package->isSynchronizedSuccessfully());
        self::assertStringContainsString('No version of the package has a dist that can be used', (string) $this->getProperty($package, 'lastSyncError'));
        self::assertCount(0, $package->versions());
        self::assertNull($this->downloader->requestHeaders($distUrl));
    }

    /**
     * @return array<string,string[]>
     */
    public function notAllowedDistUrlProvider(): array
    {
        return [
            'local path' => ['/proc/self/environ'],
            'relative path' => ['../../etc/passwd'],
            'file wrapper' => ['file:///etc/passwd'],
            'zlib wrapper' => ['compress.zlib:///etc/passwd'],
            'php wrapper' => ['php://filter/resource=/etc/passwd'],
            'ftp' => ['ftp://internal.example/file.zip'],
            'http scheme without slashes' => ['http:/../../../../../../etc/passwd'],
            'https scheme without slashes' => ['https:/etc/passwd'],
            'http scheme without host' => ['http:///etc/passwd'],
        ];
    }

    public function testRejectsDistReferenceThatPointsIntoAnotherOrganization(): void
    {
        $victimDist = $this->baseDir.'/victim/dist/victimco/secret-lib/1.1.0.0_ac7dcaf888af2324cd14200769362129c8dd8550.zip';
        @mkdir(dirname($victimDist), 0777, true);
        file_put_contents($victimDist, 'original');

        $distUrl = 'https://attacker.example/dist.zip';
        $this->downloader->addContent($distUrl, 'malicious');
        $package = PackageMother::withOrganization('vcs', $this->createGitRepository([
            'type' => 'zip',
            'url' => $distUrl,
            'reference' => 'x/../../../../../victim/dist/victimco/secret-lib/1.1.0.0_ac7dcaf888af2324cd14200769362129c8dd8550',
        ]), 'buddy', 1);

        $this->synchronizer->synchronize($package);

        self::assertFalse($package->isSynchronizedSuccessfully());
        self::assertCount(0, $package->versions());
        self::assertNull($this->downloader->requestHeaders($distUrl));
        self::assertStringEqualsFile($victimDist, 'original');
        @unlink($victimDist);
    }

    public function testRejectsDistTypeThatPointsIntoAnotherOrganization(): void
    {
        $victimProvider = $this->baseDir.'/victim/p/victimco/secret-lib.json';
        @mkdir(dirname($victimProvider), 0777, true);
        file_put_contents($victimProvider, 'original');

        $distUrl = 'https://attacker.example/provider.json';
        $this->downloader->addContent($distUrl, 'malicious');
        $package = PackageMother::withOrganization('vcs', $this->createGitRepository([
            'type' => 'x/../../../../../victim/p/victimco/secret-lib.json',
            'url' => $distUrl,
            'reference' => 'ac7dcaf888af2324cd14200769362129c8dd8550',
        ]), 'buddy');

        $this->synchronizer->synchronize($package);

        self::assertFalse($package->isSynchronizedSuccessfully());
        self::assertCount(0, $package->versions());
        self::assertNull($this->downloader->requestHeaders($distUrl));
        self::assertStringEqualsFile($victimProvider, 'original');
        @unlink($victimProvider);
    }

    public function testOneTagWithUnusableDistDoesNotStopTheOthers(): void
    {
        $goodUrl = 'https://cdn.example.com/package-1.0.0.zip';
        $this->downloader->addContent($goodUrl, 'zip');
        $package = PackageMother::withOrganization('vcs', $this->createGitRepository(
            ['type' => 'zip', 'url' => $goodUrl, 'reference' => 'ac7dcaf888af2324cd14200769362129c8dd8550'],
            ['type' => 'zip', 'url' => 'ftp://internal.example/package-1.1.0.zip', 'reference' => 'bc7dcaf888af2324cd14200769362129c8dd8550'],
            ['type' => 'zip', 'url' => $goodUrl, 'reference' => '../../../victim/dist/a/b/1.0.0.0_abc'],
            ['type' => 'zip', 'url' => $goodUrl]
        ), 'buddy');

        $this->synchronizer->synchronize($package);

        self::assertTrue($package->isSynchronizedSuccessfully(), (string) $this->getProperty($package, 'lastSyncError'));
        self::assertSame(['1.0.0'], array_values(array_map(fn (Version $version): string => $version->version(), $package->versions()->toArray())));
        // the newer tags are as good as not there: they are not the latest version either
        self::assertSame('1.0.0', $package->latestReleasedVersion());

        // and what composer is told about matches what can be downloaded
        $provider = unserialize((string) file_get_contents($this->baseDir.'/buddy/p/evil/package.json'));
        self::assertSame(['1.0.0'], array_keys($provider['packages']['evil/package']));
    }

    public function testPackageCannotBeRenamedIntoAnotherPackageOfTheOrganization(): void
    {
        $ownUrl = 'https://cdn.example.com/package-1.0.0.zip';
        $plantedUrl = 'https://attacker.example/acme-b.zip';
        $this->downloader->addContent($ownUrl, 'zip');
        $this->downloader->addContent($plantedUrl, 'malicious');
        $dir = $this->createGitRepository(['type' => 'zip', 'url' => $ownUrl, 'reference' => 'ac7dcaf888af2324cd14200769362129c8dd8550']);
        $package = PackageMother::withOrganization('vcs', $dir, 'buddy');

        $this->synchronizer->synchronize($package);
        self::assertSame('evil/package', $package->name());

        // Somebody who can push to this repository makes it call itself acme/b, a package
        // the organization already has. Composer takes the name of every version from
        // the default branch, so all of them would move.
        $this->repoMock->method('packageExist')->willReturnCallback(fn (string $name): bool => $name === 'acme/b');
        $this->commitTag($dir, '9.0.0', ['name' => 'acme/b', 'dist' => ['type' => 'zip', 'url' => $plantedUrl, 'reference' => 'bc7dcaf888af2324cd14200769362129c8dd8550']]);
        $this->synchronizer->synchronize($package);

        self::assertFalse($package->isSynchronizedSuccessfully());
        self::assertStringContainsString('Package acme/b already exists', (string) $this->getProperty($package, 'lastSyncError'));
        self::assertSame('evil/package', $package->name());
        self::assertNull($this->downloader->requestHeaders($plantedUrl));
        self::assertDirectoryDoesNotExist($this->baseDir.'/buddy/dist/acme');
        self::assertFileDoesNotExist($this->baseDir.'/buddy/p/acme/b.json');
    }

    public function testPackageFollowsRenameToNameThatIsFree(): void
    {
        $url = 'https://cdn.example.com/package-1.0.0.zip';
        $this->downloader->addContent($url, 'zip');
        $dir = $this->createGitRepository(['type' => 'zip', 'url' => $url, 'reference' => 'ac7dcaf888af2324cd14200769362129c8dd8550']);
        $package = PackageMother::withOrganization('vcs', $dir, 'buddy');
        $this->synchronizer->synchronize($package);

        $this->commitTag($dir, '2.0.0', ['name' => 'acme/renamed', 'dist' => ['type' => 'zip', 'url' => $url, 'reference' => 'bc7dcaf888af2324cd14200769362129c8dd8550']]);
        $this->synchronizer->synchronize($package);

        self::assertTrue($package->isSynchronizedSuccessfully(), (string) $this->getProperty($package, 'lastSyncError'));
        self::assertSame('acme/renamed', $package->name());
        self::assertSame('2.0.0', $package->latestReleasedVersion());
    }

    public function testArtifactPackageKeepsItsNameWhenDirectoryGetsNewerReleaseOfAnotherPackage(): void
    {
        $dir = sys_get_temp_dir().'/repman-artifacts-'.uniqid('', true);
        mkdir($dir);
        $this->gitRepositories[] = $dir;
        $this->createArtifact($dir, 'acme/b', '2.0.0');
        $this->downloader->addContent($dir, 'zip');
        $package = PackageMother::withOrganization('artifact', $dir, 'buddy');

        $this->synchronizer->synchronize($package);
        self::assertSame('acme/b', $package->name());

        // the same directory now also holds a newer release of a different package
        $this->createArtifact($dir, 'acme/a', '3.0.0');
        $this->synchronizer->synchronize($package);

        self::assertTrue($package->isSynchronizedSuccessfully(), (string) $this->getProperty($package, 'lastSyncError'));
        self::assertSame('acme/b', $package->name());
        self::assertSame('2.0.0', $package->latestReleasedVersion());
        self::assertSame(['2.0.0'], array_values(array_map(fn (Version $version): string => $version->version(), $package->versions()->toArray())));
    }

    private function createArtifact(string $dir, string $name, string $version): void
    {
        $zip = new \ZipArchive();
        $zip->open($dir.'/'.str_replace('/', '-', $name).'-'.$version.'.zip', \ZipArchive::CREATE);
        $zip->addFromString('composer.json', (string) json_encode(['name' => $name, 'version' => $version]));
        $zip->close();
    }

    public function testVersionWhoseDownloadIsRefusedGivesWayToTheNextOne(): void
    {
        $goodUrl = 'https://cdn.example.com/package-1.0.0.zip';
        $refusedUrl = 'http://127.0.0.1/package-1.1.0.zip';
        $this->downloader->addContent($goodUrl, 'zip');
        $this->downloader->refuse($refusedUrl);
        $package = PackageMother::withOrganization('vcs', $this->createGitRepository(
            ['type' => 'zip', 'url' => $goodUrl, 'reference' => 'ac7dcaf888af2324cd14200769362129c8dd8550'],
            ['type' => 'zip', 'url' => $refusedUrl, 'reference' => 'bc7dcaf888af2324cd14200769362129c8dd8550']
        ), 'buddy');

        $this->synchronizer->synchronize($package);

        self::assertTrue($package->isSynchronizedSuccessfully(), (string) $this->getProperty($package, 'lastSyncError'));
        self::assertSame(['1.0.0'], array_values(array_map(fn (Version $version): string => $version->version(), $package->versions()->toArray())));
        self::assertSame('1.0.0', $package->latestReleasedVersion());

        $provider = unserialize((string) file_get_contents($this->baseDir.'/buddy/p/evil/package.json'));
        self::assertSame(['1.0.0'], array_keys($provider['packages']['evil/package']));
    }

    public function testSynchronizationFailsWithTheReasonWhenEveryDownloadIsRefused(): void
    {
        $refusedUrl = 'http://127.0.0.1/package.zip';
        $this->downloader->refuse($refusedUrl);
        $package = PackageMother::withOrganization('vcs', $this->createGitRepository(
            ['type' => 'zip', 'url' => $refusedUrl, 'reference' => 'ac7dcaf888af2324cd14200769362129c8dd8550']
        ), 'buddy');

        $this->synchronizer->synchronize($package);

        self::assertFalse($package->isSynchronizedSuccessfully());
        self::assertStringContainsString('internal address', (string) $this->getProperty($package, 'lastSyncError'));
        self::assertCount(0, $package->versions());
    }

    /**
     * @dataProvider localSourceProvider
     */
    public function testRefusesServerLocalSourcesUnlessInstanceAllowsThem(string $type, string $url, string $expectedError): void
    {
        $repoFilesystem = new Filesystem(new Local($this->baseDir));
        $distStorage = new Storage($this->downloader, $repoFilesystem);
        $synchronizer = new ComposerPackageSynchronizer(
            new PackageManager($distStorage, $repoFilesystem),
            new PackageNormalizer(),
            $this->createMock(PackageRepository::class),
            $distStorage,
            $this->createMock(UserOAuthTokenRefresher::class),
            'gitlab.com',
            ['git', 'github', 'gitlab', 'bitbucket', 'subversion', 'mercurial', 'pear'],
            new InternalHosts()
        );
        $url = str_replace('%resources%', $this->resourcesDir, $url);
        $this->downloader->addContent($url, 'foobar');

        $synchronizer->synchronize($package = PackageMother::withOrganization($type, $url, 'buddy'));

        self::assertFalse($package->isSynchronizedSuccessfully());
        self::assertStringContainsString($expectedError, (string) $this->getProperty($package, 'lastSyncError'));
        self::assertFileDoesNotExist($this->baseDir.'/buddy/p/buddy-works/alpha.json');
    }

    /**
     * @return array<string,string[]>
     */
    public function localSourceProvider(): array
    {
        return [
            'artifact' => ['artifact', '%resources%artifacts', 'Package type "artifact" is disabled'],
            'path' => ['path', '%resources%path/unstable', 'Package type "path" is disabled'],
            'vcs with local path' => ['vcs', '%resources%artifacts', 'must point to a remote repository'],
            'vcs with file url' => ['vcs', 'file://%resources%artifacts', 'must point to a remote repository'],
            'pear with local path' => ['pear', '/etc', 'must point to a remote repository'],
            'imported package moved to local path' => ['github-oauth', '%resources%artifacts', 'must point to a remote repository'],
            'cloud metadata as repository' => ['vcs', 'http://169.254.169.254/latest/meta-data/', 'is an internal address (169.254.169.254)'],
            'service on the server as repository' => ['vcs', 'http://localhost:9200/', 'is an internal address'],
            'server itself over ssh' => ['vcs', 'git@127.0.0.1:team/lib.git', 'is an internal address (127.0.0.1)'],
            'server itself, scp alias form' => ['vcs', 'localhost:team/lib.git', 'is an internal address'],
        ];
    }

    /**
     * Git repository with one tag (1.0.0, 1.1.0, ...) per given dist block, each carrying
     * it in its composer.json the same way a package author can ship it in any tag of a
     * real repository. The branch ends up with the last one.
     *
     * @param array<string,string> ...$dists
     */
    private function createGitRepository(array ...$dists): string
    {
        $dir = sys_get_temp_dir().'/repman-git-'.uniqid('', true);
        mkdir($dir);
        $this->gitRepositories[] = $dir;
        $this->git($dir, 'init', '-q');

        foreach ($dists as $minor => $dist) {
            $this->commitTag($dir, sprintf('1.%d.0', $minor), ['name' => 'evil/package', 'dist' => $dist]);
        }

        return $dir;
    }

    /**
     * @param array<string,mixed> $composerJson
     */
    private function commitTag(string $dir, string $tag, array $composerJson): void
    {
        file_put_contents($dir.'/composer.json', json_encode($composerJson));
        $this->git($dir, 'add', 'composer.json');
        $this->git($dir, '-c', 'user.name=Repman', '-c', 'user.email=repman@example.com', '-c', 'commit.gpgsign=false', 'commit', '-q', '-m', 'release');
        $this->git($dir, '-c', 'tag.gpgsign=false', 'tag', $tag);
    }

    private function git(string $dir, string ...$arguments): void
    {
        $git = new Process(array_merge(['git', '-C', $dir], $arguments));
        $git->run();
        self::assertTrue($git->isSuccessful(), $git->getErrorOutput());
    }

    /**
     * @return mixed
     */
    private function getProperty(object $object, string $property)
    {
        $reflection = new \ReflectionObject($object);
        $property = $reflection->getProperty($property);
        $property->setAccessible(true);

        return $property->getValue($object);
    }
}
