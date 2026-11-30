<?php

declare(strict_types=1);

namespace Buddy\Repman\Service\Downloader;

use Buddy\Repman\Kernel;
use Buddy\Repman\Service\Downloader;
use Clue\React\Mq\Queue;
use Munus\Control\Option;
use Psr\Http\Message\ResponseInterface;
use React\EventLoop\Loop;
use React\EventLoop\LoopInterface;
use React\Http\Browser;
use React\Promise\PromiseInterface;
use React\Socket\Connector;

final class ReactDownloader implements Downloader
{
    private LoopInterface $loop;
    private Browser $browser;
    private Queue $queue;
    private InternalHosts $internalHosts;

    private const MAX_REDIRECTS = 5;

    /**
     * Redirects to another host lose the Authorization header, with these exceptions:
     * GitHub answers a zipball request with a redirect to its download host.
     */
    private const CREDENTIAL_REDIRECTS = [
        'api.github.com' => ['codeload.github.com'],
        'github.com' => ['codeload.github.com'],
    ];

    /**
     * @param array<int,string|null> $allowedInternalHosts hosts that may be requested although they
     *                                                     are (or resolve to) an internal address
     */
    public function __construct(array $allowedInternalHosts = [])
    {
        $this->internalHosts = new InternalHosts($allowedInternalHosts);
        $this->loop = Loop::get();
        $this->browser = new Browser($this->loop, new Connector($this->loop, ['timeout' => 10]));
        $this->queue = new Queue(100, null, function (string $type, string $url, array $headers = []): PromiseInterface {
            return $this->browser->{$type}($url, array_merge($headers, ['User-Agent' => $this->userAgent()]));
        });
    }

    /**
     * @param string[] $headers
     *
     * @return Option<resource>
     */
    public function getContents(string $url, array $headers = [], callable $notFoundHandler = null): Option
    {
        if (!$this->isAllowedUrl($url)) {
            return Option::none();
        }

        $retries = 3;
        do {
            $stream = $this->open($url, $headers, $notFoundHandler);
            if ($stream !== null) {
                return Option::some($stream);
            }

            --$retries;
        } while ($retries > 0);

        return Option::none();
    }

    /**
     * Redirects are followed here and not by PHP, because PHP would follow them to any
     * host, the server's own and the cloud metadata address included, and would take
     * every request header along.
     *
     * @param string[] $headers
     *
     * @throws RefusedUrlException when the URL or a redirect target must not be requested
     *
     * @return resource|null null when the request failed and may be tried again
     */
    private function open(string $url, array $headers, ?callable $notFoundHandler)
    {
        for ($redirects = 0; $redirects <= self::MAX_REDIRECTS; ++$redirects) {
            if (!$this->isRemoteUrl($url)) {
                // only the URL the caller asked for may be a local path
                if ($redirects > 0) {
                    throw new RefusedUrlException(sprintf('Redirect to %s refused, only http(s) can be redirected to', $url));
                }

                $stream = @fopen($url, 'r');

                return $stream === false ? null : $stream;
            }

            $request = $this->prepareRequest($url, $headers);
            if ($request === null) {
                return null;
            }

            [$connectUrl, $context] = $request;
            $stream = @fopen($connectUrl, 'r', false, $context);
            if ($stream === false) {
                if (isset($http_response_header) && $this->getStatusCode($http_response_header) === 404 && $notFoundHandler !== null) {
                    $notFoundHandler();
                }

                return null;
            }

            $responseHeaders = stream_get_meta_data($stream)['wrapper_data'] ?? null;
            if (!is_array($responseHeaders) || !isset($responseHeaders[0]) || !is_string($responseHeaders[0])) {
                fclose($stream);

                return null;
            }

            $status = $this->getStatusCode($responseHeaders);
            if ($status < 300 || $status >= 400) {
                return $stream;
            }

            // from here on the body is that of a redirect and never the file asked for
            fclose($stream);
            $location = $this->getRedirectLocation($responseHeaders);
            if ($location === null) {
                return null;
            }

            $target = $this->resolveLocation($url, $location);
            $headers = $this->headersForRedirect($url, $target, $headers);
            $url = $target;
        }

        throw new RefusedUrlException(sprintf('Too many redirects, the last one to %s', $url));
    }

