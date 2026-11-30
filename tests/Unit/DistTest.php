<?php

declare(strict_types=1);

namespace Buddy\Repman\Tests\Unit;

use Buddy\Repman\Service\Dist;
use PHPUnit\Framework\TestCase;

final class DistTest extends TestCase
{
    public function testVersionWithSlash(): void
    {
        $dist = new Dist('repo', 'package', 'dev-master/feature', '123456', 'zip');

        self::assertEquals(md5('dev-master/feature'), $dist->version());
    }

    public function testVersionDevMaster(): void
    {
        $dist = new Dist('repo', 'package', 'dev-master', '123456', 'zip');

        self::assertEquals('9999999-dev', $dist->version());
    }

    /**
     * @dataProvider unsafePartsProvider
     */
    public function testRejectsPartsThatEscapeDistDirectory(string $repo, string $package, string $version, string $ref, string $format): void
    {
        $this->expectException(\InvalidArgumentException::class);

        new Dist($repo, $package, $version, $ref, $format);
    }

    /**
     * @return array<string,string[]>
     */
    public function unsafePartsProvider(): array
    {
        return [
            'traversal in reference' => ['repo', 'vendor/package', '1.0.0.0', 'x/../../../../../victim/dist/victimco/secret-lib/1.1.0.0_abc', 'zip'],
            'slash in reference' => ['repo', 'vendor/package', '1.0.0.0', 'abc/def', 'zip'],
            'backslash in reference' => ['repo', 'vendor/package', '1.0.0.0', 'abc\\def', 'zip'],
            'null byte in reference' => ['repo', 'vendor/package', '1.0.0.0', "abc\0def", 'zip'],
            'traversal in type' => ['repo', 'vendor/package', '1.0.0.0', 'abc', 'zip/../../../victim/p/victimco/secret-lib.json'],
            'dots in type' => ['repo', 'vendor/package', '1.0.0.0', 'abc', '..'],
            'dots in version' => ['repo', 'vendor/package', '..', 'abc', 'zip'],
            'backslash in version' => ['repo', 'vendor/package', '1.0\\..\\x', 'abc', 'zip'],
            'traversal in package' => ['repo', '../other/package', '1.0.0.0', 'abc', 'zip'],
            'traversal in organization' => ['../victim', 'vendor/package', '1.0.0.0', 'abc', 'zip'],
            'slash in organization' => ['victim/dist', 'vendor/package', '1.0.0.0', 'abc', 'zip'],
        ];
    }
}
