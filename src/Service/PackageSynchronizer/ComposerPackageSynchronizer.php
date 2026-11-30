<?php

declare(strict_types=1);

namespace Buddy\Repman\Service\PackageSynchronizer;

use Buddy\Repman\Entity\Organization\Package;
use Buddy\Repman\Entity\Organization\Package\Abandoned;
use Buddy\Repman\Entity\Organization\Package\Link;
use Buddy\Repman\Entity\Organization\Package\Metadata;
use Buddy\Repman\Entity\Organization\Package\Version;
use Buddy\Repman\Repository\PackageRepository;
use Buddy\Repman\Service\Dist;
use Buddy\Repman\Service\Dist\Storage;
use Buddy\Repman\Service\Downloader\InternalHosts;
use Buddy\Repman\Service\Downloader\RefusedUrlException;
use Buddy\Repman\Service\Organization\PackageManager;
use Buddy\Repman\Service\PackageNormalizer;
use Buddy\Repman\Service\PackageSynchronizer;
use Buddy\Repman\Service\ReadmeExtractor;
use Buddy\Repman\Service\RepositoryUrl;
use Buddy\Repman\Service\User\UserOAuthTokenRefresher;
use Composer\Config;
use Composer\Factory;
use Composer\IO\BufferIO;
use Composer\IO\IOInterface;
use Composer\Package\CompletePackage;
use Composer\Package\Link as ComposerLink;
use Composer\Package\PackageInterface;
use Composer\Repository\RepositoryFactory;
use Composer\Repository\RepositoryInterface;
use Composer\Semver\Comparator;
use Ramsey\Uuid\Uuid;
use Symfony\Component\Console\Output\OutputInterface;

final class ComposerPackageSynchronizer implements PackageSynchronizer
{
    private PackageManager $packageManager;
    private PackageNormalizer $packageNormalizer;
    private PackageRepository $packageRepository;
    private Storage $distStorage;
    private ReadmeExtractor $readmeExtractor;
    private UserOAuthTokenRefresher $tokenRefresher;
    private string $gitlabUrl;
    /** @var string[] */
    private array $allowedPackageTypes;
    private InternalHosts $internalHosts;

    /**
     * @param string[] $allowedPackageTypes
     */
    public function __construct(
        PackageManager $packageManager,
        PackageNormalizer $packageNormalizer,
        PackageRepository $packageRepository,
        Storage $distStorage,
        UserOAuthTokenRefresher $tokenRefresher,
        string $gitlabUrl,
        array $allowedPackageTypes,
        InternalHosts $internalHosts
    ) {
        $this->packageManager = $packageManager;
        $this->packageNormalizer = $packageNormalizer;
        $this->packageRepository = $packageRepository;
        $this->distStorage = $distStorage;
        $this->tokenRefresher = $tokenRefresher;
        $this->gitlabUrl = $gitlabUrl;
        $this->allowedPackageTypes = $allowedPackageTypes;
        $this->internalHosts = $internalHosts;
        $this->readmeExtractor = new ReadmeExtractor($this->distStorage);
    }

