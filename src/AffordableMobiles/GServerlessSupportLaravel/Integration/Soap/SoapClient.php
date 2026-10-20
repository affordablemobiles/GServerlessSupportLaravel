<?php

declare(strict_types=1);

namespace AffordableMobiles\GServerlessSupportLaravel\Integration\Soap;

use AffordableMobiles\GServerlessSupportLaravel\Auth\Token\Middleware\AuthTokenMiddleware;
use AffordableMobiles\GServerlessSupportLaravel\Integration\HttpClient\Exceptions\UpstreamClientException;
use AffordableMobiles\GServerlessSupportLaravel\Integration\HttpClient\Exceptions\UpstreamHttpException;
use AffordableMobiles\GServerlessSupportLaravel\Integration\HttpClient\Exceptions\UpstreamServerException;
use AffordableMobiles\GServerlessSupportLaravel\Integration\HttpClient\Support\CertificateMaterializer;
use AffordableMobiles\GServerlessSupportLaravel\Integration\HttpClient\Support\HeaderValueResolver;
use AffordableMobiles\GServerlessSupportLaravel\Integration\Soap\Exceptions\SoapTransportException;
use Illuminate\Http\Client\ConnectionException;
use Illuminate\Http\Client\PendingRequest;
use Illuminate\Http\Client\Response;
use Illuminate\Support\Facades\Http;

class SoapClient extends \SoapClient
{
    public const USER_AGENT = 'GServerlessSupportLaravel-SoapClient/1.0';

    protected ?PendingRequest $pendingRequest = null;

    protected ?string $lastRequestHeaders = null;

    protected ?string $lastRequestBody = null;

    protected ?string $lastResponseHeaders = null;

    protected ?string $lastResponseBody = null;

    /**
     * @var array<string,string>
     */
    protected array $lastResolvedHeaders = [];

    /**
     * @var array<string,string>
     */
    protected array $lastSentHeadersMap = [];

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
    protected array $transportOptions = [];

    protected ?int $timeout = null;

    protected ?int $connectTimeout = null;

    /**
     * @param null|string         $wsdl           URL or local path to WSDL file, or null for non-WSDL mode
     * @param array<string,mixed> $options        Standard PHP SoapClient options plus Guzzle/Http transport options
     * @param null|PendingRequest $pendingRequest Optional pre-configured Laravel PendingRequest
     */
    public function __construct(?string $wsdl, array $options = [], ?PendingRequest $pendingRequest = null)
    {
        $this->pendingRequest = null !== $pendingRequest ? clone $pendingRequest : null;

        $this->extractCustomOptions($options);
        $this->configureWsdlCache($options);

        // If WSDL is a remote URL and we have proxy/mTLS/auth options, fetch and cache it via Http client
        if (null !== $wsdl && (str_starts_with($wsdl, 'http://') || str_starts_with($wsdl, 'https://'))) {
            $wsdl = $this->resolveRemoteWsdl($wsdl, $options);
        }

        parent::__construct($wsdl, $options);
    }

