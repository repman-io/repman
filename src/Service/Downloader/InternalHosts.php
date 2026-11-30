<?php

declare(strict_types=1);

namespace Buddy\Repman\Service\Downloader;

/**
 * Which hosts are the server Repman runs on, or next to it: loopback, link-local and
 * the metadata services of cloud providers. Requests made on behalf of a package author
 * do not go there, unless the configuration vouches for the host.
 */
final class InternalHosts
{
    /** @var string[] */
    private array $vouchedFor = [];

    /**
     * @param array<int,string|null> $vouchedFor hosts that may be requested although they are
     *                                           (or resolve to) an internal address
     */
    public function __construct(array $vouchedFor = [])
    {
        foreach ($vouchedFor as $host) {
            if (!is_string($host) || trim($host) === '') {
                continue;
            }

            // [::1], [::1]:8080 and host:8080 all mean the host, the port is not looked at
            $host = strtolower(trim($host));
            if (preg_match('#^\[([0-9a-f:.]+)\](:\d+)?$#', $host, $match) === 1) {
                $host = $match[1];
            } elseif (preg_match('#^([^:]+):\d+$#', $host, $match) === 1) {
                $host = $match[1];
            }

            $this->vouchedFor[] = $host;
        }
    }

    public function isVouchedFor(string $host): bool
    {
        return in_array(strtolower(trim($host, '[]')), $this->vouchedFor, true);
    }

    /**
     * @return string[] addresses of the host, none when it does not resolve
     */
    public function resolve(string $host): array
    {
        $host = strtolower(trim($host, '[]'));
        if (filter_var($host, FILTER_VALIDATE_IP) !== false) {
            return [$host];
        }

        // also understands the numeric spellings of an address, 2130706433 or 0x7f.1
        $addresses = gethostbynamel($host);
        $addresses = $addresses === false ? [] : $addresses;
        $records = @dns_get_record($host, DNS_AAAA);
        foreach ($records === false ? [] : $records as $record) {
            if (isset($record['ipv6']) && is_string($record['ipv6'])) {
                $addresses[] = $record['ipv6'];
            }
        }

        return $addresses;
    }

    /**
     * @param string[]|null $addresses what the host resolved to, looked up when not given
     *
     * @return string|null the internal address the host stands for, null when there is
     *                     none or the host is vouched for
     */
    public function internalAddressOf(string $host, ?array $addresses = null): ?string
    {
        if ($this->isVouchedFor($host)) {
            return null;
        }

        foreach ($addresses ?? $this->resolve($host) as $address) {
            if ($this->isInternalAddress($address)) {
                return $address;
            }
        }

        return null;
    }

    /**
     * The server itself, link-local addresses and the metadata services of cloud
     * providers, also when they are wrapped in an IPv6 address. Private networks stay
     * reachable, a self-hosted GitLab usually lives in one.
     */
    public function isInternalAddress(string $address): bool
    {
        $packed = @inet_pton($address);
        if ($packed === false) {
            return true;
        }

        if (strlen($packed) === 16) {
            $embedded = null;
            if (substr($packed, 0, 12) === str_repeat("\0", 10)."\xff\xff" || substr($packed, 0, 12) === str_repeat("\0", 12)) {
                $embedded = substr($packed, 12); // ::ffff:a.b.c.d and ::a.b.c.d, the latter with :: and ::1
            } elseif (substr($packed, 0, 12) === "\0\x64\xff\x9b".str_repeat("\0", 8)) {
                $embedded = substr($packed, 12); // NAT64, 64:ff9b::/96
            } elseif (substr($packed, 0, 2) === "\x20\x02") {
                $embedded = substr($packed, 2, 4); // 6to4, 2002::/16
            }

            if ($embedded === null) {
                return (ord($packed[0]) === 0xFE && (ord($packed[1]) & 0xC0) === 0x80) // fe80::/10
                    || $packed === inet_pton('fd00:ec2::254'); // AWS metadata
            }

            $packed = $embedded;
        }

        [$a, $b, $c, $d] = array_map('ord', str_split((string) $packed));

        return $a === 0 || $a === 127 // this host
            || ($a === 169 && $b === 254) // link-local, metadata of AWS, GCP, Azure and others
            || ($a === 192 && $b === 0 && $c === 0) // IETF protocol assignments, .192 serves metadata on some clouds
            || [$a, $b, $c, $d] === [100, 100, 100, 200]; // Alibaba metadata
    }
}
