<?php

declare(strict_types=1);

namespace AffordableMobiles\GServerlessSupportLaravel\Integration\HttpClient\Support;

use Illuminate\Support\Str;
use Psr\Http\Message\RequestInterface;

class HeaderValueResolver
{
    /**
     * Resolve a static string, Closure/callable, or config:cache-safe placeholder
     * ('{uuid}', '{ulid}', '{timestamp}', '{iso8601}') per outbound request.
     */
    public static function resolve(mixed $value, ?RequestInterface $request = null): string
    {
        if (\is_callable($value) && !\is_string($value)) {
            return (string) $value($request);
        }

        if (\is_string($value)) {
            return match ($value) {
                '{uuid}'      => (string) Str::uuid(),
                '{ulid}'      => (string) Str::ulid(),
                '{timestamp}' => (string) time(),
                '{iso8601}'   => gmdate('Y-m-d\TH:i:s\Z'),
                default       => $value,
            };
        }

        return (string) $value;
    }

    /**
     * @param array<string,mixed> $headers
     *
     * @return array<string,string>
     */
    public static function resolveAll(array $headers, ?RequestInterface $request = null): array
    {
        $resolved = [];
        foreach ($headers as $name => $value) {
            $resolved[$name] = self::resolve($value, $request);
        }

        return $resolved;
    }
}
