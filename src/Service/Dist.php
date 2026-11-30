<?php

declare(strict_types=1);

namespace Buddy\Repman\Service;

final class Dist
{
    private string $repo;
    private string $package;
    private string $version;
    private string $ref;
    private string $format;

    public function __construct(string $repo, string $package, string $version, string $ref, string $format)
    {
        $this->repo = $repo;
        $this->package = $package;
        $this->version = $version;
        $this->ref = $ref;
        $this->format = $format;

        // Every part ends up in a storage path shared by all organizations, and
        // version, ref and format come from the package author's composer.json.
        self::assertSafePathPart('organization', $repo, false);
        self::assertSafePathPart('package name', $package, true);
        self::assertSafePathPart('version', $this->version(), false);
        self::assertSafePathPart('reference', $ref, false);
        self::assertSafePathPart('type', $format, false);
    }

    private static function assertSafePathPart(string $name, string $value, bool $allowSlash): void
    {
        if (
            strpos($value, '..') !== false
            || strpos($value, '\\') !== false
            || strpos($value, "\0") !== false
            || (!$allowSlash && strpos($value, '/') !== false)
        ) {
            throw new \InvalidArgumentException(sprintf('Dist %s "%s" contains characters that are not allowed', $name, $value));
        }
    }

    public function repo(): string
    {
        return $this->repo;
    }

    public function package(): string
    {
        return $this->package;
    }

    public function version(): string
    {
        if (strpos($this->version, '/') !== false) {
            return md5($this->version);
        }

        if ($this->version === 'dev-master') {
            return '9999999-dev';
        }

        return $this->version;
    }

    public function ref(): string
    {
        return $this->ref;
    }

    public function format(): string
    {
        return $this->format;
    }
}
