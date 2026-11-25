# Guzzle Integration

> **Using Laravel's HTTP Client (`Http::...`)?**
> See [docs/http-client.md](http-client.md) for the bundled `HttpClientServiceProvider`, which automatically registers retry middleware, auth token injection, passive TLS certificate expiry monitoring, and Error Reporting telemetry globally for Laravel's HTTP Client.

This package provides the following Guzzle middleware:

* [GuzzleRetryMiddleware](guzzle.md#guzzleretrymiddleware)
* [AuthTokenMiddleware](guzzle.md#authtokenmiddleware)
* [TlsCertificateMonitorMiddleware](guzzle.md#tlscertificatemonitormiddleware)

### Custom Handler Stack

To provide simple configuration, you can use our custom handler stack, that will include both of those middleware with sane defaults:

```php
use GuzzleHttp\Client;
use AffordableMobiles\GServerlessSupportLaravel\Integration\Guzzle\HandlerStack;
use AffordableMobiles\GServerlessSupportLaravel\Integration\Guzzle\GuzzleRetryMiddleware;

$stack  = HandlerStack::create();
$client = new Client([
    'handler' => $stack,
]);
```

### Middleware Injection via OpenTelemetry

For situations where you want to enable this middleware without making code changes (beyond including the authentication map array in your `config` directory), it is possible to automatically inject the middleware into any usage of Guzzle, via OpenTelemetry's [hook](../src/AffordableMobiles/GServerlessSupportLaravel/Trace/Instrumentation/Guzzle/GuzzleInstrumentation.php#L80).

To enable this:

* Specify the environment variable `INJECT_GUZZLE_MIDDLEWARE=true`
* Ensure `extension=opentelemetry.so` is in `php.ini`
* Ensure you are running on App Engine or Cloud Run (the trace hooks aren't active otherwise).

## GuzzleRetryMiddleware

[GuzzleRetryMiddleware](../src/AffordableMobiles/GServerlessSupportLaravel/Integration/Guzzle/GuzzleRetryMiddleware.php) will automatically retry requests (using 0-indexed Google [Exponential Backoff](https://github.com/googleapis/google-cloud-php/blob/main/Core/src/ExponentialBackoff.php#L154) by default, or configurable fixed/callback millisecond delays via `retry_delay_ms`) that fail due to network-layer connection establishment failures (supports integer, fractional, and sub-second `connect_timeout` values such as `1.5` or `0.5`).

### Example Usage

```php
use GuzzleHttp\Client;
use GuzzleHttp\HandlerStack;
use AffordableMobiles\GServerlessSupportLaravel\Integration\Guzzle\GuzzleRetryMiddleware;

$stack = HandlerStack::create();
$stack->push(GuzzleRetryMiddleware::factory(), 'retry');

$client = new Client([
    'handler'            => $stack,
    'max_retry_attempts' => 2, // default 4 if unspecified
]);

$res = $client->get('https://example-api.appspot.com/tasks/list');

// Fast fail-over profile for latency-sensitive interactive requests (e.g. 1.5s connect_timeout + single 150ms retry):
$res = $client->post('https://api.example.com/lookup', [
    'connect_timeout'    => 1.5,
    'timeout'            => 2.0,
    'max_retry_attempts' => 1,
    'retry_delay_ms'     => 150, // fixed ms (or callable(int $count, ?ResponseInterface $res): float|int)
]);

// or to disable retries for a specific request...
$res = $client->get('https://example-api.appspot.com/tasks/list', [
    'retry_enabled' => false, // default true
]);
```

## AuthTokenMiddleware

[AuthTokenMiddleware](../src/AffordableMobiles/GServerlessSupportLaravel/Auth/Token/Middleware/AuthTokenMiddleware.php) provides a Guzzle compatible middleware that will inject Google IAP compatible OIDC tokens, Google OAuth2 tokens, OAuth 2.0 (RFC 6749 / RFC 7523), OAuth 1.0a TBA (RFC 5849), or custom API keys into outbound requests.

> **Full Documentation**: See [docs/guzzle-auth.md](guzzle-auth.md) for detailed configuration, RFC standards, Keyless JWT signing with Google IAM, and per-request overrides.

Once enabled, it looks for an "auth" value in the client options:
* `google_oidc` for IAP compatible OIDC tokens.
* `google_oauth2` for Google APIs compatible OAuth2 tokens.
* `google_dynamic` (default if unspecified) to call a closure to determine the authentication type (see [Dynamic example](guzzle-auth.md#dynamic-example) below).

When using OIDC tokens, either via `google_oidc` or `google_dynamic`, a closure is consulted for the audience value (see examples below).

### Example Usage

By default, when using `AuthTokenMiddleware::factory()`, the middleware is configured for you automatically based on finding an audience mapping array (via Laravel's `config(...)` system, with `gserverlesssupport.auth.middleware.audience_map_location` containing the `config(...)` path to the actual mapping array itself), and will inject authentication into any requests that match entries in that domain mapping array.

In `config/gserverlesssupport.php`, define the Laravel `config(...)` path to use for finding the audience mapping array, e.g.:
```php
return [
    'auth' => [
        'middleware' => [
            'audience_map_location' => 'auth.middleware.audience',
        ],
    ],
];
```

And following the above configured path, an example of the audience mapping array in `config/auth.php`:
```php
return [
    ...

    'middleware' => [
        'audience' => [
            // Standard exact hostname mapping
            'api.example.com'                   => '111111-aaaaaaaaa.apps.googleusercontent.com',
            'example-api.appspot.com'           => '222222-bbbbbbbbb.apps.googleusercontent.com',

            // OAuth2 token injection
            'storage.googleapis.com'            => 'oauth2',

            // Path-specific audience mapping (highest specificity wins)
            'service.internal.net/v1/*'         => 'v1-audience.apps.googleusercontent.com',
            'service.internal.net/v2/*'         => 'v2-audience.apps.googleusercontent.com',
            'service.internal.net'              => 'default-audience.apps.googleusercontent.com',

            // Wildcard host mapping
            '*.cloudfunctions.net'              => 'cloudfunctions-audience.apps.googleusercontent.com',
            '*.internal.net'                    => 'internal-audience.apps.googleusercontent.com',

            // Or nested path mapping per host
            'microservice.internal.net' => [
                '/admin/*'                      => 'admin-audience.apps.googleusercontent.com',
                '*'                             => 'general-audience.apps.googleusercontent.com',
            ],
        ],
    ],
];
```

Then when used with Guzzle, if the request destination domain matches something in the audience mapping array, authentication will automatically be injected into the outbound request, e.g.:

```php
use GuzzleHttp\Client;
use GuzzleHttp\HandlerStack;
use AffordableMobiles\GServerlessSupportLaravel\Auth\Token\Middleware\AuthTokenMiddleware;

$stack = HandlerStack::create();
$stack->push(AuthTokenMiddleware::factory(), 'auth_token');

$client = new Client([
    'handler' => $stack,
]);

$res = $client->get('https://example-api.appspot.com/tasks/list');
```

## TlsCertificateMonitorMiddleware

[TlsCertificateMonitorMiddleware](../src/AffordableMobiles/GServerlessSupportLaravel/Integration/Guzzle/TlsCertificateMonitorMiddleware.php) passively monitors remote TLS certificate expiration dates during normal HTTPS handshakes (via libcurl `CURLOPT_CERTINFO`), emitting structured warning logs when a certificate is approaching expiry.

Inspections are throttled per `host:port` (default 6 hours) so `CURLOPT_CERTINFO` is only enabled on cache misses, and thresholds are lifetime-aware (`min(warning_days, cert_lifetime * lifetime_fraction)`) to avoid false positives on short-lived automated certificates.

### Example Usage

```php
use GuzzleHttp\Client;
use GuzzleHttp\HandlerStack;
use AffordableMobiles\GServerlessSupportLaravel\Integration\Guzzle\TlsCertificateMonitorMiddleware;

$stack = HandlerStack::create();
$stack->push(TlsCertificateMonitorMiddleware::factory([
    'warning_days'           => 6,
    'lifetime_fraction'      => 0.25,
    'check_interval_seconds' => 21600,
]), 'tls_monitor');

$client = new Client([
    'handler' => $stack,
]);

$res = $client->get('https://api.example.com/status');

// Or disable monitoring for a single request:
$res = $client->get('https://api.example.com/status', [
    'tls_monitor_enabled' => false,
]);
```
