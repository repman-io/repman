<?php

declare(strict_types=1);

namespace Buddy\Repman\Tests\Unit\Service\Downloader;

use Buddy\Repman\Service\Downloader\ReactDownloader;
use Buddy\Repman\Service\Downloader\RefusedUrlException;
use Munus\Control\Option;
use PHPUnit\Framework\TestCase;
use Symfony\Component\Process\Process;

final class ReactDownloaderTest extends TestCase
{
    private static ?Process $serverProcess = null;
    private static string $serverAddress = '';
    private string $server = '';

    public static function setUpBeforeClass(): void
    {
        $socket = stream_socket_server('tcp://127.0.0.1:0');
        self::assertIsResource($socket);
        $address = (string) stream_socket_get_name($socket, false);
        fclose($socket);

        self::$serverProcess = new Process([PHP_BINARY, '-S', $address, __DIR__.'/../../../Resources/downloader/router.php']);
        self::$serverProcess->start();
        self::$serverAddress = $address;

        for ($attempt = 0; $attempt < 100; ++$attempt) {
            $connection = @fsockopen('127.0.0.1', (int) substr($address, (int) strrpos($address, ':') + 1));
            if (is_resource($connection)) {
                fclose($connection);

                return;
            }
            usleep(50000);
        }

        self::fail('Test HTTP server did not start: '.self::$serverProcess->getErrorOutput());
    }

    public static function tearDownAfterClass(): void
    {
        if (self::$serverProcess !== null) {
            self::$serverProcess->stop(0);
            self::$serverProcess = null;
        }
    }

    protected function setUp(): void
    {
        $this->server = 'http://'.self::$serverAddress;
    }

    /**
     * @param Option<resource> $stream
     */
    private function read(Option $stream): ?string
    {
        $resource = $stream->getOrNull();

        return is_resource($resource) ? (string) stream_get_contents($resource) : null;
    }

    public function testSuccessDownload(): void
    {
        $packages = __DIR__.'/../../../Resources/packages.json';

        self::assertIsResource((new ReactDownloader())->getContents($packages)->getOrNull());
    }

    public function testFailedDownload(): void
    {
        self::assertTrue(Option::none()->equals(
            (new ReactDownloader())->getContents('/tmp/not-exists')
        ));
    }

    /**
     * @dataProvider streamWrapperUrlProvider
     */
    public function testRefusesStreamWrappersOtherThanHttp(string $url): void
    {
        self::assertTrue(Option::none()->equals(
            (new ReactDownloader())->getContents($url)
        ));
    }

    /**
     * @return array<string,string[]>
     */
    public function streamWrapperUrlProvider(): array
    {
        $packages = (string) realpath(__DIR__.'/../../../Resources/packages.json');

        return [
            'file' => ['file://'.$packages],
            'uppercase file' => ['FILE://'.$packages],
            'compress.zlib' => ['compress.zlib://'.$packages],
            'php filter' => ['php://filter/read=string.toupper/resource='.$packages],
            'data' => ['data://text/plain;base64,SGVsbG8='],
            'data without slashes' => ['data:text/plain;base64,SGVsbG8='],
            'glob' => ['glob://'.dirname($packages).'/*'],
            'null byte' => [$packages."\0.zip"],
            'http scheme without slashes' => ['http:/../../../../../../../../..'.$packages],
            'https scheme without slashes' => ['https:'.$packages],
            'http scheme with one slash' => ['http:/'.$packages],
            'http scheme without host' => ['http:///'.$packages],
        ];
    }

    public function testFollowsRedirect(): void
    {
        $downloader = new ReactDownloader(['127.0.0.1']);

        foreach ([$this->server.'/file', '/file', 'file', '/dir/my file.zip'] as $location) {
            self::assertSame('content', $this->read($downloader->getContents($this->server.'/redirect?to='.urlencode($location))), $location);
        }
    }

    public function testFollowsRedirectThatOnlyChangesQuery(): void
    {
        self::assertSame('signed content', $this->read((new ReactDownloader(['127.0.0.1']))->getContents($this->server.'/archive/pkg.zip')));
    }

    public function testSendsHostNameAlthoughItConnectsToResolvedAddress(): void
    {
        $url = str_replace('127.0.0.1', 'localhost', $this->server);

        self::assertSame(
            'authorization=none host='.parse_url($url, PHP_URL_HOST).':'.parse_url($url, PHP_URL_PORT),
            $this->read((new ReactDownloader(['localhost']))->getContents($url.'/headers'))
        );
    }

    public function testBodyOfRedirectWithoutLocationIsNotTheFile(): void
    {
        self::assertNull($this->read((new ReactDownloader(['127.0.0.1']))->getContents($this->server.'/no-location')));
    }

