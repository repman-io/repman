<?php

declare(strict_types=1);

namespace Buddy\Repman\Service\Symfony;

use Symfony\Component\DependencyInjection\EnvVarProcessorInterface;

/**
 * %env(regex_quote:NAME)% - the value of NAME as a regular expression that matches
 * exactly that value. For settings that end up inside route requirements and firewall
 * host patterns, where "." would otherwise mean any character.
 */
final class RegexQuoteEnvVarProcessor implements EnvVarProcessorInterface
{
    public function getEnv(string $prefix, string $name, \Closure $getEnv): string
    {
        return preg_quote((string) $getEnv($name), '#');
    }

    /**
     * @return array<string,string>
     */
    public static function getProvidedTypes(): array
    {
        return ['regex_quote' => 'string'];
    }
}