    public function synchronize(Package $package): void
    {
        try {
            $this->assertSourceIsAllowed($package);

            $io = $this->createIO($package);
            /** @var RepositoryInterface $repository */
            $repository = current(RepositoryFactory::defaultRepos($io, $this->createConfig($package, $io)));
            $json = ['packages' => []];
            $packages = $repository->getPackages();
            $found = count($packages);

            // A version whose dist block cannot be used is treated as if the tag did not
            // exist, before anything is decided from the list: one such tag must neither
            // stop the other releases nor become the "latest" one of the package.
            $packages = array_values(array_filter($packages, function (PackageInterface $p) use ($package): bool {
                /** @var string|null $distUrl */
                $distUrl = $p->getDistUrl();
                if ($distUrl === null) {
                    return true;
                }

                /** @var string|null $reference */
                $reference = $p->getDistReference();
                /** @var string|null $checksum */
                $checksum = $p->getDistSha1Checksum();
                if ($reference === null && $checksum === null) {
                    return false;
                }

                try {
                    $this->assertDistUrlIsAllowed($package, $distUrl);
                    // only the dist block is judged here, the name of the package has a
                    // check and an error message of its own further down
                    new Dist(
                        $package->organizationAlias(),
                        'vendor/package',
                        $p->getVersion(),
                        $reference ?? (string) $checksum,
                        $p->getDistType()
                    );
                } catch (\InvalidArgumentException $exception) {
                    return false;
                }

                return true;
            }));

            usort($packages, static function (PackageInterface $a, PackageInterface $b): int {
                if ($a->getVersion() === $b->getVersion()) {
                    return $a->getReleaseDate() <=> $b->getReleaseDate();
                }

                if ($a->getStability() === Version::STABILITY_STABLE && $b->getStability() !== Version::STABILITY_STABLE) {
                    return -1;
                }

                if ($a->getStability() !== Version::STABILITY_STABLE && $b->getStability() === Version::STABILITY_STABLE) {
                    return 1;
                }

                return Comparator::greaterThan($a->getVersion(), $b->getVersion()) ? 1 : -1;
            });

            if ($packages === []) {
                throw new \RuntimeException($found > 0 ? 'No version of the package has a dist that can be used' : 'Package not found');
            }

            // A package that has a name sticks to the versions called that way, as long as
            // there are any: an artifact directory can hold other packages as well, and
            // a newer release of one of those must not turn this package into it. Only
            // when nothing goes by the name any more has the package itself been renamed.
            if ($package->isSynchronized()) {
                $own = array_values(array_filter($packages, fn (PackageInterface $p): bool => $p->getPrettyName() === $package->name()));
                $packages = $own === [] ? $packages : $own;
            }

            $latest = $this->latestOf($packages);

            /** @var string|null $name */
            $name = $latest->getPrettyName();

            if ($name === null) {
                throw new \RuntimeException('Missing package name in latest version. Revision: '.$latest->getDistReference());
            }

            if (preg_match(Package::NAME_PATTERN, $name, $matches) !== 1) {
                throw new \RuntimeException("Package name {$name} is invalid");
            }

            // Also for a package that already has a name and now turns up under another one
            // (the name comes from the default branch of its repository): it may be
            // renamed, but not into a package that exists - dists and provider data are
            // stored by name and would be written over those of the other package.
            if ($package->name() !== $name && $this->packageRepository->packageExist($name, $package->organizationId())) {
                throw new \RuntimeException("Package {$name} already exists. Package name must be unique within organization.");
            }

            // one package, one name: an artifact directory can hold other packages as well
            $packages = array_values(array_filter($packages, fn (PackageInterface $p): bool => $p->getPrettyName() === $name));
            foreach ($packages as $p) {
                $json['packages'][$name][$p->getPrettyVersion()] = $this->packageNormalizer->normalize($p);
            }

            $versions = [];
            foreach ($packages as $p) {
                if ($p->getDistUrl() !== null) {
                    $versions[] = [
                        'organizationAlias' => $package->organizationAlias(),
                        'packageName' => $p->getPrettyName(),
                        'prettyVersion' => $p->getPrettyVersion(),
                        'version' => $p->getVersion(),
                        'ref' => $p->getDistReference() ?? $p->getDistSha1Checksum(),
                        'distType' => $p->getDistType(),
                        'distUrl' => $p->getDistUrl(),
                        'releaseDate' => \DateTimeImmutable::createFromMutable($p->getReleaseDate() ?? new \DateTime()),
                        'stability' => $p->getStability(),
                    ];
                }
            }

            usort($versions, fn ($item1, $item2) => $item2['releaseDate'] <=> $item1['releaseDate']);

            // Whether a dist may be downloaded at all is known only once it is tried (the
            // URL can redirect to an address that is refused). The latest version is tried
            // first: if it is refused, the next one takes its place, so that the readme,
            // links and "latest version" of the package always describe a version it has.
            while (null !== ($latestVersion = $this->versionOf($versions, $latest))) {
                try {
                    $this->distStorage->download(
                        $latestVersion['distUrl'],
                        $this->distOf($latestVersion),
                        $this->getAuthHeaders($package, $latestVersion['distUrl'])
                    );

                    break;
                } catch (RefusedUrlException $exception) {
                    $refused = $latest->getVersion();
                    $versions = array_values(array_filter($versions, fn (array $version): bool => $version['version'] !== $refused));
                    $packages = array_values(array_filter($packages, fn (PackageInterface $p): bool => $p->getVersion() !== $refused));
                    unset($json['packages'][$latestVersion['packageName']][$latestVersion['prettyVersion']]);
                    if ($packages === []) {
                        throw $exception;
                    }

                    $latest = $this->latestOf($packages);
                    if ($latest->getPrettyName() !== $name) {
                        throw new \RuntimeException(sprintf('Package name changes between versions (%s, %s)', $name, $latest->getPrettyName()));
                    }
                }
            }

            $encounteredVersions = [];
            $encounteredLinks = [];
            foreach ($versions as $version) {
                $dist = $this->distOf($version);

                if (
                    $latest->getVersion() !== $version['version']
                    && $package->keepLastReleases() > 0
                    && count($encounteredVersions) >= $package->keepLastReleases()
                ) {
                    $this->distStorage->remove($dist);
                    $package->removeVersion(new Version(
                        Uuid::uuid4(),
                        $version['prettyVersion'],
                        $version['ref'],
                        0,
                        $version['releaseDate'],
                        $version['stability']
                    ));

                    continue;
                }

                try {
                    $this->distStorage->download(
                        $version['distUrl'],
                        $dist,
                        $this->getAuthHeaders($package, $version['distUrl'])
                    );
                } catch (RefusedUrlException $exception) {
                    // not offered to composer either, it could not be downloaded
                    unset($json['packages'][$version['packageName']][$version['prettyVersion']]);

                    continue;
                }

                if ($latest->getVersion() === $version['version']) {
                    $this->readmeExtractor->extractReadme($package, $dist);

                    // Set the version links
                    foreach (['requires', 'devRequires', 'provides', 'replaces', 'conflicts'] as $type) {
                        $functionName = 'get'.$type;
                        if (method_exists($latest, $functionName)) {
                            /** @var ComposerLink $link */
                            foreach ($latest->{$functionName}() as $link) {
                                $package->addLink(new Link(Uuid::uuid4(), $package, $type, $link->getTarget(), $link->getPrettyConstraint()));
                                $encounteredLinks[$type.'-'.$link->getTarget()] = true;
                            }
                        }
                    }

                    // suggests are different
                    foreach ($latest->getSuggests() as $linkName => $linkDescription) {
                        if (\mb_strlen($linkDescription) > 255) {
                            $linkDescription = \mb_substr($linkDescription, 0, 250).' [..]';
                        }

                        $package->addLink(new Link(Uuid::uuid4(), $package, 'suggests', $linkName, $linkDescription));
                        $encounteredLinks['suggests-'.$linkName] = true;
                    }

                    // Is abandoned ?
                    if ($latest instanceof CompletePackage && $latest->isAbandoned()) {
                        $package->setReplacementPackage($latest->getReplacementPackage() ?? '');
                    } else {
                        $package->setReplacementPackage(null);
                    }
                }

                $package->addOrUpdateVersion(
                    new Version(
                        Uuid::uuid4(),
                        $version['prettyVersion'],
                        $version['ref'],
                        $this->distStorage->size($dist),
                        $version['releaseDate'],
                        $version['stability']
                    )
                );

                $encounteredVersions[$version['prettyVersion']] = true;
            }

            $package->syncSuccess(
                $name,
                $latest instanceof CompletePackage ? ($latest->getDescription() ?? 'n/a') : 'n/a',
                $latest->getStability() === Version::STABILITY_STABLE ? $latest->getPrettyVersion() : 'no stable release',
                $encounteredVersions,
                $encounteredLinks,
                \DateTimeImmutable::createFromMutable($latest->getReleaseDate() ?? new \DateTime()),
            );

            $this->packageManager->saveProvider($json, $package->organizationAlias(), $name);
        } catch (\Throwable $exception) {
            $package->syncFailure(sprintf('Error: %s%s',
                $exception->getMessage(),
                isset($io) && strlen($io->getOutput()) > 1 ? "\nLogs:\n".$io->getOutput() : ''
            ));
        }
    }

