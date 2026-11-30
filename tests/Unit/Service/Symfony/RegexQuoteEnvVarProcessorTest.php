<?php

declare(strict_types=1);

namespace Buddy\Repman\Tests\Unit\Service\Symfony;

use Buddy\Repman\Service\Symfony\RegexQuoteEnvVarProcessor;
use PHPUnit\Framework\TestCase;

final class RegexQuoteEnvVarProcessorTest extends TestCase
{
    /**
     * @dataProvider separatorProvider
     */
    public function testValueMatchesOnlyItself(string $separator, string $notMatching): void
    {
        $pattern = (new RegexQuoteEnvVarProcessor())->getEnv('regex_quote', 'SEPARATOR', static fn (string $name): string => $separator);

        // the way the router and the firewall request matcher use it
        self::assertSame(1, preg_match('{^acme'.$pattern.'repo$}', 'acme'.$separator.'repo'));
        self::assertSame(0, preg_match('{^acme'.$pattern.'repo$}', 'acme'.$notMatching.'repo'));
    }

    /**
     * @return array<string,string[]>
     */
    public function separatorProvider(): array
    {
        return [
            'dot' => ['.', '-'],
            'dash' => ['-', '.'],
            'two dashes' => ['--', '-'],
            'caret' => ['^', '.'],
            'bracket' => [']', '.'],
            'dot and dash' => ['.-', 'x-'],
            'brace' => ['}', '.'],
        ];
    }

    public function testProvidedTypes(): void
    {
        self::assertSame(['regex_quote' => 'string'], RegexQuoteEnvVarProcessor::getProvidedTypes());
    }
}
