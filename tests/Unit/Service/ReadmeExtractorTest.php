<?php

declare(strict_types=1);

namespace Buddy\Repman\Tests\Unit\Service;

use Buddy\Repman\Service\Dist;
use Buddy\Repman\Service\Dist\Storage;
use Buddy\Repman\Service\ReadmeExtractor;
use Buddy\Repman\Tests\Doubles\FakeDownloader;
use Buddy\Repman\Tests\MotherObject\PackageMother;
use League\Flysystem\Filesystem;
use League\Flysystem\Memory\MemoryAdapter;
use PHPUnit\Framework\TestCase;

final class ReadmeExtractorTest extends TestCase
{
    public function testHtmlFromReadmeIsNotPassedThrough(): void
    {
        $readme = $this->extract(<<<'MD'
            # Title

            <script>fetch('/organization/buddy/token')</script>
            <img src=x onerror="alert(1)">

            Some <b onclick="alert(2)">bold</b> text and [a link](javascript:alert(3)).
            MD);

        self::assertStringContainsString('Title', $readme);
        self::assertStringContainsString('Some', $readme);
        self::assertStringNotContainsString('<script', $readme);
        self::assertStringNotContainsString('<img', $readme);
        self::assertStringNotContainsString('onerror', $readme);
        self::assertStringNotContainsString('onclick', $readme);
        self::assertStringNotContainsString('javascript:', $readme);
    }

    private function extract(string $markdown): string
    {
        $zipPath = sys_get_temp_dir().'/'.uniqid('repman-readme-', true).'.zip';
        $zip = new \ZipArchive();
        $zip->open($zipPath, \ZipArchive::CREATE);
        $zip->addFromString('README.md', $markdown);
        $zip->close();

        $filesystem = new Filesystem(new MemoryAdapter());
        $storage = new Storage(new FakeDownloader(), $filesystem);
        $dist = new Dist('buddy', 'buddy-works/alpha', '1.0.0.0', 'ac7dcaf888af2324cd14200769362129c8dd8550', 'zip');
        $filesystem->write($storage->filename($dist), (string) file_get_contents($zipPath));
        @unlink($zipPath);

        $package = PackageMother::withOrganization('vcs', 'https://github.com/buddy-works/alpha', 'buddy');
        (new ReadmeExtractor($storage))->extractReadme($package, $dist);

        return (string) $package->readme();
    }
}