    /**
     * https://host and https://host:443 are the same place.
     */
    private function effectivePort(string $url): int
    {
        $port = parse_url($url, PHP_URL_PORT);
        if (is_int($port)) {
            return $port;
        }

        return strtolower((string) parse_url($url, PHP_URL_SCHEME)) === 'https' ? 443 : 80;
    }

    private function isRemoteUrl(string $url): bool
    {
        return preg_match('#^https?://[^/?\#]#i', $url) === 1;
    }

    /**
     * The host is resolved once, checked, and then that very address is connected to,
     * with the name sent along for virtual hosting and the TLS certificate. Otherwise
     * a name could resolve to a harmless address for the check and to another one for
     * the connection.
     *
     * @param string[] $headers
     *
     * @return array{0:string,1:resource}|null null when the host does not resolve
     */
    private function prepareRequest(string $url, array $headers): ?array
    {
        $parts = parse_url($url);
        if (!is_array($parts) || !isset($parts['scheme'], $parts['host'])) {
            throw new RefusedUrlException(sprintf('%s is not a valid URL', $url));
        }

        $host = strtolower(trim($parts['host'], '[]'));
        $address = $this->resolveAllowedAddress($host, $url);
        if ($address === '') {
            return null;
        }

        $http = ['follow_location' => 0];
        $requestHeaders = [sprintf('User-Agent: %s', $this->userAgent())];

        if ($address !== null && $address !== $host) {
            $requestHeaders[] = 'Host: '.$parts['host'].(isset($parts['port']) ? ':'.$parts['port'] : '');
            $url = strtolower($parts['scheme']).'://'
                .(isset($parts['user']) ? $parts['user'].(isset($parts['pass']) ? ':'.$parts['pass'] : '').'@' : '')
                .(strpos($address, ':') !== false ? '['.$address.']' : $address)
                .(isset($parts['port']) ? ':'.$parts['port'] : '')
                .($parts['path'] ?? '/')
                .(isset($parts['query']) ? '?'.$parts['query'] : '');
        }

        $http['header'] = array_merge($requestHeaders, $headers);

        return [$url, stream_context_create(['http' => $http, 'ssl' => ['peer_name' => $host]])];
    }

    /**
     * @return string|null the address to connect to; null to let PHP resolve the name
     *                     (only for a host the configuration vouches for); an empty string
     *                     when the host does not resolve
     */
    private function resolveAllowedAddress(string $host, string $url): ?string
    {
        $addresses = $this->internalHosts->resolve($host);
        if ($addresses === []) {
            // Nothing is connected to by name: a name only the system resolver knows
            // (ip6-localhost in /etc/hosts) would be reached without ever having been
            // looked at. But DNS also just fails at times, so this is a request that
            // did not work and may be tried again, not a refusal.
            return $this->internalHosts->isVouchedFor($host) ? null : '';
        }

        $internal = $this->internalHosts->internalAddressOf($host, $addresses);
        if ($internal !== null) {
            throw new RefusedUrlException(sprintf('%s refused, host %s is an internal address (%s). Add it to APP_DOWNLOADER_ALLOWED_INTERNAL_HOSTS if that is intended', $url, $host, $internal));
        }

        return $addresses[0];
    }

    /**
     * @param mixed[] $responseHeaders
     */
    private function getRedirectLocation(array $responseHeaders): ?string
    {
        foreach ($responseHeaders as $header) {
            if (is_string($header) && preg_match('{^Location:\s*(.*?)\s*$}i', $header, $match) === 1 && $match[1] !== '') {
                // sent unencoded by some servers, and understood by every browser
                return str_replace(' ', '%20', $match[1]);
            }
        }

        return null;
    }

