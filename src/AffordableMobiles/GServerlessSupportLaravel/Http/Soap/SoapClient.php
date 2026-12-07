<?php

declare(strict_types=1);

namespace AffordableMobiles\GServerlessSupportLaravel\Http\Soap;

use AffordableMobiles\GServerlessSupportLaravel\Http\Auth\Contracts\RequestAuthenticatorInterface;
use AffordableMobiles\GServerlessSupportLaravel\Http\Auth\OutboundAuth;
use AffordableMobiles\GServerlessSupportLaravel\Http\Middleware\AuthTokenMiddleware;
use AffordableMobiles\GServerlessSupportLaravel\Http\Soap\Exceptions\SoapTransportException;
use AffordableMobiles\GServerlessSupportLaravel\Http\Support\HeaderValueResolver;
use AffordableMobiles\GServerlessSupportLaravel\Http\Telemetry\OutboundHttpTelemetryListener;
use AffordableMobiles\GServerlessSupportLaravel\Security\Certificates\CertificateMaterializer;
use AffordableMobiles\GServerlessSupportLaravel\Security\Redaction\ExceptionRedactor;
use AffordableMobiles\GServerlessSupportLaravel\Security\Redaction\UrlRedactor;
use AffordableMobiles\GServerlessSupportLaravel\Trace\Instrumentation\SimpleSpan;
use Illuminate\Http\Client\ConnectionException;
use Illuminate\Http\Client\PendingRequest;
use Illuminate\Http\Client\Response;
use Illuminate\Support\Facades\Http;
use OpenTelemetry\API\Instrumentation\CachedInstrumentation;

class SoapClient extends \SoapClient
{
    protected ?string $lastRequestHeaders  = null;
    protected ?string $lastResponseHeaders = null;
    protected ?string $lastRequestBody     = null;
    protected ?string $lastResponseBody    = null;

    /**
     * @var array<string,string>
     */
    protected array $lastSentHeadersMap = [];

    /**
     * @var array<string,string>
     */
    protected array $lastResolvedHeaders = [];

    /**
     * @var array<string,mixed>
     */
    protected array $customHeaders = [];

    /**
     * @var array<\SoapHeader>
     */
    protected array $soapHeaders = [];

    /**
     * @var array<string,mixed>
     */
    protected array $httpOptions = [];

    protected ?RequestAuthenticatorInterface $outboundAuth = null;

    /**
     * @var null|array<string,mixed>
     */
    protected ?array $clientCert = null;

    protected float|int|null $timeout        = null;
    protected float|int|null $connectTimeout = null;

    protected ?PendingRequest $pendingRequest = null;

    protected ?Response $lastHttpResponse = null;

