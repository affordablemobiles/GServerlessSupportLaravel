# Laravel HTTP Client Integration

`HttpClientServiceProvider` provides unified Google Serverless integration for Laravel's native HTTP Client (`Illuminate\Support\Facades\Http`).

It bundles core outbound HTTP operational concerns into a single opt-in service provider:

1. **Global Default Options**: Applies shared timeouts, TLS verification, and `CURLOPT_RESOLVE` overrides across all `Http::` calls from `config/gserverlesssupport.php` (`http.options`).
2. **Automatic Connection Retries**: Automatically retries transient serverless TCP/TLS connect timeouts only by default (`retry_on_status => []`, `retry_on_timeout => true`) using exponential backoff with jitter (or configurable sub-second `retry_delay_ms`) via `GuzzleRetryMiddleware`, preventing multiplicative retries when combined with Laravel's `Http::retry()`. Explicit HTTP `429`/`503` exponential backoff is available per call site via `Http::exponentialRetry()`.
3. **Automated SRE Error Telemetry & Deduplication**: Intercepts outbound HTTP transport drops and upstream provider errors (5xx server outages and critical 4xx authorization/quota failures), reporting them directly to **Google Cloud Error Reporting** with zero-cardinality signatures while automatically registering exception deduplication on Laravel's exception handler.
4. **Convenience Macros**: Adds `Http::exponentialRetry()`, `Http::ping()`, `Response::xml()`, and `Response::sentHeader()`.

---

## Table of Contents