    /**
     * Intercept SOAP XML execution and route it through Laravel's Http client pipeline.
     */
    public function __doRequest(string $request, string $location, string $action, int $version, bool $oneWay = false): ?string
    {
        $this->lastRequestBody     = $request;
        $this->lastResponseHeaders = null;
        $this->lastResponseBody    = null;

        $contentType              = $this->resolveContentType($action, $version);
        $headers                  = $this->resolveHeaders($action, $version, $contentType);
        $this->lastResolvedHeaders = $headers;

        $pendingRequest = $this->buildPendingRequest()
            ->withHeaders($headers)
            ->withBody($request, $contentType)
        ;

        try {
            /** @var Response $response */
            $response = $pendingRequest->post($location);
        } catch (ConnectionException $e) {
            throw SoapTransportException::fromConnectionException($location, $action, $e);
        }

        $this->recordWireMetadata($response, $location);

        if ($oneWay) {
            return '';
        }

        $body = $response->body();

        // If HTTP 500 contains a valid SOAP <Fault>, return the XML so ext-soap can parse and throw a native SoapFault
        if ($response->failed()) {
            if (500 === $response->status() && $this->containsSoapFault($body)) {
                return $body;
            }

            $prev = $response->serverError()
                ? new UpstreamServerException($response->transferStats?->getRequest() ? new \Illuminate\Http\Client\Request($response->transferStats->getRequest()) : new \Illuminate\Http\Client\Request(new \GuzzleHttp\Psr7\Request('POST', $location, $headers, $request)), $response)
                : new UpstreamClientException($response->transferStats?->getRequest() ? new \Illuminate\Http\Client\Request($response->transferStats->getRequest()) : new \Illuminate\Http\Client\Request(new \GuzzleHttp\Psr7\Request('POST', $location, $headers, $request)), $response);

            throw SoapTransportException::fromHttpResponse($location, $action, $response->status(), $body, $prev);
        }

        return $body;
    }

    public function __getLastRequest(): ?string
    {
        return $this->lastRequestBody ?? parent::__getLastRequest();
    }

    public function __getLastRequestHeaders(): ?string
    {
        return $this->lastRequestHeaders ?? parent::__getLastRequestHeaders();
    }

    public function __getLastResponse(): ?string
    {
        return $this->lastResponseBody ?? parent::__getLastResponse();
    }

    public function __getLastResponseHeaders(): ?string
    {
        return $this->lastResponseHeaders ?? parent::__getLastResponseHeaders();
    }

    /**
     * Retrieve a specific HTTP header value sent on the most recent SOAP request (case-insensitive).
     */
    public function getLastRequestHeader(string $name): ?string
    {
        return $this->lastSentHeadersMap[strtolower($name)] ?? null;
    }

    /**
     * Fluent helper to set outbound authentication on the underlying PendingRequest.
     */
    public function withOutboundAuth(mixed $auth): self
    {
        $this->ensurePendingRequest()->withOutboundAuth($auth);

        return $this;
    }

    /**
     * Fluent helper to attach mTLS client certificates on the underlying PendingRequest.
     */
    public function withClientCert(
        array|string $cert,
        null|array|string $key = null,
        ?string $certPassword = null,
        ?string $keyPassword = null,
        bool $inMemory = true,
    ): self {
        $this->ensurePendingRequest()->withClientCert($cert, $key, $certPassword, $keyPassword, $inMemory);

        return $this;
    }

    /**
     * Fluent helper to add custom HTTP headers to the SOAP request.
     *
     * @param array<string,mixed> $headers
     */
    public function withHeaders(array $headers): self
    {
        $this->customHeaders = array_merge($this->customHeaders, $headers);

        return $this;
    }

    /**
     * Fluent helper to add a single custom HTTP header to the SOAP request.
     */
    public function withHeader(string $name, mixed $value): self
    {
        $this->customHeaders[$name] = $value;

        return $this;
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
    public function withWsseUsernameToken(string $username, string $password, bool $digest = false): self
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

        $securityVar = new \SoapVar($xml, XSD_ANYXML);

        return $this->withSoapHeader(new \SoapHeader($wsseNs, 'Security', $securityVar));
    }

    /**
     * Return all configured SOAP headers.
     *
     * @return array<\SoapHeader>
     */
    public function getSoapHeaders(): array
    {
        return $this->soapHeaders;
    }

    /**
     * Fluent helper to set request timeout in seconds.
     */
    public function timeout(int $seconds): self
    {
        $this->timeout = $seconds;

        return $this;
    }

    /**
     * Fluent helper to set connection timeout in seconds.
     */
    public function connectTimeout(int $seconds): self
    {
        $this->connectTimeout = $seconds;

        return $this;
    }

    /**
     * Fluent helper to set additional Guzzle options.
     *
     * @param array<string,mixed> $options
     */
    public function withOptions(array $options): self
    {
        $this->transportOptions = array_replace_recursive($this->transportOptions, $options);

        return $this;
    }