    public function testGivesUpOnRedirectLoop(): void
    {
        $this->expectException(RefusedUrlException::class);
        $this->expectExceptionMessage('Too many redirects');

        (new ReactDownloader(['127.0.0.1']))->getContents($this->server.'/loop');
    }

    /**
     * @dataProvider forbiddenRedirectProvider
     */
    public function testDoesNotFollowRedirectOutOfHttpOrToInternalAddress(string $location): void
    {
        $location = str_replace(['%port%', '%file%'], [(string) parse_url($this->server, PHP_URL_PORT), (string) realpath(__DIR__.'/../../../Resources/packages.json')], $location);

        $this->expectException(RefusedUrlException::class);

        (new ReactDownloader(['127.0.0.1']))->getContents($this->server.'/redirect?to='.urlencode($location));
    }

    /**
     * @return array<string,string[]>
     */
    public function forbiddenRedirectProvider(): array
    {
        return [
            'local file' => ['file://%file%'],
            'stream wrapper' => ['php://filter/resource=%file%'],
            'loopback by name' => ['http://localhost:%port%/file'],
            'loopback by other address' => ['http://127.0.0.2:%port%/file'],
            'loopback as number' => ['http://2130706433:%port%/file'],
            'loopback over ipv6' => ['http://[::1]:%port%/file'],
            'loopback as mapped ipv6' => ['http://[::ffff:127.0.0.1]:%port%/file'],
            'cloud metadata' => ['http://169.254.169.254/latest/meta-data/'],
        ];
    }

    /**
     * @dataProvider internalUrlProvider
     */
    public function testDoesNotRequestInternalAddress(string $url): void
    {
        $url = str_replace('%port%', (string) parse_url($this->server, PHP_URL_PORT), $url);

        $this->expectException(RefusedUrlException::class);

        (new ReactDownloader())->getContents($url);
    }

    /**
     * @return array<string,string[]>
     */
    public function internalUrlProvider(): array
    {
        return [
            'loopback' => ['http://127.0.0.1:%port%/file'],
            'loopback by name' => ['http://localhost:%port%/file'],
            'unspecified address' => ['http://0.0.0.0:%port%/file'],
            'loopback as compatible ipv6' => ['http://[::127.0.0.1]:%port%/file'],
            'link-local ipv6' => ['http://[fe80::1]/file'],
            'metadata: link-local' => ['http://169.254.169.254/latest/meta-data/'],
            'metadata: alibaba' => ['http://100.100.100.200/latest/meta-data/'],
            'metadata: 192.0.0.192' => ['http://192.0.0.192/latest/'],
            'metadata: aws ipv6' => ['http://[fd00:ec2::254]/latest/meta-data/'],
            'metadata through nat64' => ['http://[64:ff9b::a9fe:a9fe]/latest/meta-data/'],
            'metadata through 6to4' => ['http://[2002:a9fe:a9fe::1]/latest/meta-data/'],
        ];
    }

    /**
     * Not connected to, but not a refusal either: DNS may simply have failed this time,
     * and callers handle a download that did not work.
     */
    public function testHostThatDoesNotResolveIsFailedDownload(): void
    {
        self::assertTrue(Option::none()->equals((new ReactDownloader())->getContents('http://no-such-host.invalid/file')));
    }

    /**
     * ip6-localhost is in /etc/hosts of most systems and not in DNS. Where it stands for
     * ::1 only, the lookup done here finds nothing and the download just fails; where it
     * also stands for 127.0.0.1, it is found and refused. Either way it is not fetched,
     * while the system resolver, left to itself, would have connected to the server.
     */
    public function testNameOnlyTheSystemResolverKnowsIsNotFetched(): void
    {
        $url = 'http://ip6-localhost:'.parse_url($this->server, PHP_URL_PORT).'/file';

        try {
            $contents = (new ReactDownloader())->getContents($url);
        } catch (RefusedUrlException $exception) {
            self::assertStringContainsString('internal address', $exception->getMessage());

            return;
        }

        self::assertTrue(Option::none()->equals($contents));
    }

    /**
     * @dataProvider allowedHostSpellingProvider
     */
    public function testAllowedInternalHostCanBeWrittenWithPortOrBrackets(string $entry): void
    {
        $entry = str_replace('%port%', (string) parse_url($this->server, PHP_URL_PORT), $entry);

        self::assertSame('content', $this->read((new ReactDownloader([$entry]))->getContents($this->server.'/file')));
    }

    /**
     * @return array<string,string[]>
     */
    public function allowedHostSpellingProvider(): array
    {
        return [
            'host' => ['127.0.0.1'],
            'host with port' => ['127.0.0.1:%port%'],
            'in brackets' => ['[127.0.0.1]'],
            'in brackets with port' => ['[127.0.0.1]:%port%'],
            'with spaces and upper case' => [' 127.0.0.1 '],
        ];
    }