- [Quick Start](#quick-start)
- [Architecture & SRE Telemetry](#architecture--sre-telemetry)
  - [The Operational Problem with Ad-Hoc Logging](#the-operational-problem-with-ad-hoc-logging)
  - [How Outbound Telemetry Works in Practice](#how-outbound-telemetry-works-in-practice)
  - [Google Cloud Error Reporting Aggregation Mechanics](#google-cloud-error-reporting-aggregation-mechanics)
  - [Automatic Exception Deduplication](#automatic-exception-deduplication)
- [Full Configuration Reference](#full-configuration-reference)
- [Egress Proxying Best Practices (`https_proxy` & `no_proxy`)](#egress-proxying-best-practices-https_proxy--no_proxy)
- [Development Overrides: DNS Resolution & TLS Verification](#development-overrides-dns-resolution--tls-verification)
- [Testing with `Http::fake()`](#testing-with-httpfake)
- [Convenience Macros](#convenience-macros)

---

## Quick Start

### Register the Service Provider

Add `HttpClientServiceProvider` to your application's providers list.

In Laravel 11/12 (`bootstrap/providers.php`):

```php
return [
    App\Providers\AppServiceProvider::class,
    // ...
    AffordableMobiles\GServerlessSupportLaravel\Http\HttpClientServiceProvider::class,
];
```

Once registered, all outbound requests executed via `Http::...` or `app(Illuminate\Http\Client\Factory::class)` automatically benefit from global options, retries, and error reporting telemetry.

---

## Architecture & SRE Telemetry

### The Operational Problem with Ad-Hoc Logging

In distributed serverless architectures, external API and microservice calls are frequent points of failure. Historically, applications handle outbound failures with ad-hoc logging:

1. **Invisible Outages in Error Tracking**: Google Cloud Error Reporting only ingests log entries with severity `ERROR`, `CRITICAL`, `ALERT`, or uncaught exception stack traces. `Log::warning()` entries are completely ignored.
2. **Alert Fragmentation**: If every client throws its own domain exception, Error Reporting creates a distinct, siloed error group for each exception class.
3. **Loss of Root-Cause Details**: Catching and throwing a generic domain exception strips the upstream diagnostic payload.

---

### How Outbound Telemetry Works in Practice

`OutboundHttpTelemetryListener` subscribes to Laravel's native HTTP client lifecycle events:

1. **Transport / Network Failures (`ConnectionException`)**:
   DNS lookup failures, cURL error 28 connect timeouts, TLS handshake failures (`cURL error 60`), and Cloud NAT port exhaustion report the sanitized `Illuminate\Http\Client\ConnectionException`.
2. **Transient Retries are Non-Disruptive**:
   When `GuzzleRetryMiddleware` retries a connection timeout and succeeds, **zero exceptions are reported to Error Reporting**. SRE is only alerted if the final retry attempt still fails.
3. **Remote Server Errors (`UpstreamServerException`)**:
   Upstream 500, 502, 503, and 504 errors report `UpstreamServerException`.
4. **Critical Authorization & Quota Errors (`UpstreamClientException`)**:
   By default, `401 Unauthorized`, `403 Forbidden`, and `429 Too Many Requests` are reported.

---

### Google Cloud Error Reporting Aggregation Mechanics

`UpstreamHttpException` structures its message for deterministic aggregation and delegates URL, body, and causal exception-chain redaction to `Security\Redaction\UrlRedactor` and `Security\Redaction\ExceptionRedactor` to redact sensitive URL credentials, path-embedded tokens, and query parameters:

```
[api.example.com] POST -> 503 Service Unavailable
URL: https://api.example.com/customers/12345/orders/ORD-98234-XYZ/status
Response summary:
{"error": "database_overloaded", "retry_after": 30}
```

- **Line 1 (Zero-Cardinality Signature)**: `[<host>] <METHOD> -> <status> <reason>`
- **Line 2 (Diagnostic URL)**: Sanitized request URL.
- **Line 3+ (Diagnostic Response Summary)**: Truncated, sanitized body summary up to 250 characters.

---

### Automatic Exception Deduplication

When telemetry is enabled, `HttpClientServiceProvider::boot()` automatically configures Laravel's `ExceptionHandler` with `dontReportDuplicates()` and a `dontReportWhen()` filter so domain exceptions that wrap an already-reported `RequestException` or `ConnectionException` (via `previous: $e`) are not reported a second time.

---

## Full Configuration Reference

In `config/gserverlesssupport.php`:

```php
'http' => [
    'options' => [
        'timeout'         => env('G_SERVERLESS_HTTP_TIMEOUT', 10),
        'connect_timeout' => env('G_SERVERLESS_HTTP_CONNECT_TIMEOUT', 2),
        'verify'          => env('G_SERVERLESS_HTTP_VERIFY', true),
        'resolve'         => array_filter(explode(',', (string) env('G_SERVERLESS_HTTP_RESOLVE', ''))),
    ],
    'retry' => [
        'enabled' => env('G_SERVERLESS_HTTP_RETRY_ENABLED', true),
        'options' => [
            // By default, global retries only recover from serverless TCP/TLS connect timeouts
            // so Laravel's Http::retry() never multiplies retries on HTTP 429/503 responses.
            // Use Http::exponentialRetry() for explicit per-call-site 429/503 backoff, or override below:
            'retry_on_status'  => [],
            'retry_on_timeout' => true,
            // Optional GuzzleRetryMiddleware overrides (also supported per-request via Http::withOptions([...])):
            // 'max_retry_attempts' => 2,
            // 'retry_delay_ms'     => 150, // Fixed ms or callable(int $count, ?ResponseInterface $res): float|int
            // 'max_retry_delay_ms' => 2000,
            // 'give_up_after_secs' => 10,
        ],
    ],
    'telemetry' => [
        'enabled'    => env('G_SERVERLESS_HTTP_TELEMETRY_ENABLED', true),
        'report_5xx' => env('G_SERVERLESS_HTTP_REPORT_5XX', true),
        'report_4xx' => [401, 403, 429],
        'hosts'      => [],
    ],
],
```

---

## Egress Proxying Best Practices (`https_proxy` & `no_proxy`)

```yaml
env_variables:
  https_proxy: 'http://172.20.250.10:3128'
  http_proxy: 'http://172.20.250.10:3128'
  no_proxy: '.googleapis.com,metadata.google.internal,169.254.169.254'
```

---

## Development Overrides: DNS Resolution & TLS Verification

Configure `'resolve'` and `'verify'` globally in `config/gserverlesssupport.php` under `'http.options'`.

---

## Testing with `Http::fake()`

Laravel's `Http::fake()` still dispatches `ResponseReceived` and `ConnectionFailed` lifecycle events. When `HttpClientServiceProvider` is registered, faked `5xx`, `401`/`403`/`429`, or connection-failure responses will trigger `OutboundHttpTelemetryListener` and write exception reports to your test logs.

Disable outbound HTTP telemetry in your application's `phpunit.xml` so unit and feature tests stay quiet:

```xml
<php>
    <env name="G_SERVERLESS_HTTP_TELEMETRY_ENABLED" value="false"/>
</php>
```

---

## Convenience Macros

### `Http::exponentialRetry(int $maxAttempts = 4, array $options = []): PendingRequest`
Explicitly opts a request (or pooled request) into `GuzzleRetryMiddleware` exponential backoff with `Retry-After` support and jitter for transient HTTP `503` / `429` responses and connect timeouts:

```php
$response = Http::exponentialRetry(3)->get('https://api.example.com/resource');

// With custom GuzzleRetryMiddleware options (caller options override defaults):
$response = Http::withToken($token)
    ->exponentialRetry(2, [
        'retry_on_status' => ['502', '503', '429'],
        'give_up_after_secs' => 15,
    ])
    ->get('https://api.example.com/resource');
```

Defaults to `retry_enabled => true`, `max_retry_attempts => $maxAttempts`, `retry_on_status => ['503', '429']`, and `retry_on_timeout => true`, and works seamlessly whether `gserverlesssupport.http.retry.enabled` is `true` or `false`.

### `Http::ping(string $url, int $timeout = 2): bool`
Performs a fast, non-redirecting GET request suitable for application health check probes.

### `Response::xml(int $options = LIBXML_NOCDATA | LIBXML_NONET): ?\SimpleXMLElement`
Parses XML response payloads directly, returning `null` on empty or malformed XML (mirroring `$response->json()` / `$response->object()`).

### `Response::sentHeader(string $name): ?string`
Returns the value of a header from the final PSR-7 request sent on the wire.
