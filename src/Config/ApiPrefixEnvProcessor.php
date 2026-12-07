<?php

declare(strict_types=1);

namespace App\Config;

use PHPMD\Attribute\SuppressWarnings;
use PHPMD\Rule\UnusedFormalParameter;
use Symfony\Component\DependencyInjection\EnvVarProcessorInterface;

/**
 * The api_prefix env processor: %env(api_prefix:WOCHENEINKAUF_API_PREFIX)% is the
 * normalized API prefix, as a parameter for the route imports (plan decision 2).
 */
final class ApiPrefixEnvProcessor implements EnvVarProcessorInterface
{
    private const PREFIX = 'api_prefix';

    /** @return array<string, string> */
    public static function getProvidedTypes(): array
    {
        return [self::PREFIX => 'string'];
    }

    /** The interface passes the processor prefix; the value comes from the variable name alone. */
    #[SuppressWarnings(UnusedFormalParameter::class)]
    public function getEnv(string $prefix, string $name, \Closure $getEnv): mixed
    {
        $raw = $getEnv($name);

        return SettingsFactory::normalizePrefix(\is_string($raw) && $raw !== '' ? $raw : '/');
    }
}
