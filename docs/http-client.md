# Laravel HTTP Client Integration

`HttpClientServiceProvider` provides unified Google Serverless integration for Laravel's native HTTP Client (`Illuminate\Support\Facades\Http`).

It bundles core outbound HTTP operational concerns into a single opt-in service provider:

1. **Global Default Options**: Applies shared timeouts, TLS verification, and `CURLOPT_RESOLVE` overrides across all `Http::` calls from `config/gserverlesssupport.php` (`http.options`).
2. **Automatic Connection Retries**: Automatically retries transient serverless TCP/TLS connect timeouts only by default (`retry_on_status => []`, `retry_on_timeout => true`) using exponential backoff with jitter (or configurable sub-second `retry_delay_ms`) via `GuzzleRetryMiddleware`, preventing multiplicative retries when combined with Laravel's `Http::retry()`. Explicit HTTP `429`/`503` exponential backoff is available per call site via `Http::exponentialRetry()`.
3. **Pluggable Outbound Authentication**: Automatically injects Google IAP/OIDC, Google OAuth2, OAuth 2.0, OAuth 1.0a TBA, WSSE, Payload Signatures, mTLS, or API keys based on your declarative `http.auth.hosts` map via `AuthTokenMiddleware`.
4. **Passive TLS Certificate Expiry Monitoring**: Passively inspects remote server certificate chains during normal HTTPS handshakes (via libcurl `CURLOPT_CERTINFO`) with zero active probing, instance-scoped throttling, and lifetime-aware thresholds via `TlsCertificateMonitorMiddleware`.
5. **Automated SRE Error Telemetry & Deduplication**: Intercepts outbound HTTP transport drops and upstream provider errors (5xx server outages and critical 4xx authorization/quota failures), reporting them directly to **Google Cloud Error Reporting** with zero-cardinality signatures while automatically registering exception deduplication on Laravel's exception handler.
6. **Native `Http`-Backed `SoapClient` & WS-Trust STS**: Routes SOAP 1.1 and 1.2 calls through Laravel's HTTP Client pipeline with fluent SOAP header builders, WS-Trust SAML token exchange (`WsTrustAuthenticator`), and `Http::fake()` support.
7. **Convenience Macros**: Adds `Http::exponentialRetry()`, `Http::withOutboundAuth()`, `Http::withClientCert()`, `Http::soap()`, `Http::ping()`, `Response::xml()`, and `Response::sentHeader()`.

---

## Table of Contents