    /**
     * The newest stable version, or the newest one of any stability when none is stable.
     *
     * @param PackageInterface[] $packages sorted, not empty
     */
    private function latestOf(array $packages): PackageInterface
    {
        $latest = $packages[0];
        foreach ($packages as $p) {
            if (Comparator::greaterThan($p->getVersion(), $latest->getVersion()) && $p->getStability() === Version::STABILITY_STABLE) {
                $latest = $p;
            }
        }

        return $latest;
    }

    /**
     * @param array<int,array<string,mixed>> $versions
     *
     * @return array<string,mixed>|null null when the package has no dist to download
     */
    private function versionOf(array $versions, PackageInterface $package): ?array
    {
        foreach ($versions as $version) {
            if ($version['version'] === $package->getVersion()) {
                return $version;
            }
        }

        return null;
    }

    /**
     * @param array<string,mixed> $version
     */
    private function distOf(array $version): Dist
    {
        return new Dist(
            $version['organizationAlias'],
            $version['packageName'],
            $version['version'],
            $version['ref'],
            $version['distType']
        );
    }

    /**
     * Enforced here and not only in the forms, so it also covers packages that were
     * added before, and URLs changed later through the edit form or the API.
     */
    private function assertSourceIsAllowed(Package $package): void
    {
        $localTypes = array_intersect(['artifact', 'path'], $this->allowedPackageTypes);

        if (in_array($package->type(), ['artifact', 'path'], true)) {
            if (!in_array($package->type(), $localTypes, true)) {
                throw new \RuntimeException(sprintf('Package type "%s" is disabled on this instance (see APP_ALLOWED_PACKAGE_TYPES)', $package->type()));
            }

            return;
        }

        // an instance that lets its users read server directories anyway has nothing
        // left to protect by refusing a local repository
        if ($localTypes === [] && !RepositoryUrl::isRemote($package->repositoryUrl())) {
            throw new \RuntimeException('Repository URL must point to a remote repository (http, https, ssh, git or svn), local paths are not allowed');
        }

        // Composer and git make these requests themselves, so this is all that looks at
        // where they go: the server's own services and the cloud metadata address are
        // not repositories, and what they answer would show up in the synchronization log.
        $host = RepositoryUrl::host($package->repositoryUrl());
        if ($host !== null && null !== ($address = $this->internalHosts->internalAddressOf($host))) {
            throw new \RuntimeException(sprintf('Repository host %s is an internal address (%s). Add it to APP_DOWNLOADER_ALLOWED_INTERNAL_HOSTS if that is intended', $host, $address));
        }
    }