    /**
     * @dataProvider redirectHeadersProvider
     *
     * @param string[] $expected
     */
    public function testAuthorizationOnRedirect(array $expected, string $from, string $to): void
    {
        $method = new \ReflectionMethod(ReactDownloader::class, 'headersForRedirect');
        $method->setAccessible(true);

        self::assertSame($expected, $method->invoke(new ReactDownloader(), $from, $to, ['Authorization: Bearer secret', 'Accept: */*']));
    }

    /**
     * @return array<string,array{0:string[],1:string,2:string}>
     */
    public function redirectHeadersProvider(): array
    {
        $all = ['Authorization: Bearer secret', 'Accept: */*'];
        $stripped = ['Accept: */*'];

        return [
            'same origin' => [$all, 'https://gitlab.example.com/a', 'https://gitlab.example.com/b'],
            'default port added' => [$all, 'https://gitlab.example.com/a', 'https://gitlab.example.com:443/b'],
            'default port dropped' => [$all, 'http://gitlab.example.com:80/a', 'http://gitlab.example.com/b'],
            'other port' => [$stripped, 'https://gitlab.example.com/a', 'https://gitlab.example.com:8443/b'],
            'downgrade' => [$stripped, 'https://gitlab.example.com/a', 'http://gitlab.example.com/b'],
            'other host' => [$stripped, 'https://gitlab.example.com/a', 'https://cdn.example.com/b'],
            'github to its download host' => [$all, 'https://api.github.com/repos/a/b/zipball/c', 'https://codeload.github.com/a/b/legacy.zip/c'],
            'github to its download host, default port' => [$all, 'https://api.github.com/repos/a/b/zipball/c', 'https://codeload.github.com:443/a/b/legacy.zip/c'],
            'github to its download host over http' => [$stripped, 'https://api.github.com/repos/a/b/zipball/c', 'http://codeload.github.com/a/b/legacy.zip/c'],
            'github elsewhere' => [$stripped, 'https://api.github.com/repos/a/b/zipball/c', 'https://attacker.example/c'],
        ];
    }

    public function testRefusalNamesTheReason(): void
    {
        $this->expectException(RefusedUrlException::class);
        $this->expectExceptionMessage('is an internal address (169.254.169.254)');

        (new ReactDownloader())->getContents('http://169.254.169.254/latest/meta-data/');
    }

    public function testKeepsAuthorizationOnlyForSameOrigin(): void
    {
        $downloader = new ReactDownloader(['127.0.0.1', 'localhost']);
        $headers = ['Authorization: Bearer secret'];
        $otherHost = str_replace('127.0.0.1', 'localhost', $this->server);

        self::assertStringStartsWith('authorization=Bearer secret ', (string) $this->read($downloader->getContents($this->server.'/headers', $headers)));
        self::assertStringStartsWith('authorization=Bearer secret ', (string) $this->read($downloader->getContents($this->server.'/redirect?to=/headers', $headers)));
        self::assertStringStartsWith('authorization=none ', (string) $this->read($downloader->getContents($this->server.'/redirect?to='.urlencode($otherHost.'/headers'), $headers)));
    }

    public function testNotFoundHandlerAfterRedirect(): void
    {
        $this->expectException(\LogicException::class);

        (new ReactDownloader(['127.0.0.1']))->getContents($this->server.'/redirect?to=/missing', [], function (): void {throw new \LogicException('Not found'); });
    }

    public function testNotFoundHandler(): void
    {
        $this->expectException(\LogicException::class);

        (new ReactDownloader())->getContents('https://repman.io/not-exist', [], function (): void {throw new \LogicException('Not found'); });
    }

    public function testLastModified(): void
    {
        $downloader = new ReactDownloader();
        $downloader->getLastModified('https://repman.io', function (int $timestamp): void {
            self::assertTrue($timestamp > 0);
        });
        $downloader->getLastModified('/tmp/not-exists', function (int $timestamp): void {
            throw new \LogicException('Should not happen');
        });
        $downloader->run();
    }

    /**
     * @doesNotPerformAssertions
     */
    public function testAsyncContent(): void
    {
        $downloader = new ReactDownloader();
        $downloader->getAsyncContents('https://repman.io', [], function ($stream): void {
            $meta = stream_get_meta_data($stream);
            self::assertTrue($meta['uri'] === 'https://repman.io');
        });
        $downloader->getAsyncContents('/tmp/not-exists', [], function ($stream): void {
            throw new \LogicException('Should not happen');
        });
        $downloader->run();
    }
}
