# Outbound Authentication & Token Management

`AuthTokenMiddleware` provides unified, standards-compliant outbound authentication for both Guzzle and Laravel's HTTP Client (`Http::...`).

It supports Google IAP/OIDC, Google OAuth2, OAuth 2.0 (RFC 6749 / RFC 7523), OAuth 1.0a Token-Based Authentication (RFC 5849), OASIS WS-Trust 1.3/1.4 STS, OASIS X-WSSE, payload signing, mutual TLS (mTLS), and custom API keys.

---

## Table of Contents

- [Overview & Architecture](#overview--architecture)
- [Declarative Configuration](#declarative-configuration)
  - [Audience Map Location](#audience-map-location)
  - [URL & Path Matching with UriMatcher](#url--path-matching-with-urimatcher)
- [Supported Authentication Strategies](#supported-authentication-strategies)
  - [1. Google OIDC (IAP & Cloud Run)](#1-google-oidc-iap--cloud-run)
  - [2. Google OAuth2 (Google APIs)](#2-google-oauth2-google-apis)
  - [3. OAuth 2.0 Client Credentials (RFC 6749 §4.4)](#3-oauth-20-client-credentials-rfc-6749-44)
  - [4. OAuth 2.0 JWT Bearer (RFC 7523)](#4-oauth-20-jwt-bearer-rfc-7523)
  - [5. OAuth 2.0 Password (RFC 6749 §4.3)](#5-oauth-20-password-rfc-6749-43)
  - [6. OAuth 2.0 Refresh Token (RFC 6749 §6)](#6-oauth-20-refresh-token-rfc-6749-6)
  - [7. OAuth 1.0a Token-Based Authentication (RFC 5849)](#7-oauth-10a-token-based-authentication-rfc-5849)
  - [8. API Key & Multi-Header / Body Injection](#8-api-key--multi-header--body-injection)
  - [9. HTTP Basic Auth (Standard & Pre-Encoded)](#9-http-basic-auth-standard--pre-encoded)
  - [10. X-WSSE UsernameToken (PasswordDigest)](#10-x-wsse-usernametoken-passworddigest)
  - [11. Request Payload & Body Signature (HMAC / RSA)](#11-request-payload--body-signature-hmac--rsa)
  - [12. Client Certificates (mTLS) & Composable Auth](#12-client-certificates-mtls--composable-auth)
  - [13. OASIS WS-Trust 1.3 / 1.4 STS (SOAP SAML Token Exchange)](#13-oasis-ws-trust-13--14-sts-soap-saml-token-exchange)
- [Dynamic Per-Request Headers & Sent Header Inspection](#dynamic-per-request-headers--sent-header-inspection)
- [Keyless JWT Signing Architecture](#keyless-jwt-signing-architecture)
  - [Tier 1 (Recommended): Google IAM signBlob + Public JWKS](#tier-1-recommended-google-iam-signblob--public-jwks)
  - [Tier 2: Google Cloud KMS Asymmetric Signing](#tier-2-google-cloud-kms-asymmetric-signing)
  - [Tier 3: In-Memory OpenSSL PEM Key](#tier-3-in-memory-openssl-pem-key)
- [Token Caching & Lifecycle](#token-caching--lifecycle)
  - [Collision-Free Caching](#collision-free-caching)
  - [Dynamic TTL & Safety Margin](#dynamic-ttl--safety-margin)
  - [Automatic 401 Re-Authentication Retry](#automatic-401-re-authentication-retry)
- [Configuration Architecture: The 4 Tiers](#configuration-architecture-the-4-tiers)
- [Exception Hierarchy & SRE Visibility](#exception-hierarchy--sre-visibility)

---

## Overview & Architecture

Outbound authentication operates as a pluggable strategy pipeline implementing `RequestAuthenticatorInterface`:

```
Outbound HTTP Request
         │
         ▼
[ AuthTokenMiddleware ]
         │
         ├─► Per-Request 'outbound_auth' Option (OutboundAuth DTO) ──► Uses Specified Authenticator
         │
         └─► Default Dynamic Resolution (UriMatcher)
                   │
                   ├─► Match Request-Scoped Registry (OutboundAuth::registerForRequest)
                   ├─► Match Global Host + Path Pattern (config/gserverlesssupport.php http.auth.hosts)
                   ├─► Fallback to Wildcards (*.internal.net)
                   └─► Auto-Detect Cloud Functions (scheme://host/path OIDC)
```

Requests can be configured either **declaratively** via your application's audience configuration map, or **imperatively per-request** using the `OutboundAuth` helper class.

---

## Declarative Configuration

### Declarative Host Profiles (`config/gserverlesssupport.php`)

By default, `AuthTokenMiddleware::factory()` reads declarative host/path authentication profiles from `config/gserverlesssupport.php` under `http.auth.hosts`:

```php
// config/gserverlesssupport.php
'http' => [
    'auth' => [
        'enabled' => env('G_SERVERLESS_HTTP_AUTH_ENABLED', true),
        'hosts'   => [
            'api.partner.com' => [
                'driver'        => 'oauth2_client_credentials',
                'token_url'     => 'https://auth.partner.com/oauth/token',
                'client_id'     => env('PARTNER_CLIENT_ID'),
                'client_secret' => env('PARTNER_CLIENT_SECRET'),
            ],
        ],
    ],
],
```

> **Legacy Backwards Compatibility (`@deprecated`)**: For existing applications, `config('auth.middleware.audience')` (via `gserverlesssupport.auth.middleware.audience_map_location`) is still automatically merged **behind** `config('gserverlesssupport.http.auth.hosts')` so new config wins on conflict. The `config/auth.php` path is `@deprecated` and scheduled for removal in Laravel 14.

Original legacy location example:

In `config/gserverlesssupport.php`, configure the config path pointing to your audience mapping array:

```php
return [
    'auth' => [
        'middleware' => [
            'audience_map_location' => 'auth.middleware.audience',
        ],
    ],
];
```

### URL & Path Matching with UriMatcher

In `config/gserverlesssupport.php` (under `http.auth.hosts`), define your domain and path authentication profiles. `AffordableMobiles\GServerlessSupportLaravel\Http\Support\UriMatcher` resolves configurations using specificity precedence:

1. Exact Host + Exact Path (`api.example.com/v1/checkout`)
2. Exact Host + Wildcard Path (`api.example.com/v1/*`)
3. Exact Host Catch-All (`api.example.com`)
4. Wildcard Host + Path (`*.internal.net/v1/*`)
5. Wildcard Host Catch-All (`*.internal.net`)
6. Global Catch-All (`*`)

---

## Supported Authentication Strategies

### 1. Google OIDC (IAP & Cloud Run)

Injects OpenID Connect ID tokens issued by Google metadata server for authenticating against IAP-secured applications or Cloud Run services.

```php
// config/gserverlesssupport.php -> 'http.auth.hosts'
'hosts' => [
    // Standard string syntax
    'service.example.com' => '123456789-abcdef.apps.googleusercontent.com',

    // Or explicit driver syntax
    'secure.example.com' => [
        'driver'   => 'google_oidc',
        'audience' => '123456789-abcdef.apps.googleusercontent.com',
    ],
],
```

### 2. Google OAuth2 (Google APIs)

Injects Google OAuth2 access tokens for Google APIs (e.g. Cloud Storage, BigQuery).

```php
// config/gserverlesssupport.php -> 'http.auth.hosts'
'hosts' => [
    'storage.googleapis.com' => 'oauth2',
],
```

### 3. OAuth 2.0 Client Credentials (RFC 6749 §4.4)

Exchanges client credentials at an external authorization server for an access token.

```php
'api.example.com' => [
    'driver'        => 'oauth2_client_credentials',
    'token_url'     => 'https://auth.example.com/oauth/v2/token',
    'client_id'     => env('EXAMPLE_CLIENT_ID'),
    'client_secret' => env('EXAMPLE_CLIENT_SECRET'),
    'scope'         => 'read write',
    'auth_method'   => 'client_secret_basic', // 'client_secret_basic', 'client_secret_post', 'client_secret_json', or 'client_secret_query'
    'extra_resource_headers' => [
        'X-Client-ID'             => env('EXAMPLE_CLIENT_ID'),
        'X-Client-Transaction-ID' => '{uuid}', // Fresh UUID per outbound request!
    ],
],
```

### 4. OAuth 2.0 JWT Bearer (RFC 7523)

Generates and signs a JSON Web Token assertion and exchanges it for an access token at the authorization server.

```php
'partner.example.com' => [
    'driver'     => 'oauth2_jwt_bearer',
    'token_url'  => 'https://auth.partner.example.com/oauth2/token',
    'grant_type' => 'client_credentials', // sends client_assertion
    'basic_auth' => env('PARTNER_BASIC_AUTH'), // optional [username, password]
    'signer'     => [
        'driver'          => 'iam',
        'service_account' => 'integration@my-gcp-project.iam.gserviceaccount.com',
    ],
    'claims' => [
        'iss' => 'my-app@my-gcp-project.iam.gserviceaccount.com',
        'sub' => 'my-client-id',
        'aud' => 'https://auth.partner.example.com',
    ],
    'extra_resource_headers' => [
        'X-Vendor-Client-ID'      => env('PARTNER_CLIENT_ID'),
        'x-client-transaction-id' => '{uuid}',
    ],
],
```

### 5. OAuth 2.0 Password (RFC 6749 §4.3)

Resource Owner Password Credentials Grant with credential-isolated caching.

```php
'api.example.com' => [
    'driver'        => 'oauth2_password',
    'token_url'     => 'https://auth.example.com/oauth/token',
    'client_id'     => env('EXAMPLE_CLIENT_ID'),
    'client_secret' => env('EXAMPLE_CLIENT_SECRET'),
    'username'      => env('EXAMPLE_USERNAME'),
    'password'      => env('EXAMPLE_PASSWORD'),
],
```

### 6. OAuth 2.0 Refresh Token (RFC 6749 §6)

Exchanges a refresh token for an access token, with support for rotation callbacks.

```php
'ads.example.com' => [
    'driver'             => 'oauth2_refresh_token',
    'token_url'          => 'https://login.example.com/oauth2/v2.0/token',
    'client_id'          => env('ADS_CLIENT_ID'),
    'client_secret'      => env('ADS_CLIENT_SECRET'),
    'refresh_token'      => env('ADS_REFRESH_TOKEN'),
    // Note: Use an invokable class name or [Class, method] in config files to support `config:cache`!
    'on_token_refreshed' => App\Auth\AdsTokenRefreshedHandler::class,
],
```

### 7. OAuth 1.0a Token-Based Authentication (RFC 5849)

Per-request HMAC-SHA256 signature generation for Token-Based Authentication (such as ERP RESTlets). Automatically detected when `consumer_key` and `token_id` are present in a host configuration.

```php
'*.restlets.example.com' => [
    'driver'           => 'oauth1_tba',
    'consumer_key'     => env('ERP_CONSUMER_KEY'),
    'consumer_secret'  => env('ERP_CONSUMER_SECRET'),
    'token_id'         => env('ERP_TOKEN_ID'),
    'token_secret'     => env('ERP_TOKEN_SECRET'),
    'realm'            => env('ERP_ACCOUNT_ID'),
    'signature_method' => 'HMAC-SHA256',
],
```

#### RFC 5849 Parameter Normalization
- **Signature Base String (§3.4.1.3)**: Includes the request HTTP method, normalized URL, all query string parameters (`?script=...&deploy=...`), and OAuth parameters.
- **Authorization Header (§3.5.1)**: Emits only `realm` and `oauth_*` parameters in the header. **Query parameters remain in the URL query string and are not duplicated in the header.**

### 8. API Key & Multi-Header / Body Injection

Injects static API keys or multiple custom headers into requests, or passes keys via query string or form body:

```php
// Standard single header:
'api.thirdparty.com' => [
    'driver' => 'api_key',
    'key'    => env('THIRDPARTY_API_KEY'),
    'name'   => 'X-API-Key',
    'in'     => 'header',
],

// Multi-header authentication:
'api.multiheader.com' => [
    'driver'        => 'api_key',
    'key'           => env('PRIMARY_SUBSCRIPTION_KEY'),
    'name'          => 'Ocp-Apim-Subscription-Key',
    'extra_headers' => [
        'X-Tenant-Id'      => env('PARTNER_TENANT_ID'),
        'X-Correlation-Id' => '{uuid}',
    ],
],

// Injected into form body:
'api.sms.com' => [
    'driver' => 'api_key',
    'key'    => env('SMS_API_KEY'),
    'name'   => 'apiKey',
    'in'     => 'form_params',
],
```

### 9. HTTP Basic Auth (Standard & Pre-Encoded)

Supports username and password, as well as pre-encoded base64 tokens:

```php
// Standard username & password:
'legacy.service.com' => [
    'driver'   => 'basic',
    'username' => env('SERVICE_USERNAME'),
    'password' => env('SERVICE_PASSWORD'),
],

// Pre-encoded base64 string from Secret Manager:
'api.partner.com' => [
    'driver'   => 'basic',
    'username' => env('PRE_ENCODED_BASIC_TOKEN'), // e.g. base64(apiKey:secret)
],
```

### 10. X-WSSE UsernameToken (PasswordDigest)

Implements the OASIS WS-Security REST profile, generating a random 32-character nonce, ISO-8601 timestamp, and SHA-1 password digest per request:

```php
'api.marketing.com' => [
    'driver'   => 'wsse',
    'username' => env('MARKETING_API_USER'),
    'secret'   => env('MARKETING_API_SECRET'),
],
```

### 11. Request Payload & Body Signature (HMAC / RSA)

Computes a cryptographic signature over the outgoing request body (and an optional timestamp header) using either HMAC-SHA256, OpenSSL RSA keys, or Cloud KMS:

```php
// HMAC-SHA256 signature over request body:
'api.webhook.com' => [
    'driver'      => 'payload_signature',
    'key'         => env('WEBHOOK_HMAC_SECRET'),
    'header_name' => 'hmac-signature',
    'algorithm'   => 'sha256',
],

// Asymmetric RSA signature over timestamp + body with custom separator:
'partner.ecom.com' => [
    'driver'           => 'payload_signature',
    'key'              => env('ECOM_RSA_PRIVATE_KEY'),
    'header_name'      => 'x-signature',
    'timestamp_header' => 'x-timestamp',
    'body_separator'   => '|',
    'signer_type'      => 'openssl',
    'extra_headers'    => [
        'x-partner-id' => 'my-partner-id',
    ],
],
```

### 12. Client Certificates (mTLS) & Composable Auth

`MtlsAuthenticator` and `AffordableMobiles\GServerlessSupportLaravel\Security\Certificates\CertificateMaterializer` provide two-tier client certificate support for serverless runtimes. Note that `OutboundAuth::fromConfig()` automatically detects `mtls` when `'cert'`, `'certificate'`, or `'mtls'` is present without an explicit `'driver'`.

#### Tier 1: In-Memory cURL Blobs (Preferred & Default)
In PHP 8.1+ with cURL 7.71.0+, cURL supports `CURLOPT_SSLCERT_BLOB` and `CURLOPT_SSLKEY_BLOB`. When secrets from Secret Manager are loaded as PEM strings in environment variables:
- `MtlsAuthenticator` injects the raw PEM strings directly into cURL in-memory.
- **Zero disk writes and zero temporary files**: Private keys never touch tmpfs or disk.

```php
'gateway.example.com' => [
    'cert'          => env('CLIENT_CERT_PEM'), // Auto-detected as 'mtls' driver!
    'key'           => env('CLIENT_KEY_PEM'),  // Optional if cert bundle contains private key
    'cert_password' => env('CLIENT_CERT_PASSWORD'),
],
```

#### Tier 2: Content-Addressed Disk Materialization (Fallback & External Clients)
If an existing file path is supplied (e.g. `resource_path('certs/client.pem')`), or if an external client requires a physical file on disk:
- `CertificateMaterializer::materializePem()` normalizes escaped newlines and writes the certificate atomically to `/tmp/cache/GServerlessSupportLaravel/certs/cert_<sha256>.pem` with `chmod 0600`.
- Because the file is content-addressed by its SHA-256 hash, thousands of requests across a serverless instance reuse the exact same file on disk, eliminating the `/tmp` file leaks caused by `tempnam()`.
- To force file materialization, pass `'in_memory' => false`.

For APIs that require **both** transport-level mTLS and application-layer auth (e.g. OAuth 2.0 or Basic Auth):

```php
'secure.partner.com' => [
    'driver'         => 'chain',
    'authenticators' => [
        [
            'driver' => 'mtls',
            'cert'   => env('PARTNER_CLIENT_CERT_PEM'),
            'key'    => env('PARTNER_PRIVATE_KEY_PEM'),
        ],
        [
            'driver'        => 'oauth2_client_credentials',
            'token_url'     => 'https://secure.partner.com/oauth/token',
            'client_id'     => env('PARTNER_CLIENT_ID'),
            'client_secret' => env('PARTNER_CLIENT_SECRET'),
        ],
    ],
],
```


---

### 13. OASIS WS-Trust 1.3 / 1.4 STS (SOAP SAML Token Exchange)

`AffordableMobiles\GServerlessSupportLaravel\Http\Soap\WsTrustAuthenticator` (`OutboundAuth::wsTrust()` / `'driver' => 'ws_trust'`) automates OASIS WS-Trust `Issue` (`RequestSecurityToken`) exchanges against a Security Token Service (STS), caches the resulting `<wsse:Security>` SAML assertion in `TokenCache`, and automatically injects it into the `<soap:Header>` of outgoing SOAP requests.

```php
'rig.partner.example.com' => [
    'driver'     => 'ws_trust',
    'sts_url'    => 'https://sts.partner.example.com/SecurityTokenService',
    'sts_wsdl'   => resource_path('wsdl/ws-trust-1.4-concrete.wsdl'), // Optional; omit for WSDL-less SOAP 1.1 RST POST
    'token_type' => 'http://xmlns.partner.example.com/token/type/organisation',
    'claims'     => [
        'PBID'         => 'PARTNER_PBID',
        'BID'          => 'PARTNER_BID',
        'DivisionName' => env('PARTNER_DIVISION'), // Empty/null claims are skipped automatically
    ],
    'cert'          => env('PARTNER_MTLS_CERT_PEM'), // Applied to both STS exchange and target SOAP call
    'cert_password' => env('PARTNER_MTLS_PASS'),
],
```

Or fluently per request:

```php
use AffordableMobiles\GServerlessSupportLaravel\Http\Auth\OutboundAuth;

$soap = Http::withOutboundAuth(OutboundAuth::wsTrust(
    stsUrl: $stsEndpoint,
    tokenType: 'http://xmlns.partner.example.com/token/type/organisation',
    claims: ['PBID' => 'PARTNER_PBID', 'BID' => 'PARTNER_BID'],
    stsWsdl: $stsWsdlPath,
    cert: $certPem,
))->soap($targetWsdlPath, ['location' => $targetEndpoint]);
```

---

## Dynamic Per-Request Headers & Sent Header Inspection

When external providers require fresh per-request correlation IDs or timestamps on both token requests and resource calls, `AffordableMobiles\GServerlessSupportLaravel\Http\Support\HeaderValueResolver` supports `config:cache`-safe placeholders as well as `Closure`s:

| Placeholder | Resolved Value Per Request |
|---|---|
| `'{uuid}'` | Fresh UUID v4 via `(string) Str::uuid()` |
| `'{ulid}'` | Fresh ULID via `(string) Str::ulid()` |
| `'{timestamp}'` | Current UNIX epoch seconds `(string) time()` |
| `'{iso8601}'` | UTC ISO-8601 timestamp `gmdate('Y-m-d\TH:i:s\Z')` |
| `Closure(RequestInterface)` | Invoked per outbound request with the PSR-7 request |

### Caller Header Preservation & Reading Sent Headers

1. **Caller Overrides Respected**: If calling code explicitly sets a header on a request (e.g. `Http::withHeaders(['x-client-transaction-id' => $myUuid])`), authenticators will **never** overwrite it.
2. **Inspecting Auto-Generated Headers**: Use `$response->sentHeader('x-client-transaction-id')` on Laravel `Response` objects, or `$soapClient->getLastRequestHeader('x-client-transaction-id')` on `SoapClient` instances (works seamlessly in both production and `Http::fake()` tests):

```php
$response = Http::post('https://api.partner.example.com/v1/orders', $payload);
$correlationId = $response->sentHeader('x-client-transaction-id');
```

---

## Extensibility: Custom Internal Drivers & Signers

To keep internal vendor protocols inside private repositories without polluting this public library, `GServerlessSupportLaravel` provides two extension seams:

### 1. Custom Authenticator Drivers (`OutboundAuth::extend()`)

In an application service provider:

```php
use AffordableMobiles\GServerlessSupportLaravel\Http\Auth\OutboundAuth;

// Register custom driver creator:
OutboundAuth::extend('my_custom_vendor', function (array $config) {
    return new MyCustomVendorAuthenticator(
        apiKey: $config['key'],
        secret: $config['secret'],
    );
});
```

### 2. Custom JWT Signers (`OutboundAuth::extendSigner()`)

```php
OutboundAuth::extendSigner('custom_hsm', function (array $signerConfig) {
    return new CustomHsmSigner($signerConfig['slot_id']);
});
```

---

## Keyless JWT Signing Architecture

For RFC 7523 JWT Bearer flows, `GServerlessSupportLaravel` supports three signing tiers:

### Tier 1 (Recommended): Google IAM signBlob + Public JWKS

**Zero Stored Private Keys**: The application runtime builds the unsigned JWT payload and delegates signing to the Google Cloud IAM Credentials API (`projects/-/serviceAccounts/{email}:signBlob`) via `IAMSigner` (routed through Laravel's `Http` client so `Http::fake()` works out of the box in unit tests).

1. Provision a dedicated Google Service Account for the integration: `integration-partner@my-project.iam.gserviceaccount.com`.
2. Grant your Cloud Run / App Engine runtime service account `roles/iam.serviceAccountTokenCreator` on that target service account.
3. Configure the signer in your audience profile:
   ```php
   'signer' => [
       'driver'          => 'iam',
       'service_account' => 'integration-partner@my-project.iam.gserviceaccount.com',
   ],
   ```
4. Provide the third party with Google's public JWKS endpoint:
   `https://www.googleapis.com/service_accounts/v1/metadata/jwk/{SERVICE_ACCOUNT_EMAIL}`

### Tier 2: Google Cloud KMS Asymmetric Signing

When a third party requires uploading a static public key (`.pem`) or registering a Certificate Signing Request (CSR):

```php
'signer' => [
    'driver'      => 'kms',
    'key_version' => 'projects/my-project/locations/europe-west1/keyRings/integrations/cryptoKeys/partner-key/cryptoKeyVersions/1',
],
```

### Tier 3: In-Memory OpenSSL PEM Key

If an encrypted or plain PEM private key must be loaded from Secret Manager or environment:

```php
'signer' => [
    'driver'      => 'openssl',
    'private_key' => env('PARTNER_PRIVATE_KEY_PEM'),
    'passphrase'  => env('PARTNER_KEY_PASSPHRASE'),
],
```

---

## Token Caching & Lifecycle

### Collision-Free Caching
Tokens are stored in the serverless instance-scoped cache (`/tmp/cache/GServerlessSupportLaravel`).
Cache keys are computed using a SHA-256 hash across all identity dimensions:
`outbound_token_<hash(driver, token_url, client_id, scopes, subject, user_hash)>`

### Dynamic TTL & Safety Margin
Tokens are cached with an expiry safety buffer (default `120` seconds) when the remaining lifetime exceeds the buffer:
$$\text{TTL} = \text{expires\_in} - \text{buffer\_seconds} \quad (\text{cached when } \text{TTL} > 0)$$

### Automatic 401 Re-Authentication Retry
If an external provider revokes an access token before its scheduled expiration and returns `401 Unauthorized`, `AuthTokenMiddleware` automatically:
1. Evicts the token from the instance-scoped cache store.
2. Negotiates a fresh token with the provider.
3. Re-authenticates and retries the outbound request once (suppressing false-positive `401` SRE telemetry on the initial pre-retry attempt).

---

## Configuration Architecture: The 4 Tiers

1. **Tier 1: Global Declarative Host Map** (`config/gserverlesssupport.php` under `http.auth.hosts`, with `@deprecated` legacy fallback to `config/auth.php` `middleware.audience` until Laravel 14).
2. **Tier 2: Request-Scoped Runtime Registration** (`OutboundAuth::registerForRequest('api.partner.com/*', $auth)`).
3. **Tier 3: Scoped Http Client Macros** (`Http::macro('partnerClient', ...)`).
4. **Tier 4: Per-Request Options & DTOs** (`Http::withOutboundAuth(OutboundAuth::...)`).

---

## Exception Hierarchy & SRE Visibility

Authentication failures throw strongly typed exceptions under `AffordableMobiles\GServerlessSupportLaravel\Http\Auth\Exceptions`:

```
\RuntimeException
 └── OutboundAuthenticationException
      ├── ConfigurationException              // Missing or invalid driver credentials
      ├── SigningException                    // IAM signBlob / KMS sign / OpenSSL failure
      └── TokenExchangeException              // Provider token endpoint returned 4xx/5xx or invalid payload
           └── InvalidClientCredentialsException // Specifically 400 invalid_client / 401 on token endpoint
```