    /**
     * @return string[]
     */
    private function getAuthHeaders(Package $package, string $distUrl): array
    {
        if (!$package->hasOAuthToken()) {
            return [];
        }

        // The dist URL can come from the composer.json of any tag, so the owner's
        // token goes only to the provider the package was imported from.
        if (!$this->isProviderUrl($package, $distUrl)) {
            return [];
        }

        return [sprintf('Authorization: Bearer %s', $this->accessToken($package))];
    }

    /**
     * Artifact and path repositories get their dist from Composer itself and it is
     * always a local path. Everything else is fetched remotely and may carry a dist
     * block written by the package author, so only http(s) is accepted there.
     */
    private function assertDistUrlIsAllowed(Package $package, string $distUrl): void
    {
        $scheme = preg_match('#^([a-z][a-z0-9+.\-]+):#i', $distUrl, $matches) === 1 ? strtolower($matches[1]) : null;

        if (in_array($package->type(), ['artifact', 'path'], true)) {
            if ($scheme !== null) {
                throw new \InvalidArgumentException(sprintf('Dist URL %s is not allowed for %s package', $distUrl, $package->type()));
            }

            return;
        }

        // with the slashes: to PHP "http:/../../etc/passwd" is a path on this server
        if (preg_match('#^https?://[^/?\#]#i', $distUrl) !== 1) {
            throw new \InvalidArgumentException(sprintf('Dist URL %s is not allowed, only http(s) URLs can be used', $distUrl));
        }
    }