    /**
     * Build the Content-Type header according to SOAP 1.1 (RFC 2616 / W3C SOAP 1.1) or SOAP 1.2 (RFC 3902).
     */
    protected function resolveContentType(string $action, int $version): string
    {
        if (SOAP_1_2 === $version) {
            return '' !== $action
                ? \sprintf('application/soap+xml; charset=utf-8; action="%s"', $action)
                : 'application/soap+xml; charset=utf-8';
        }

        return 'text/xml; charset=utf-8';
    }

    /**
     * Build the HTTP headers array for the SOAP request.
     *
     * @return array<string,string>
     */
    protected function resolveHeaders(string $action, int $version, string $contentType): array
    {
        $headers = [
            'User-Agent'   => self::USER_AGENT,
            'Content-Type' => $contentType,
        ];

        if (SOAP_1_1 === $version) {
            $headers['SOAPAction'] = \sprintf('"%s"', $action);
        }

        return array_merge($headers, HeaderValueResolver::resolveAll($this->customHeaders));
    }

    /**
     * Build a fresh PendingRequest for the current SOAP call.
     */
    protected function buildPendingRequest(): PendingRequest
    {
        $pending = null !== $this->pendingRequest
            ? clone $this->pendingRequest
            : Http::withOptions([
                'version' => 1.1,
            ]);

        $options = $this->transportOptions;
        $options['version'] ??= 1.1;

        if (!empty($options['resolve'])) {
            $curlResolve = \defined('CURLOPT_RESOLVE') ? CURLOPT_RESOLVE : 10203;
            $options['curl'] ??= [];
            $options['curl'][$curlResolve] = array_values(array_unique(array_merge(
                (array) ($options['curl'][$curlResolve] ?? []),
                (array) $options['resolve']
            )));
            unset($options['resolve']);
        }

        $pending->withOptions($options);

        if (null !== $this->timeout) {
            $pending->timeout($this->timeout);
        }

        if (null !== $this->connectTimeout) {
            $pending->connectTimeout($this->connectTimeout);
        }

        return $pending;
    }

    /**
     * Ensure $this->pendingRequest is initialized.
     */
    protected function ensurePendingRequest(): PendingRequest
    {
        if (null === $this->pendingRequest) {
            $this->pendingRequest = Http::withOptions(['version' => 1.1]);
        }

        return $this->pendingRequest;
    }

    /**
     * Extract custom Guzzle/Http options from the SoapClient $options array before passing to parent::__construct().
     *
     * @param array<string,mixed> $options
     */
    protected function extractCustomOptions(array &$options): void
    {
        if (isset($options['connection_timeout'])) {
            $this->connectTimeout = (int) $options['connection_timeout'];
        }

        if (isset($options['connect_timeout'])) {
            $this->connectTimeout = (int) $options['connect_timeout'];
            unset($options['connect_timeout']);
        }

        if (isset($options['timeout'])) {
            $this->timeout = (int) $options['timeout'];
            unset($options['timeout']);
        }

        if (isset($options['outbound_auth'])) {
            $this->withOutboundAuth($options['outbound_auth']);
            unset($options['outbound_auth']);
        }

        if (isset($options['headers']) && \is_array($options['headers'])) {
            $this->withHeaders($options['headers']);
            unset($options['headers']);
        }

        if (isset($options['soap_headers']) && \is_array($options['soap_headers'])) {
            $this->withSoapHeaders($options['soap_headers']);
            unset($options['soap_headers']);
        }

        if (isset($options['cert'])) {
            $this->withClientCert(
                $options['cert'],
                $options['ssl_key']       ?? $options['key'] ?? null,
                $options['cert_password'] ?? $options['passphrase'] ?? null,
                $options['key_password']  ?? null,
                (bool) ($options['in_memory_cert'] ?? true),
            );
            unset($options['cert'], $options['ssl_key'], $options['key'], $options['cert_password'], $options['key_password'], $options['in_memory_cert']);
        }

        foreach (['proxy', 'verify', 'curl', 'resolve'] as $transportKey) {
            if (isset($options[$transportKey])) {
                $this->transportOptions[$transportKey] = $options[$transportKey];
                unset($options[$transportKey]);
            }
        }

        // Convert Guzzle-style proxy string into SoapClient proxy_host / proxy_port for initial WSDL loading if needed
        if (isset($this->transportOptions['proxy']) && \is_string($this->transportOptions['proxy']) && !isset($options['proxy_host'])) {
            $proxyUrl = $this->transportOptions['proxy'];
            if (!str_contains($proxyUrl, '://')) {
                $proxyUrl = 'http://'.$proxyUrl;
            }
            $parsedHost = parse_url($proxyUrl, PHP_URL_HOST);
            $parsedPort = parse_url($proxyUrl, PHP_URL_PORT);
            if (!empty($parsedHost)) {
                $options['proxy_host'] = $parsedHost;
            }
            if (!empty($parsedPort)) {
                $options['proxy_port'] = (int) $parsedPort;
            }
        }

        // Always enable trace so __getLastRequest / __getLastResponse work consistently
        $options['trace']      ??= true;
        $options['exceptions'] ??= true;
    }