    private function resolveLocation(string $url, string $location): string
    {
        if (preg_match('#^[a-z][a-z0-9+.\-]*:#i', $location) === 1) {
            return $location;
        }

        $parts = (array) parse_url($url);
        $scheme = $parts['scheme'] ?? 'http';
        if (strpos($location, '//') === 0) {
            return $scheme.':'.$location;
        }

        $origin = $scheme.'://'
            .(isset($parts['user']) ? $parts['user'].(isset($parts['pass']) ? ':'.$parts['pass'] : '').'@' : '')
            .($parts['host'] ?? '')
            .(isset($parts['port']) ? ':'.$parts['port'] : '');
        $path = $parts['path'] ?? '/';

        switch ($location[0]) {
            case '/':
                return $origin.$location;
            case '?':
                return $origin.$path.$location;
            case '#':
                return $origin.$path.(isset($parts['query']) ? '?'.$parts['query'] : '');
            default:
                return $origin.substr($path, 0, (int) strrpos($path, '/') + 1).$location;
        }
    }

    /**
     * @param string[] $headers
     *
     * @return string[]
     */
    private function headersForRedirect(string $from, string $to, array $headers): array
    {
        $fromHost = strtolower((string) parse_url($from, PHP_URL_HOST));
        $toHost = strtolower((string) parse_url($to, PHP_URL_HOST));
        $toScheme = strtolower((string) parse_url($to, PHP_URL_SCHEME));
        $toPort = $this->effectivePort($to);

        if ($fromHost === $toHost && strtolower((string) parse_url($from, PHP_URL_SCHEME)) === $toScheme && $this->effectivePort($from) === $toPort) {
            return $headers;
        }

        if ($toScheme === 'https' && $toPort === 443 && in_array($toHost, self::CREDENTIAL_REDIRECTS[$fromHost] ?? [], true)) {
            return $headers;
        }

        return array_values(array_filter($headers, static fn (string $header): bool => stripos($header, 'Authorization:') !== 0));
    }

    public function getAsyncContents(string $url, array $headers, callable $onFulfilled): void
    {
        ($this->queue)('get', $url, $headers)
            ->then(function (ResponseInterface $response) use ($onFulfilled): void {
                $stream = $response->getBody()->detach();
                if (!is_resource($stream)) {
                    return;
                }
                $onFulfilled($stream);
            });
    }

    /**
     * @param callable(int):void $onFulfilled
     */
    public function getLastModified(string $url, callable $onFulfilled): void
    {
        ($this->queue)('head', $url)->then(function (ResponseInterface $response) use ($onFulfilled): void {
            $lastModified = $response->getHeader('Last-Modified');
            if ($lastModified !== []) {
                $onFulfilled((int) strtotime($lastModified[0]));
            }
        });
    }

    public function run(): void
    {
        $this->loop->run();
    }

    /**
     * fopen() accepts every registered stream wrapper (file://, php://, phar://,
     * compress.zlib://, data:, ...), so only http(s) and plain local paths get through.
     */
    private function isAllowedUrl(string $url): bool
    {
        if (strpos($url, "\0") !== false) {
            return false;
        }

        if (preg_match('#^[a-z][a-z0-9+.\-]+:#i', $url) !== 1) {
            return true;
        }

        // "http:/../../etc/passwd" has the scheme, but to PHP it is a relative path
        return $this->isRemoteUrl($url);
    }

    private function userAgent(): string
    {
        return sprintf(
            'Repman/%s (%s; %s; %s)',
            Kernel::REPMAN_VERSION,
            php_uname('s'),
            php_uname('r'),
            'PHP '.PHP_MAJOR_VERSION.'.'.PHP_MINOR_VERSION.'.'.PHP_RELEASE_VERSION
        );
    }

    /**
     * @param mixed[] $headers
     */
    private function getStatusCode(array $headers): int
    {
        preg_match('{HTTP\/\S*\s(\d{3})}', $headers[0], $match);

        return (int) $match[1];
    }
}