    /**
     * The token must not leave the provider, and at the provider it must not fetch
     * anything but the repository this package was imported from - it can read every
     * repository of its owner, and the URL is written by whoever can push a tag.
     */
    private function isProviderUrl(Package $package, string $distUrl): bool
    {
        $scheme = strtolower((string) \parse_url($distUrl, \PHP_URL_SCHEME));
        $host = strtolower((string) \parse_url($distUrl, \PHP_URL_HOST));
        $port = \parse_url($distUrl, \PHP_URL_PORT);
        $path = strtolower(rawurldecode((string) \parse_url($distUrl, \PHP_URL_PATH)));

        if (preg_match('#(^|/)\.{1,2}(/|$)|//|\\\\#', $path) === 1) {
            return false;
        }

        switch ($package->type()) {
            case 'github-oauth':
                if ($scheme !== 'https' || $port !== null || $host !== 'api.github.com') {
                    return false;
                }

                foreach ($this->repositoryNames($package, Metadata::GITHUB_REPO_NAME) as $repository) {
                    if (strpos($path, '/repos/'.$repository.'/zipball/') === 0) {
                        return true;
                    }
                }

                return false;
            case 'bitbucket-oauth':
                if ($scheme !== 'https' || $port !== null || $host !== 'bitbucket.org') {
                    return false;
                }

                foreach ($this->repositoryNames($package, Metadata::BITBUCKET_REPO_NAME) as $repository) {
                    if (strpos($path, '/'.$repository.'/get/') === 0) {
                        return true;
                    }
                }

                return false;
            case 'gitlab-oauth':
                $gitlabScheme = strtolower((string) \parse_url($this->gitlabUrl, \PHP_URL_SCHEME));

                // <gitlab>/api/v4/projects/<group>/<project>/repository/archive.zip, where
                // GitLab itself may be installed under a path of its own
                return $host !== ''
                    && $host === strtolower((string) \parse_url($this->gitlabUrl, \PHP_URL_HOST))
                    && $port === \parse_url($this->gitlabUrl, \PHP_URL_PORT)
                    && ($scheme === 'https' || $scheme === $gitlabScheme)
                    && preg_match('#^(.*)/api/v4/projects/(.+)/repository/archive\.zip$#', $path, $match) === 1
                    && in_array(trim($match[1].'/'.$match[2], '/'), $this->repositoryNames($package, null), true);
            default:
                return false;
        }
    }

    /**
     * Lower case "owner/repository" names an imported package goes by: the one in its
     * repository URL, which is where Composer reads it from and what the dist URL is
     * built of, and the one the provider gave at import. They differ after the
     * repository was renamed and the URL of the package edited to follow.
     *
     * @return string[]
     */
    private function repositoryNames(Package $package, ?string $metadataKey): array
    {
        $path = trim((string) \parse_url($package->repositoryUrl(), \PHP_URL_PATH), '/');
        $names = [strtolower((string) preg_replace('#\.git$#i', '', $path))];

        if ($metadataKey !== null) {
            try {
                $names[] = strtolower(trim((string) $package->metadata($metadataKey), '/'));
            } catch (\RuntimeException $exception) {
                // imported before the name was kept
            }
        }

        return array_values(array_unique(array_filter($names, static fn (string $name): bool => $name !== '')));
    }

    private function getGitlabUrl(): string
    {
        $port = (string) \parse_url($this->gitlabUrl, \PHP_URL_PORT);
        if ($port !== '') {
            $port = ':'.$port;
        }

        return \parse_url($this->gitlabUrl, \PHP_URL_HOST).$port;
    }

    private function createIO(Package $package): BufferIO
    {
        $io = new BufferIO('', OutputInterface::VERBOSITY_VERY_VERBOSE);

        if ($package->type() === 'github-oauth') {
            $io->setAuthentication('github.com', $this->accessToken($package), 'x-oauth-basic');
        }

        if ($package->type() === 'gitlab-oauth') {
            $io->setAuthentication($this->getGitlabUrl(), $this->accessToken($package), 'oauth2');
        }

        if ($package->type() === 'bitbucket-oauth') {
            $io->setAuthentication('bitbucket.org', 'x-token-auth', $this->accessToken($package));
        }

        return $io;
    }

    private function accessToken(Package $package): string
    {
        return $package->oauthToken()->accessToken($this->tokenRefresher);
    }

    private function createConfig(Package $package, IOInterface $io): Config
    {
        unset(Config::$defaultRepositories['packagist.org']);
        $config = Factory::createConfig($io);
        $config->merge([
            'repositories' => [
                [
                    'type' => strpos($package->type(), '-oauth') !== false ? 'vcs' : $package->type(),
                    'url' => $package->repositoryUrl(),
                ],
            ],
        ]);
        if ($package->type() === 'gitlab-oauth') {
            $config->merge([
                'config' => [
                    'gitlab-domains' => [$this->getGitlabUrl()],
                ],
            ]);
        }

        return $config;
    }
}