    /**
     * Configure PHP's native WSDL disk cache directory inside the serverless tmpfs path.
     *
     * @param array<string,mixed> $options
     */
    protected function configureWsdlCache(array &$options): void
    {
        try {
            $dir = (string) config(
                'gserverlesssupport.system_cache_path',
                CertificateMaterializer::DEFAULT_SYSTEM_CACHE_PATH
            ).'/wsdl';

            if (!is_dir($dir)) {
                @mkdir($dir, 0o700, true);
            }

            @ini_set('soap.wsdl_cache_dir', $dir);
            $defaultCache          = \defined('WSDL_CACHE_BOTH') ? WSDL_CACHE_BOTH : 3;
            $options['cache_wsdl'] ??= $defaultCache;

            $cacheNone = \defined('WSDL_CACHE_NONE') ? WSDL_CACHE_NONE : 0;
            if ($options['cache_wsdl'] !== $cacheNone) {
                @ini_set('soap.wsdl_cache_enabled', '1');
            }
        } catch (\Throwable) {
            // Ignore cache directory failure
        }
    }

    /**
     * Fetch remote WSDL through the configured Http client (supporting mTLS, proxies, and OutboundAuth)
     * and cache it to a content-addressed file on disk.
     *
     * @param array<string,mixed> $options
     */
    protected function resolveRemoteWsdl(string $wsdlUrl, array $options): string
    {
        $cacheNone = \defined('WSDL_CACHE_NONE') ? WSDL_CACHE_NONE : 0;
        $useCache  = ($options['cache_wsdl'] ?? 3) !== $cacheNone;

        $baseDir = (string) config(
            'gserverlesssupport.system_cache_path',
            CertificateMaterializer::DEFAULT_SYSTEM_CACHE_PATH
        ).'/wsdl';

        if (!is_dir($baseDir)) {
            @mkdir($baseDir, 0o700, true);
        }

        $hash       = hash('sha256', $wsdlUrl);
        $targetFile = $baseDir.'/wsdl_'.$hash.'.xml';

        if ($useCache && file_exists($targetFile) && (time() - (int) filemtime($targetFile)) < 3600) {
            return $targetFile;
        }

        try {
            $request = $this->buildPendingRequest();

            if (isset($options['proxy'])) {
                $request->withOptions(['proxy' => $options['proxy']]);
            }

            $response = $request->get($wsdlUrl);

            if ($response->successful() && '' !== trim($response->body())) {
                $tempFile = $targetFile.'.'.bin2hex(random_bytes(8)).'.tmp';
                file_put_contents($tempFile, $response->body());
                @chmod($tempFile, 0o600);
                @rename($tempFile, $targetFile);

                return $targetFile;
            }

            if ($response->failed()) {
                throw new \SoapFault(
                    'WSDL',
                    \sprintf('SOAP-ERROR: Parsing WSDL: Couldn\'t load from \'%s\' : HTTP %d', UpstreamHttpException::sanitizeUrl($wsdlUrl), $response->status())
                );
            }
        } catch (\SoapFault $e) {
            throw $e;
        } catch (\Throwable $e) {
            throw new \SoapFault(
                'WSDL',
                \sprintf('SOAP-ERROR: Parsing WSDL: Couldn\'t load from \'%s\' : %s', UpstreamHttpException::sanitizeUrl($wsdlUrl), $e->getMessage())
            );
        }

        return $wsdlUrl;
    }