- [Quick Start](#quick-start)
- [Architecture & SRE Telemetry](#architecture--sre-telemetry)
  - [The Operational Problem with Ad-Hoc Logging](#the-operational-problem-with-ad-hoc-logging)
  - [How Outbound Telemetry Works in Practice](#how-outbound-telemetry-works-in-practice)
  - [Google Cloud Error Reporting Aggregation Mechanics](#google-cloud-error-reporting-aggregation-mechanics)
  - [Automatic Exception Deduplication](#automatic-exception-deduplication)
- [Passive TLS Certificate Expiry Monitoring](#passive-tls-certificate-expiry-monitoring)
  - [Lifetime-Aware Thresholds (Short-Lived Certs)](#lifetime-aware-thresholds-short-lived-certs)
  - [Structured Log Payload & Alerting](#structured-log-payload--alerting)
- [Outbound Authentication & The 4-Tier Configuration Architecture](#outbound-authentication--the-4-tier-configuration-architecture)
- [Full Configuration Reference](#full-configuration-reference)
- [SOAP Client Support](#soap-client-support)
  - [Basic Usage](#basic-usage)
  - [Fluent SOAP Headers & WSSE UsernameToken](#fluent-soap-headers--wsse-usernametoken)
  - [WS-Trust STS SAML Authentication](#ws-trust-sts-saml-authentication)
  - [With Mutual TLS (mTLS)](#with-mutual-tls-mtls)
  - [Inspecting Sent HTTP Headers](#inspecting-sent-http-headers)
  - [Transport Exceptions vs SOAP Faults](#transport-exceptions-vs-soap-faults)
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

## Passive TLS Certificate Expiry Monitoring

`TlsCertificateMonitorMiddleware` passively inspects the peer's X.509 certificate chain during normal outbound HTTPS requests — **without active probing or extra network connections**.

- **Zero Steady-State Overhead**: Each `host:port` is throttled using an in-process map backed by the `instance-scoped` cache store (default `21600` seconds / 6 hours). On cache hits (~99.9% of requests), `CURLOPT_CERTINFO` is not even enabled.
- **Keep-Alive & Test Safe**: When libcurl reuses an existing keep-alive TLS socket or when `Http::fake()` is active, `certinfo` is empty and the middleware safely no-ops without marking the host as checked (so the next fresh handshake is still inspected).
- **Per-Request Opt-Out**: Pass `'tls_monitor_enabled' => false` in request options to skip monitoring for a specific request.

### Lifetime-Aware Thresholds (Short-Lived Certs)

To avoid alert fatigue as public certificate lifetimes shorten (e.g. 47-day certificates or 6-day short-lived ACME certificates that renew close to expiry), the warning threshold is computed as:

$$\text{threshold} = \min(\text{warning\_days},\ \text{cert\_lifetime} \times \text{lifetime\_fraction})$$

With the defaults (`warning_days = 6`, `lifetime_fraction = 0.25`):
- **Standard certificates (30–398 days)**: Warns when `<= 6` days remain (covering weekends and bank holidays).
- **Short-lived certificates (e.g. 6-day ACME)**: Warns when `<= 1.5` days (36 hours) remain.
- Set `'lifetime_fraction' => null` to enforce a strict fixed `warning_days` threshold.

### Structured Log Payload & Alerting

When a leaf or intermediate certificate is within the threshold, the middleware emits a structured `WARNING` log (which does not pollute Cloud Error Reporting) that you can turn into a Cloud Logging log-based metric or alert policy (`jsonPayload.context.event="tls_certificate_expiring"`):

```json
{
  "message": "[api.example.com:443] TLS certificate expiring soon (4.5 days remaining)",
  "context": {
    "event": "tls_certificate_expiring",
    "tls_host": "api.example.com",
    "tls_port": 443,
    "tls_chain_index": 0,
    "tls_cert_subject": "CN=api.example.com",
    "tls_cert_issuer": "CN=Example CA",
    "tls_starts_at": "2026-08-01T00:00:00+00:00",
    "tls_expires_at": "2026-11-30T00:00:00+00:00",
    "tls_days_remaining": 4.5,
    "tls_lifetime_days": 121.0,
    "tls_threshold_days": 6
  }
}
```

---

## Outbound Authentication & The 4-Tier Configuration Architecture

`HttpClientServiceProvider` seamlessly integrates `AuthTokenMiddleware` with Laravel's `Http` client:

1. **Tier 1 (Global Declarative Map)**: In `config/gserverlesssupport.php` under `http.auth.hosts` (with legacy `config/auth.php` `middleware.audience` merged behind it as a `@deprecated` fallback until Laravel 14).
2. **Tier 2 (Request-Scoped Runtime Registry)**: Via `OutboundAuth::registerForRequest('api.partner.com/*', $config)`.
3. **Tier 3 (Scoped Http Client Macros)**: Via `Http::macro('partnerClient', fn () => Http::withOutboundAuth(...))`.
4. **Tier 4 (Per-Request DTOs)**: Directly inline via `Http::withOutboundAuth(OutboundAuth::...)`.

> **Full Authentication Documentation:**
> See **[docs/guzzle-auth.md](guzzle-auth.md)** for comprehensive guides on all drivers, `{uuid}` dynamic headers, mTLS, and keyless IAM/KMS JWT signing.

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
    'tls_monitor' => [
        'enabled'                => env('G_SERVERLESS_HTTP_TLS_MONITOR_ENABLED', true),
        'warning_days'           => (float) env('G_SERVERLESS_HTTP_TLS_MONITOR_WARNING_DAYS', 6),
        'lifetime_fraction'      => (float) env('G_SERVERLESS_HTTP_TLS_MONITOR_LIFETIME_FRACTION', 0.25),
        'check_interval_seconds' => (int) env('G_SERVERLESS_HTTP_TLS_MONITOR_CHECK_INTERVAL', 21600),
        'check_chain'            => env('G_SERVERLESS_HTTP_TLS_MONITOR_CHECK_CHAIN', true),
        'log_level'              => env('G_SERVERLESS_HTTP_TLS_MONITOR_LOG_LEVEL', 'warning'),
        'log_channel'            => env('G_SERVERLESS_HTTP_TLS_MONITOR_LOG_CHANNEL'),
        'hosts'                  => [],
    ],
    'telemetry' => [
        'enabled'    => env('G_SERVERLESS_HTTP_TELEMETRY_ENABLED', true),
        'report_5xx' => env('G_SERVERLESS_HTTP_REPORT_5XX', true),
        'report_4xx' => [401, 403, 429],
        'hosts'      => [],
    ],
    'auth' => [
        'enabled' => env('G_SERVERLESS_HTTP_AUTH_ENABLED', true),
        'hosts'   => [],
    ],
],
```

---

## SOAP Client Support

The package provides a native, `Http`-backed SOAP client (`AffordableMobiles\GServerlessSupportLaravel\Http\Soap\SoapClient`) extending PHP's core `\SoapClient`.

### Basic Usage

```php
use Illuminate\Support\Facades\Http;

$client = Http::soap('https://ws.example.com/service.wsdl', [
    'soap_version' => SOAP_1_1,
    'compression'  => SOAP_COMPRESSION_ACCEPT | SOAP_COMPRESSION_GZIP,
]);

$response = $client->GetAddressDetails(['postcode' => 'DE1 1AA']);
```

### Fluent SOAP Headers & WSSE UsernameToken

Use `withSoapHeader()`, `withSoapHeaders()`, or `withWsseUsernameToken()` to attach SOAP envelope headers fluently. Associative array values in `withSoapHeader()` are automatically resolved via `HeaderValueResolver` (supporting `'{uuid}'`, `'{iso8601}'`, and `Closure`s) and wrapped in `\SoapVar(..., XSD_ANYTYPE)`:

```php
$client = Http::soap($wsdlPath)
    ->withSoapHeader('http://xmlns.partner.com/header', 'Header', [
        'source'          => 'ONLINE',
        'transactionId'   => '{uuid}',
        'sourceTimestamp' => '{iso8601}',
    ])
    ->withWsseUsernameToken(
        username: config('services.partner.username'),
        password: config('services.partner.password'),
        digest: true,
    );
```

### WS-Trust STS SAML Authentication

When a SOAP provider uses an OASIS WS-Trust Security Token Service (STS) to issue `<wsse:Security>` SAML assertions (`AffordableMobiles\GServerlessSupportLaravel\Http\Soap\WsTrustAuthenticator`):

```php
use AffordableMobiles\GServerlessSupportLaravel\Http\Auth\OutboundAuth;

$client = Http::withOutboundAuth(OutboundAuth::wsTrust(
        stsUrl: 'https://sts.partner.com/SecurityTokenService',
        tokenType: 'http://xmlns.partner.com/token/type/organisation',
        claims: ['PBID' => 'PARTNER', 'BID' => 'PARTNER'],
        stsWsdl: resource_path('wsdl/ws-trust-1.4-concrete.wsdl'),
        cert: config('services.partner.cert_pem'),
    ))
    ->soap($serviceWsdl)
    ->withSoapHeader('http://xmlns.partner.com/header', 'Header', [
        'source'        => 'ONLINE',
        'transactionId' => '{uuid}',
    ]);

$result = $client->GetRetentionEligibility($body);
```

### With Mutual TLS (mTLS)

```php
$client = Http::withClientCert(
        cert: config('services.partner.cert_pem'),
        key: config('services.partner.key_pem'),
        certPassword: config('services.partner.cert_pass'),
        inMemory: true, // Uses CURLOPT_SSLCERT_BLOB (no disk I/O)
    )
    ->timeout(30)
    ->soap($wsdlUrl, ['soap_version' => SOAP_1_2]);
```

### Inspecting Sent HTTP Headers

To read back an HTTP header (such as an auto-generated `{uuid}` correlation header) that was sent on the last SOAP request:

```php
$correlationId = $client->getLastRequestHeader('X-Client-Transaction-ID');
```

### Transport Exceptions vs SOAP Faults

```php
use AffordableMobiles\GServerlessSupportLaravel\Http\Soap\Exceptions\SoapTransportException;

try {
    $response = $client->PerformOperation($request);
} catch (SoapTransportException $e) {
    // Upstream network failure, DNS error, or non-SOAP HTTP 502/503/504 gateway crash
    Log::error('SOAP transport failed: ' . $e->getMessage());
} catch (\SoapFault $e) {
    // Application-level SOAP Fault returned by remote endpoint
    Log::warning('SOAP fault returned: ' . $e->getMessage());
}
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