    /**
     * @param null|string         $wsdl           WSDL file path, remote URL, or null for WSDL-less mode
     * @param array<string,mixed> $options        SoapClient options (can include 'outbound_auth', 'client_cert', 'http_options', etc.)
     * @param null|PendingRequest $pendingRequest Optional pre-configured Laravel HTTP PendingRequest
     */
    public function __construct(?string $wsdl, #[\SensitiveParameter] array $options = [], ?PendingRequest $pendingRequest = null)
    {
        $this->pendingRequest = $pendingRequest ?? ($options['pending_request'] ?? null);
        unset($options['pending_request']);

        // Extract custom configuration options before parent constructor
        $this->extractCustomOptions($options);

        $options['trace']      ??= true;
        $options['exceptions'] ??= true;

        // Configure per-client WSDL cache option without mutating process-wide ini_set settings
        $this->configureWsdlCache($options);

        // Intercept remote WSDL URLs and fetch via HTTP client (inheriting auth, mTLS, timeouts, and options)
        if (null !== $wsdl && (str_starts_with($wsdl, 'http://') || str_starts_with($wsdl, 'https://'))) {
            $wsdl = $this->resolveRemoteWsdl($wsdl, $options);
        }

        unset($options['materialize_imports']);

        parent::__construct($wsdl, $options);
    }

    /**
     * Intercept dynamic SOAP operation invocations and mark native \SoapFault exceptions
     * when the underlying HTTP response was already evaluated by OutboundHttpTelemetryListener.
     *
     * @param array<int,mixed> $args
     */
    public function __call(string $name, array $args): mixed
    {
        $this->lastHttpResponse = null;

        try {
            return parent::__call($name, $args);
        } catch (\SoapFault $e) {
            if (null !== $this->lastHttpResponse && OutboundHttpTelemetryListener::wasReported($this->lastHttpResponse->toPsrResponse())) {
                OutboundHttpTelemetryListener::markReported($e);
            }

            throw $e;
        }
    }

    /**
     * Intercept explicit __soapCall invocations and mark native \SoapFault exceptions
     * when the underlying HTTP response was already evaluated by OutboundHttpTelemetryListener.
     *
     * @param array<int,mixed>      $args
     * @param null|array<int,mixed> $options
     * @param mixed                 $inputHeaders
     * @param mixed                 $outputHeaders
     */
    public function __soapCall(
        string $name,
        array $args,
        ?array $options = null,
        $inputHeaders = null,
        &$outputHeaders = null,
    ): mixed {
        $this->lastHttpResponse = null;

        try {
            return parent::__soapCall($name, $args, $options, $inputHeaders, $outputHeaders);
        } catch (\SoapFault $e) {
            if (null !== $this->lastHttpResponse && OutboundHttpTelemetryListener::wasReported($this->lastHttpResponse->toPsrResponse())) {
                OutboundHttpTelemetryListener::markReported($e);
            }

            throw $e;
        }
    }

    /**
     * Intercept and execute the SOAP HTTP request via Laravel's Http client.
     *
     * @param string   $request  SOAP XML request envelope
     * @param string   $location Destination endpoint URL
     * @param string   $action   SOAPAction URI
     * @param int      $version  SOAP version (SOAP_1_1 or SOAP_1_2)
     * @param bool|int $oneWay   Whether to ignore the response (one-way operation)
     */
    public function __doRequest(
        string $request,
        string $location,
        string $action,
        int $version,
        bool|int $oneWay = false,
    ): ?string {
        $instrumentation = new CachedInstrumentation('io.opentelemetry.contrib.php.guzzle');

        $contentType               = $this->resolveContentType($action, $version);
        $headers                   = $this->resolveHeaders($action, $version, $contentType);
        $this->lastResolvedHeaders = $headers;

        $pendingRequest = $this->buildPendingRequest()
            ->withHeaders($headers)
            ->withBody($request, $contentType)
        ;

        $this->lastRequestBody = $request;

        // Phase 3: Trace SOAP endpoint requests using SimpleSpan
        $unprefixedAction = str_contains($action, '#') ? substr($action, (int) strpos($action, '#') + 1) : $action;
        if ('' === $unprefixedAction) {
            $unprefixedAction = 'call';
        }

        SimpleSpan::pre($instrumentation, 'SoapClient/'.$unprefixedAction, [
            'rpc.system'    => 'soap',
            'rpc.method'    => $action,
            'soap.version'  => (SOAP_1_2 === $version ? '1.2' : '1.1'),
            'soap.location' => UrlRedactor::redact($location),
        ]);

        try {
            $response               = $pendingRequest->send('POST', $location);
            $this->lastHttpResponse = $response;
        } catch (ConnectionException $e) {
            $host         = parse_url($location, PHP_URL_HOST) ?? 'unknown-host';
            $sanitizedErr = UrlRedactor::redactInText($e->getMessage());
            SimpleSpan::post([
                'soap.status' => 'error',
                'soap.error'  => $sanitizedErr,
            ], $e);

            throw new SoapTransportException(
                \sprintf('Could not connect to SOAP host [%s]: %s', $host, $sanitizedErr),
                'HTTP',
                $e
            );
        } catch (\Throwable $e) {
            $host         = parse_url($location, PHP_URL_HOST) ?? 'unknown-host';
            $sanitizedErr = UrlRedactor::redactInText($e->getMessage());
            SimpleSpan::post([
                'soap.status' => 'error',
                'soap.error'  => $sanitizedErr,
            ], $e);

            throw new SoapTransportException(
                \sprintf('SOAP request to [%s] failed: %s', $host, $sanitizedErr),
                'HTTP',
                $e
            );
        }

        // Record wire headers for __getLastRequestHeaders(), __getLastResponseHeaders(), and getLastRequestHeader()
        $this->recordWireMetadata($response, $location);

        if ((bool) $oneWay) {
            SimpleSpan::post([
                'soap.status'               => 'success',
                'soap.response_status_code' => (string) $response->status(),
                'soap.one_way'              => 'true',
            ]);

            return '';
        }

        $status = $response->status();
        $body   = $response->body();

        // 2xx Success: return XML payload to ext-soap engine
        if ($response->successful()) {
            SimpleSpan::post([
                'soap.status'               => 'success',
                'soap.response_status_code' => (string) $status,
            ]);

            return $body;
        }

        // SOAP Fault Envelope on HTTP 500 (or 400 in SOAP 1.2):
        // Return body so ext-soap parses the fault and throws a typed \SoapFault
        if ($this->isSoapFaultXml($body)) {
            SimpleSpan::post([
                'soap.status'               => 'soap_fault',
                'soap.response_status_code' => (string) $status,
            ]);

            return $body;
        }

        // Non-SOAP error response (e.g. HTML 502/503/504 gateway crash, 401/403 auth rejection)
        $host      = parse_url($location, PHP_URL_HOST)                           ?? 'unknown-host';
        $sanitized = ExceptionRedactor::summarizeBody($response->toPsrResponse()) ?? 'No response body';
        $previous  = $response->toException();
        if (null !== $previous) {
            ExceptionRedactor::redactChain($previous, true);
        }

        $soapException = new SoapTransportException(
            \sprintf('[%s] SOAP request failed with HTTP %d %s: %s', $host, $status, $response->reason(), $sanitized),
            'HTTP',
            $previous
        );

        SimpleSpan::post([
            'soap.status'               => 'error',
            'soap.response_status_code' => (string) $status,
            'soap.error'                => $sanitized,
        ], $soapException);

        throw $soapException;
    }

    public function __getLastRequest(): ?string
    {
        return $this->lastRequestBody ?? parent::__getLastRequest();
    }

    public function __getLastResponse(): ?string
    {
        return $this->lastResponseBody ?? parent::__getLastResponse();
    }

    public function __getLastRequestHeaders(): ?string
    {
        return $this->lastRequestHeaders;
    }

    public function __getLastResponseHeaders(): ?string
    {
        return $this->lastResponseHeaders;
    }

    /**
     * Get the value of a specific HTTP header sent on the last SOAP request (case-insensitive).
     */
    public function getLastRequestHeader(string $name): ?string
    {
        return $this->lastSentHeadersMap[strtolower($name)] ?? null;
    }

    /**
     * Attach a SOAP header to the envelope.
     * If $data is an associative array, scalar values are automatically wrapped in \SoapVar(..., XSD_ANYTYPE).
     */
    public function withSoapHeader(
        \SoapHeader|string $namespaceOrHeader,
        ?string $name = null,
        mixed $data = null,
        bool $mustUnderstand = false,
    ): self {
        if ($namespaceOrHeader instanceof \SoapHeader) {
            $this->soapHeaders[] = $namespaceOrHeader;
        } else {
            if (\is_array($data)) {
                $wrapped = [];
                foreach ($data as $k => $v) {
                    $wrapped[$k] = ($v instanceof \SoapVar || $v instanceof \stdClass)
                        ? $v
                        : new \SoapVar(HeaderValueResolver::resolve($v), XSD_ANYTYPE);
                }
                $data = $wrapped;
            } elseif (null !== $data && !$data instanceof \SoapVar && !$data instanceof \stdClass) {
                $data = HeaderValueResolver::resolve($data);
            }
            $this->soapHeaders[] = new \SoapHeader($namespaceOrHeader, (string) $name, $data, $mustUnderstand);
        }

        $this->__setSoapHeaders($this->soapHeaders);

        return $this;
    }

    /**
     * Attach multiple SOAP headers to the envelope.
     *
     * @param array<\SoapHeader> $headers
     */
    public function withSoapHeaders(array $headers): self
    {
        foreach ($headers as $header) {
            $this->withSoapHeader($header);
        }

        return $this;
    }

    /**
     * Attach a standard OASIS WS-Security <wsse:UsernameToken> header to the SOAP envelope.
     */
    public function withWsseUsernameToken(string $username, #[\SensitiveParameter] string $password, bool $digest = false): self
    {
        $wsseNs = 'http://docs.oasis-open.org/wss/2004/01/oasis-200401-wss-wssecurity-secext-1.0.xsd';
        $wsuNs  = 'http://docs.oasis-open.org/wss/2004/01/oasis-200401-wss-wssecurity-utility-1.0.xsd';

        if ($digest) {
            $nonceRaw     = random_bytes(16);
            $nonceB64     = base64_encode($nonceRaw);
            $created      = gmdate('Y-m-d\TH:i:s\Z');
            $passwordHash = base64_encode(sha1($nonceRaw.$created.$password, true));
            $passType     = 'http://docs.oasis-open.org/wss/2004/01/oasis-200401-wss-username-token-profile-1.0#PasswordDigest';
            $encodingType = 'http://docs.oasis-open.org/wss/2004/01/oasis-200401-wss-soap-message-security-1.0#Base64Binary';

            $xml = \sprintf(
                '<wsse:Security xmlns:wsse="%s" xmlns:wsu="%s"><wsse:UsernameToken><wsse:Username>%s</wsse:Username><wsse:Password Type="%s">%s</wsse:Password><wsse:Nonce EncodingType="%s">%s</wsse:Nonce><wsu:Created>%s</wsu:Created></wsse:UsernameToken></wsse:Security>',
                $wsseNs,
                $wsuNs,
                htmlspecialchars($username, ENT_XML1 | ENT_QUOTES, 'UTF-8'),
                $passType,
                htmlspecialchars($passwordHash, ENT_XML1 | ENT_QUOTES, 'UTF-8'),
                $encodingType,
                htmlspecialchars($nonceB64, ENT_XML1 | ENT_QUOTES, 'UTF-8'),
                $created,
            );
        } else {
            $passType = 'http://docs.oasis-open.org/wss/2004/01/oasis-200401-wss-username-token-profile-1.0#PasswordText';

            $xml = \sprintf(
                '<wsse:Security xmlns:wsse="%s"><wsse:UsernameToken><wsse:Username>%s</wsse:Username><wsse:Password Type="%s">%s</wsse:Password></wsse:UsernameToken></wsse:Security>',
                $wsseNs,
                htmlspecialchars($username, ENT_XML1 | ENT_QUOTES, 'UTF-8'),
                $passType,
                htmlspecialchars($password, ENT_XML1 | ENT_QUOTES, 'UTF-8'),
            );
        }

        return $this->withSoapHeader(new \SoapHeader($wsseNs, 'Security', new \SoapVar($xml, XSD_ANYXML)));
    }

    /**
     * Get the configured SOAP headers array.
     *
     * @return array<\SoapHeader>
     */
    public function getSoapHeaders(): array
    {
        return $this->soapHeaders;
    }

    /**
     * Add custom HTTP headers to outgoing SOAP requests.
     *
     * @param array<string,mixed> $headers
     */
    public function withHeaders(array $headers): self
    {
        $this->customHeaders = array_merge($this->customHeaders, $headers);

        return $this;
    }

    /**
     * Set a single custom HTTP header.
     */
    public function withHeader(string $name, mixed $value): self
    {
        $this->customHeaders[$name] = $value;

        return $this;
    }

    /**
     * Set outbound authentication for the SOAP client.
     */
    public function withOutboundAuth(#[\SensitiveParameter] mixed $auth): self
    {
        $this->outboundAuth = OutboundAuth::fromConfig($auth);

        return $this;
    }

    /**
     * Set mutual TLS client certificate.
     */
    public function withClientCert(
        #[\SensitiveParameter]
        array|string $cert,
        #[\SensitiveParameter]
        array|string|null $key = null,
        #[\SensitiveParameter]
        ?string $certPassword = null,
        #[\SensitiveParameter]
        ?string $keyPassword = null,
        bool $inMemory = true,
    ): self {
        $this->clientCert = [
            'cert'         => $cert,
            'key'          => $key,
            'certPassword' => $certPassword,
            'keyPassword'  => $keyPassword,
            'inMemory'     => $inMemory,
        ];

        return $this;
    }

    /**
     * Set underlying Guzzle HTTP options (proxy, verify, etc.).
     *
     * @param array<string,mixed> $options
     */
    public function withHttpOptions(#[\SensitiveParameter] array $options): self
    {
        $this->httpOptions = array_merge($this->httpOptions, $options);

        return $this;
    }

    /**
     * Set request timeout in seconds.
     */
    public function withTimeout(float|int $seconds): self
    {
        $this->timeout = $seconds;

        return $this;
    }

    /**
     * Set connection timeout in seconds.
     */
    public function withConnectTimeout(float|int $seconds): self
    {
        $this->connectTimeout = $seconds;

        return $this;
    }

    /**
     * Build the Laravel HTTP PendingRequest applying auth, cert, timeouts, and options.
     */
    protected function buildPendingRequest(): PendingRequest
    {
        $pending = null !== $this->pendingRequest
            ? clone $this->pendingRequest
            : Http::withOptions([
                'version' => 1.1,
            ]);

        if (!empty($this->httpOptions)) {
            $pending->withOptions($this->httpOptions);
        }

        if (null !== $this->timeout) {
            $pending->timeout($this->timeout);
        }

        if (null !== $this->connectTimeout) {
            $pending->connectTimeout($this->connectTimeout);
        }

        if (null !== $this->outboundAuth) {
            $pending->withOutboundAuth($this->outboundAuth);
        }

        if (null !== $this->clientCert) {
            $pending->withClientCert(
                cert: $this->clientCert['cert']                 ?? $this->clientCert[0] ?? '',
                key: $this->clientCert['key']                   ?? $this->clientCert['ssl_key'] ?? $this->clientCert[1] ?? null,
                certPassword: $this->clientCert['certPassword'] ?? $this->clientCert['cert_password'] ?? null,
                keyPassword: $this->clientCert['keyPassword']   ?? $this->clientCert['key_password'] ?? null,
                inMemory: (bool) ($this->clientCert['inMemory'] ?? $this->clientCert['in_memory'] ?? true),
            );
        }

        if (!empty($this->customHeaders)) {
            $pending->withHeaders(HeaderValueResolver::resolveAll($this->customHeaders));
        }

        return $pending;
    }

    /**
     * Extract custom options before invoking the parent constructor.
     *
     * @param array<string,mixed> $options
     */
    protected function extractCustomOptions(#[\SensitiveParameter] array &$options): void
    {
        if (isset($options['outbound_auth'])) {
            $this->withOutboundAuth($options['outbound_auth']);
            unset($options['outbound_auth']);
        }

        if (isset($options['client_cert'])) {
            if (\is_array($options['client_cert'])) {
                $this->clientCert = $options['client_cert'];
            } elseif (\is_string($options['client_cert'])) {
                $this->withClientCert($options['client_cert']);
            }
            unset($options['client_cert']);
        } elseif (isset($options['mtls'])) {
            if (\is_array($options['mtls'])) {
                $this->clientCert = $options['mtls'];
            } elseif (\is_string($options['mtls'])) {
                $this->withClientCert($options['mtls']);
            }
            unset($options['mtls']);
        } elseif (isset($options['cert'])) {
            $this->withClientCert(
                cert: $options['cert'],
                key: $options['ssl_key'] ?? $options['key'] ?? null,
                certPassword: isset($options['cert_password']) ? (string) $options['cert_password'] : null,
                keyPassword: isset($options['key_password']) ? (string) $options['key_password'] : null,
            );
            unset($options['cert'], $options['ssl_key'], $options['key'], $options['cert_password'], $options['key_password']);
        }

        if (isset($options['proxy'])) {
            $proxy = (string) $options['proxy'];
            if ('' !== $proxy && !str_contains($proxy, '://')) {
                $proxy = 'http://'.$proxy;
            }
            $this->withHttpOptions(['proxy' => $proxy]);
            unset($options['proxy']);
        }

        if (isset($options['verify'])) {
            $this->withHttpOptions(['verify' => $options['verify']]);
            unset($options['verify']);
        }

        if (isset($options['http_options'])) {
            $this->withHttpOptions((array) $options['http_options']);
            unset($options['http_options']);
        }

        if (isset($options['headers'])) {
            $this->withHeaders((array) $options['headers']);
            unset($options['headers']);
        }

        if (isset($options['soap_headers']) && \is_array($options['soap_headers'])) {
            $this->withSoapHeaders($options['soap_headers']);
            unset($options['soap_headers']);
        }

        if (isset($options['timeout'])) {
            $this->timeout = $options['timeout'];
            unset($options['timeout']);
        }

        if (isset($options['connect_timeout'])) {
            $this->connectTimeout = $options['connect_timeout'];
            unset($options['connect_timeout']);
        }
    }

    /**
     * Resolve the Content-Type header string based on SOAP version.
     */
    protected function resolveContentType(string $action, int $version): string
    {
        if (SOAP_1_2 === $version) {
            return '' !== $action
                ? \sprintf('application/soap+xml; charset=utf-8; action="%s"', trim($action, '"'))
                : 'application/soap+xml; charset=utf-8';
        }

        return 'text/xml; charset=utf-8';
    }

    /**
     * Resolve headers for the SOAP request.
     *
     * @return array<string,string>
     */
    protected function resolveHeaders(string $action, int $version, string $contentType): array
    {
        $headers = [
            'Content-Type'  => $contentType,
            'Expect'        => '', // Disable Expect: 100-continue stalls
            'X-Rpc-System'  => 'soap',
            'X-Soap-Action' => $action,
        ];

        // SOAP 1.1 requires SOAPAction header (double-quoted per RFC 2616 / W3C spec)
        if (SOAP_1_2 !== $version) {
            $headers['SOAPAction'] = '"'.trim($action, '"').'"';
        }

        return array_merge($headers, HeaderValueResolver::resolveAll($this->customHeaders));
    }

    /**
     * Configure per-instance WSDL caching option and ensure the tmpfs directory exists.
     *
     * @param array<string,mixed> $options
     */
    protected function configureWsdlCache(#[\SensitiveParameter] array &$options): void
    {
        try {
            $dir = (string) config(
                'gserverlesssupport.system_cache_path',
                CertificateMaterializer::DEFAULT_SYSTEM_CACHE_PATH
            ).'/wsdl';

            if (!is_dir($dir)) {
                @mkdir($dir, 0o700, true);
            }

            $defaultCache          = \defined('WSDL_CACHE_BOTH') ? WSDL_CACHE_BOTH : 3;
            $options['cache_wsdl'] ??= $defaultCache;
        } catch (\Throwable) {
            // Ignore cache directory failure
        }
    }

    /**
     * Download and cache remote WSDL (and any nested XSD/WSDL imports when materialize_imports is enabled)
     * via the HTTP client (inheriting proxy, auth, mTLS, and retries).
     *
     * @param array<string,mixed>  $options
     * @param array<string,string> $visited
     */
    protected function resolveRemoteWsdl(string $wsdlUrl, #[\SensitiveParameter] array $options, array &$visited = [], int $depth = 0): string
    {
        if (isset($visited[$wsdlUrl])) {
            return $visited[$wsdlUrl];
        }

        $cacheNone          = \defined('WSDL_CACHE_NONE') ? WSDL_CACHE_NONE : 0;
        $useCache           = ($options['cache_wsdl'] ?? 3) !== $cacheNone;
        $materializeImports = !empty($options['materialize_imports']);

        $hash    = hash('sha256', $wsdlUrl.($materializeImports ? ':local' : ''));
        $baseDir = (string) config('gserverlesssupport.system_cache_path', CertificateMaterializer::DEFAULT_SYSTEM_CACHE_PATH);
        $dir     = $baseDir.'/wsdl';

        if (!is_dir($dir)) {
            @mkdir($dir, 0o700, true);
        }

        $ext               = $depth > 0 ? '.xsd' : '.wsdl';
        $prefix            = $depth > 0 ? 'xsd_' : 'wsdl_';
        $cachedFile        = $dir.'/'.$prefix.$hash.$ext;
        $visited[$wsdlUrl] = $cachedFile;

        if (!$useCache || !file_exists($cachedFile)) {
            $request = $this->buildPendingRequest();

            if (isset($options['proxy'])) {
                $proxy = (string) $options['proxy'];
                if ('' !== $proxy && !str_contains($proxy, '://')) {
                    $proxy = 'http://'.$proxy;
                }
                $request->withOptions(['proxy' => $proxy]);
            }
            if (isset($options['verify'])) {
                $request->withOptions(['verify' => $options['verify']]);
            }
            if (isset($options['cert'])) {
                $request->withClientCert(
                    cert: $options['cert'],
                    key: $options['ssl_key'] ?? $options['key'] ?? null,
                );
            }

            // Phase 3: Trace remote WSDL loading request (wrapping download, XML validation, and any child schema imports)
            $instrumentation = new CachedInstrumentation('io.opentelemetry.contrib.php.guzzle');
            SimpleSpan::pre($instrumentation, 'SoapClient/resolveWsdl', [
                'soap.wsdl_url'       => UrlRedactor::redact($wsdlUrl),
                'soap.wsdl_cache_key' => $hash,
                'soap.wsdl_depth'     => (string) $depth,
            ]);

            try {
                try {
                    $response = $request->get($wsdlUrl);
                } catch (\Throwable $e) {
                    $sanitizedErr = UrlRedactor::redactInText($e->getMessage());
                    $fault        = new \SoapFault(
                        'WSDL',
                        \sprintf('Failed to load WSDL from [%s]: %s', UrlRedactor::redact($wsdlUrl), $sanitizedErr)
                    );
                    if (OutboundHttpTelemetryListener::wasReported($e)) {
                        OutboundHttpTelemetryListener::markReported($fault);
                    }

                    throw $fault;
                }

                if (!$response->successful()) {
                    $fault = new \SoapFault('WSDL', \sprintf('Failed to load WSDL from [%s]: HTTP %d', UrlRedactor::redact($wsdlUrl), $response->status()));
                    if (OutboundHttpTelemetryListener::wasReported($response->toPsrResponse())) {
                        OutboundHttpTelemetryListener::markReported($fault);
                    }

                    throw $fault;
                }

                $body = $response->body();

                // Validate XML well-formedness (and guard against XXE / HTML maintenance pages) before caching to disk
                $doc                   = new \DOMDocument();
                $prevUseInternalErrors = libxml_use_internal_errors(true);
                $xmlLoaded             = '' !== trim($body) && $doc->loadXML($body, LIBXML_NONET);
                libxml_clear_errors();
                libxml_use_internal_errors($prevUseInternalErrors);

                if (!$xmlLoaded) {
                    throw new \SoapFault('WSDL', \sprintf('Failed to parse XML WSDL from [%s]: malformed XML payload', UrlRedactor::redact($wsdlUrl)));
                }

                $rootHost = strtolower((string) parse_url($wsdlUrl, PHP_URL_HOST));

                // Rewrite relative schemaLocation and location attributes in <import> and <include>;
                // when materialize_imports is true, recursively download same-host schemas to local tmpfs files
                // so libxml never bypasses Http client mTLS/Auth/Proxy settings.
                $body = (string) preg_replace_callback(
                    '/(<(?:[a-zA-Z0-9_-]+:)?(?:import|include)\b[^>]*\b(?:schemaLocation|location)=["\'])([^"\']+)(["\'])/i',
                    function (array $matches) use ($wsdlUrl, $options, &$visited, $depth, $materializeImports, $rootHost): string {
                        $resolved   = $this->resolveRelativeUrl($wsdlUrl, $matches[2]);
                        $importHost = strtolower((string) parse_url($resolved, PHP_URL_HOST));

                        if ($materializeImports && $depth < 10 && ('' === $importHost || $importHost === $rootHost)) {
                            try {
                                $localPath = $this->resolveRemoteWsdl($resolved, $options, $visited, $depth + 1);

                                return $matches[1].$localPath.$matches[3];
                            } catch (\Throwable) {
                                // Fall back to resolved URL if optional schema pre-materialization fails
                            }
                        }

                        return $matches[1].$resolved.$matches[3];
                    },
                    $body
                );

                $temp = $cachedFile.'.'.bin2hex(random_bytes(8)).'.tmp';
                file_put_contents($temp, $body);
                @chmod($temp, 0o600);
                @rename($temp, $cachedFile);

                SimpleSpan::post([
                    'soap.wsdl_load'        => 'success',
                    'soap.wsdl_status_code' => (string) $response->status(),
                ]);
            } catch (\Throwable $e) {
                SimpleSpan::post([
                    'soap.wsdl_load'  => 'error',
                    'soap.wsdl_error' => UrlRedactor::redactInText($e->getMessage()),
                ], $e);

                throw $e;
            }
        }

        return $cachedFile;
    }

    /**
     * Resolve a relative schemaLocation or import URL against the base WSDL URL.
     */
    protected function resolveRelativeUrl(string $baseUrl, string $relative): string
    {
        if (str_starts_with($relative, 'http://') || str_starts_with($relative, 'https://')) {
            return $relative;
        }

        $parts  = parse_url($baseUrl);
        $scheme = $parts['scheme'] ?? 'https';
        $host   = $parts['host']   ?? '';
        $port   = isset($parts['port']) ? ':'.$parts['port'] : '';
        $path   = $parts['path']   ?? '/';

        if (str_starts_with($relative, '//')) {
            return $scheme.':'.$relative;
        }

        if (str_starts_with($relative, '/')) {
            return \sprintf('%s://%s%s%s', $scheme, $host, $port, $relative);
        }

        $dir = \dirname($path);
        if ('.' === $dir || '/' === $dir) {
            $dir = '';
        }

        $relativePath  = $relative;
        $relativeQuery = '';
        if (str_contains($relative, '?')) {
            [$relativePath, $queryPart] = explode('?', $relative, 2);
            $relativeQuery              = '?'.$queryPart;
        }

        $combinedPath = ('' !== $dir ? $dir.'/' : '/').$relativePath;
        $segments     = [];
        foreach (explode('/', $combinedPath) as $seg) {
            if ('' === $seg || '.' === $seg) {
                continue;
            }
            if ('..' === $seg) {
                array_pop($segments);
            } else {
                $segments[] = $seg;
            }
        }

        return \sprintf('%s://%s%s/%s%s', $scheme, $host, $port, implode('/', $segments), $relativeQuery);
    }

    /**
     * Check if a response body contains a SOAP Fault XML envelope.
     */
    protected function isSoapFaultXml(?string $body): bool
    {
        if (empty($body)) {
            return false;
        }

        return 1 === preg_match('/<([a-zA-Z0-9_-]+:)?Fault[>\s]/i', $body);
    }

    /**
     * Record wire headers and body for last request and response tracking.
     */
    protected function recordWireMetadata(Response $response, string $location): void
    {
        $psrResponse     = $response->toPsrResponse();
        $sentRequest     = AuthTokenMiddleware::getSentRequest($psrResponse);
        $transferRequest = $response->transferStats?->getRequest();
        $psrRequest      = $sentRequest ?? $transferRequest;

        if (null !== $psrRequest) {
            $this->lastRequestBody = (string) $psrRequest->getBody();
        }

        // 1. Response wire formatting
        $statusLine = \sprintf(
            "HTTP/%s %d %s\r\n",
            $psrResponse->getProtocolVersion(),
            $response->status(),
            $response->reason()
        );

        $resHeaders = '';
        foreach ($psrResponse->getHeaders() as $name => $values) {
            foreach ($values as $val) {
                $resHeaders .= \sprintf("%s: %s\r\n", $name, $val);
            }
        }

        $this->lastResponseHeaders = $statusLine.$resHeaders;
        $this->lastResponseBody    = $response->body();

        // 2. Sent headers map (case-insensitive)
        $this->lastSentHeadersMap = [];
        foreach ($this->lastResolvedHeaders as $name => $val) {
            $this->lastSentHeadersMap[strtolower((string) $name)] = (string) $val;
        }

        if (null !== $transferRequest) {
            foreach ($transferRequest->getHeaders() as $name => $values) {
                $this->lastSentHeadersMap[strtolower((string) $name)] = implode(', ', $values);
            }
        }

        if (null !== $sentRequest) {
            foreach ($sentRequest->getHeaders() as $name => $values) {
                $this->lastSentHeadersMap[strtolower((string) $name)] = implode(', ', $values);
            }
        }

        // 3. Request wire formatting
        if (null !== $psrRequest) {
            $reqLine = \sprintf(
                "%s %s HTTP/%s\r\n",
                $psrRequest->getMethod(),
                $psrRequest->getRequestTarget(),
                $psrRequest->getProtocolVersion()
            );

            $reqHeaders = '';
            foreach ($psrRequest->getHeaders() as $name => $values) {
                foreach ($values as $val) {
                    $reqHeaders .= \sprintf("%s: %s\r\n", $name, $val);
                }
            }

            $this->lastRequestHeaders = $reqLine.$reqHeaders;
        } else {
            $parsedPath = parse_url($location, PHP_URL_PATH) ?? '/';
            $query      = parse_url($location, PHP_URL_QUERY);
            if (null !== $query && '' !== $query) {
                $parsedPath .= '?'.$query;
            }

            $this->lastRequestHeaders = \sprintf("POST %s HTTP/1.1\r\nHost: %s\r\n", $parsedPath, parse_url($location, PHP_URL_HOST) ?? '');
        }
    }
}