    /**
     * Record wire-level request and response headers and bodies for debugging (__getLast* methods and getLastRequestHeader).
     */
    protected function recordWireMetadata(Response $response, string $location): void
    {
        $this->lastResponseBody = $response->body();

        $psrResponse = $response->toPsrResponse();
        $respLines   = [
            \sprintf(
                'HTTP/%s %d %s',
                $psrResponse->getProtocolVersion(),
                $psrResponse->getStatusCode(),
                $psrResponse->getReasonPhrase()
            ),
        ];

        foreach ($psrResponse->getHeaders() as $name => $values) {
            foreach ($values as $value) {
                $respLines[] = \sprintf('%s: %s', $name, $value);
            }
        }
        $this->lastResponseHeaders = implode("\r\n", $respLines)."\r\n";

        $this->lastSentHeadersMap = [];
        foreach ($this->lastResolvedHeaders as $name => $val) {
            $this->lastSentHeadersMap[strtolower((string) $name)] = (string) $val;
        }

        $sentRequest = AuthTokenMiddleware::getSentRequest($psrResponse);
        $psrRequest  = $response->transferStats?->getRequest() ?? $sentRequest;

        if (null !== $psrRequest) {
            foreach ($psrRequest->getHeaders() as $name => $values) {
                $this->lastSentHeadersMap[strtolower((string) $name)] = implode(', ', $values);
            }
        }

        if (null !== $sentRequest && $sentRequest !== $psrRequest) {
            foreach ($sentRequest->getHeaders() as $name => $values) {
                $this->lastSentHeadersMap[strtolower((string) $name)] = implode(', ', $values);
            }
        }

        $headerSource = $sentRequest ?? $psrRequest;
        if (null !== $headerSource) {
            $reqLines = [
                \sprintf(
                    '%s %s HTTP/%s',
                    $headerSource->getMethod(),
                    $headerSource->getRequestTarget(),
                    $headerSource->getProtocolVersion()
                ),
            ];

            foreach ($headerSource->getHeaders() as $name => $values) {
                foreach ($values as $value) {
                    $reqLines[] = \sprintf('%s: %s', $name, $value);
                }
            }
            $this->lastRequestHeaders = implode("\r\n", $reqLines)."\r\n";
        } else {
            $path     = parse_url($location, PHP_URL_PATH) ?: '/';
            $host     = parse_url($location, PHP_URL_HOST) ?: 'localhost';
            $reqLines = [
                \sprintf('POST %s HTTP/1.1', $path),
                \sprintf('Host: %s', $host),
            ];
            foreach ($this->lastSentHeadersMap as $name => $val) {
                $reqLines[] = \sprintf('%s: %s', $name, $val);
            }
            $this->lastRequestHeaders = implode("\r\n", $reqLines)."\r\n";
        }
    }

    /**
     * Check if an HTTP 500 response body is a SOAP Fault XML envelope.
     */
    protected function containsSoapFault(string $body): bool
    {
        if ('' === trim($body)) {
            return false;
        }

        return 1 === preg_match('/<([a-zA-Z0-9_-]+:)?Fault(\s|>)/i', $body);
    }
}
