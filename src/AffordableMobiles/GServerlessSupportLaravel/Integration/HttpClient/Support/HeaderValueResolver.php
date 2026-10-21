<?php

declare(strict_types=1);

namespace AffordableMobiles\GServerlessSupportLaravel\Integration\HttpClient\Support;

use Illuminate\Support\Str;
use Psr\Http\Message\RequestInterface;

class HeaderValueResolver
{
    /**
     * Resolve a static string, multi-value header array, Closure/callable, or config:cache-safe placeholder
     * ('{uuid}', '{ulid}', '{timestamp}', '{iso8601}') per outbound request.
     *
     * @return array<int,string>|string
     */
    public static function resolve(mixed $value, ?RequestInterface $request = null): array|string
    {
        if (\is_callable($value) && !\is_string($value)) {
            $resolved = $value($request);

            if (\is_array($resolved)) {
                return array_values(array_map(
                    static fn (mixed $item): string => (string) self::resolveScalar($item, $request),
                    $resolved
                ));
            }

            return self::resolveScalar($resolved, $request);
        }

        if (\is_array($value)) {
            return array_values(array_map(
                static fn (mixed $item): string => (string) self::resolveScalar($item, $request),
                $value
            ));
        }

        return self::resolveScalar($value, $request);
    }

    /**
     * @param array<string,mixed> $headers
     *
     * @return array<string,array<int,string>|string>
     */
    public static function resolveAll(array $headers, ?RequestInterface $request = null): array
    {
        $resolved = [];
        foreach ($headers as $name => $value) {
            $resolved[$name] = self::resolve($value, $request);
        }

        return $resolved;
    }

    private static function resolveScalar(mixed $value, ?RequestInterface $request = null): string
    {
        if (\is_callable($value) && !\is_string($value)) {
            $value = $value($request);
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
}
