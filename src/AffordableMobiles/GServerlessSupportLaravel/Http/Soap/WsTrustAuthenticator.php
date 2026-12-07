<?php

declare(strict_types=1);

namespace AffordableMobiles\GServerlessSupportLaravel\Http\Soap;

use AffordableMobiles\GServerlessSupportLaravel\Http\Auth\Contracts\RequestAuthenticatorInterface;
use AffordableMobiles\GServerlessSupportLaravel\Http\Auth\Exceptions\TokenExchangeException;
use AffordableMobiles\GServerlessSupportLaravel\Http\Auth\TokenCache;
use AffordableMobiles\GServerlessSupportLaravel\Http\Support\HeaderValueResolver;
use AffordableMobiles\GServerlessSupportLaravel\Security\Certificates\CertificateMaterializer;
use AffordableMobiles\GServerlessSupportLaravel\Security\Redaction\ExceptionRedactor;
use AffordableMobiles\GServerlessSupportLaravel\Security\Redaction\UrlRedactor;
use AffordableMobiles\GServerlessSupportLaravel\Trace\Instrumentation\SimpleSpan;
use GuzzleHttp\Psr7\Request as Psr7Request;
use GuzzleHttp\Psr7\Utils;
use Illuminate\Support\Facades\Http;
use OpenTelemetry\API\Instrumentation\CachedInstrumentation;
use Psr\Http\Message\RequestInterface;

class WsTrustAuthenticator implements RequestAuthenticatorInterface
{
    public const DEFAULT_FALLBACK_TTL   = 1800;
    public const DEFAULT_BUFFER_SECONDS = 60;
    public const DEFAULT_TRUST_NS       = 'http://docs.oasis-open.org/ws-sx/ws-trust/200512/';
    public const DEFAULT_REQUEST_TYPE   = 'http://docs.oasis-open.org/ws-sx/ws-trust/200512/Issue';
    public const DEFAULT_SOAP_ACTION    = 'http://docs.oasis-open.org/ws-sx/ws-trust/200512/RST/Issue';
    public const DEFAULT_WSSE_NS        = 'http://docs.oasis-open.org/wss/2004/01/oasis-200401-wss-wssecurity-secext-1.0.xsd';

    protected ?string $lastCacheKey = null;

    /**
     * @param string              $stsUrl           STS endpoint URL (location)
     * @param string              $tokenType        TokenType URI
     * @param array<string,mixed> $claims           Associative array of claims (scalars or callables)
     * @param null|string         $stsWsdl          Optional local path or URL to the STS WSDL
     * @param string              $stsOperation     WSDL operation name when stsWsdl is used (default 'Issue')
     * @param string              $requestType      WS-Trust RequestType URI
     * @param string              $soapAction       SOAPAction header for WSDL-less STS POST
     * @param string              $trustNamespace   WS-Trust XML namespace
     * @param string              $wsseNamespace    WS-Security XML namespace
     * @param null|array|string   $cert             Optional mTLS client cert (PEM or path)
     * @param null|array|string   $key              Optional mTLS private key (PEM or path)
     * @param null|string         $certPassword     Optional certificate passphrase
     * @param bool                $inMemoryCert     Whether to use in-memory cURL cert blobs (default true)
     * @param array<string,mixed> $stsClientOptions Additional Guzzle/Http options for STS request
     * @param int                 $fallbackTtl      Fallback cache TTL in seconds (default 1800)
     * @param int                 $bufferSeconds    Expiry buffer in seconds (default 60)
     */
    public function __construct(
        protected readonly string $stsUrl,
        protected readonly string $tokenType,
        protected readonly array $claims = [],
        protected readonly ?string $stsWsdl = null,
        protected readonly string $stsOperation = 'Issue',
        protected readonly string $requestType = self::DEFAULT_REQUEST_TYPE,
        protected readonly string $soapAction = self::DEFAULT_SOAP_ACTION,
        protected readonly string $trustNamespace = self::DEFAULT_TRUST_NS,
        protected readonly string $wsseNamespace = self::DEFAULT_WSSE_NS,
        #[\SensitiveParameter]
        protected readonly array|string|null $cert = null,
        #[\SensitiveParameter]
        protected readonly array|string|null $key = null,
        #[\SensitiveParameter]
        protected readonly ?string $certPassword = null,
        protected readonly bool $inMemoryCert = true,
        #[\SensitiveParameter]
        protected readonly array $stsClientOptions = [],
        protected readonly int $fallbackTtl = self::DEFAULT_FALLBACK_TTL,
        protected readonly int $bufferSeconds = self::DEFAULT_BUFFER_SECONDS,
    ) {}

    public function authenticate(RequestInterface $request, #[\SensitiveParameter] array &$options = []): RequestInterface
    {
        if (null !== $this->cert && '' !== $this->cert) {
            CertificateMaterializer::bindToRequestOptions(
                $options,
                $this->cert,
                $this->key,
                $this->certPassword,
                null,
                $this->inMemoryCert,
            );
        }

        $bodyStream = $request->getBody();
        $body       = (string) $bodyStream;
        if ($bodyStream->isSeekable()) {
            try {
                $bodyStream->rewind();
            } catch (\Throwable) {
                $request = $request->withBody(Utils::streamFor($body));
            }
        } else {
            $request = $request->withBody(Utils::streamFor($body));
        }

        // Never authenticate an STS RequestSecurityToken request or non-SOAP request (e.g. GET ?wsdl)
        if ('' === $body || str_contains($body, 'RequestSecurityToken') || !str_contains($body, 'Envelope')) {
            return $request;
        }

        $tokenXml   = $this->getSecurityToken($options, $request);
        $updatedXml = $this->injectSecurityHeaderIntoSoapEnvelope($body, $tokenXml);
        $stream     = Utils::streamFor($updatedXml);

        return $request
            ->withBody($stream)
            ->withHeader('Content-Length', (string) $stream->getSize())
        ;
    }

    /**
     * Retrieve (and cache) the WS-Trust security token XML fragment.
     *
     * @param array<string,mixed> $options
     */
    public function getSecurityToken(#[\SensitiveParameter] array $options = [], ?RequestInterface $request = null): string
    {
        $resolvedClaims     = $this->resolveClaims($request);
        $cacheKey           = $this->getCacheKey($request, $resolvedClaims, $options);
        $this->lastCacheKey = $cacheKey;

        // Phase 3: Trace WS-Trust cached lookup hit vs miss
        $instrumentation = new CachedInstrumentation('io.opentelemetry.contrib.php.guzzle');
        $cacheHit        = TokenCache::has($cacheKey);

        SimpleSpan::pre($instrumentation, 'OutboundAuth/resolveWsTrustToken', [
            'auth.ws_trust_cache_hit' => $cacheHit ? 'true' : 'false',
            'auth.sts_url'            => UrlRedactor::redact($this->stsUrl),
            'auth.token_type'         => $this->tokenType,
        ]);

        try {
            $tokenXml = TokenCache::remember(
                $cacheKey,
                fn (): array => $this->fetchToken($options, $request, $resolvedClaims),
                $this->fallbackTtl,
                $this->bufferSeconds,
            );
            SimpleSpan::post(['auth.ws_trust_status' => 'success']);
        } catch (\Throwable $e) {
            SimpleSpan::post([
                'auth.ws_trust_status' => 'error',
                'auth.ws_trust_error'  => UrlRedactor::redactInText($e->getMessage()),
            ], $e);

            throw $e;
        }

        return $tokenXml;
    }

    /**
     * Invalidate cached WS-Trust security token.
     */
    public function invalidateToken(?RequestInterface $request = null): bool
    {
        $key = $this->lastCacheKey ?? $this->getCacheKey($request);

        return TokenCache::forget($key);
    }

    /**
     * @param null|array<string,string> $resolvedClaims
     * @param array<string,mixed>       $runtimeOptions
     */
    protected function getCacheKey(?RequestInterface $request = null, ?array $resolvedClaims = null, #[\SensitiveParameter] array $runtimeOptions = []): string
    {
        $claims = $resolvedClaims ?? $this->resolveClaims($request);

        $runtimeCert = $runtimeOptions['cert']    ?? null;
        $runtimeKey  = $runtimeOptions['ssl_key'] ?? null;
        $runtimeBlob = isset($runtimeOptions['curl']) && \is_array($runtimeOptions['curl']) && \defined('CURLOPT_SSLCERT_BLOB')
            ? ($runtimeOptions['curl'][CURLOPT_SSLCERT_BLOB] ?? null)
            : null;
        $runtimeKeyBlob = isset($runtimeOptions['curl']) && \is_array($runtimeOptions['curl']) && \defined('CURLOPT_SSLKEY_BLOB')
            ? ($runtimeOptions['curl'][CURLOPT_SSLKEY_BLOB] ?? null)
            : null;

        $certIdentity = array_filter([
            'cert'               => $this->cert,
            'key'                => $this->key,
            'cert_password_hash' => null !== $this->certPassword && '' !== $this->certPassword ? hash('sha256', $this->certPassword) : null,
            'runtime_cert'       => $runtimeCert,
            'runtime_key'        => $runtimeKey,
            'runtime_blob'       => $runtimeBlob,
            'runtime_key_blob'   => $runtimeKeyBlob,
        ], static fn (mixed $v): bool => null !== $v && '' !== $v);

        return TokenCache::key([
            'driver'             => 'ws_trust',
            'sts_url'            => $this->stsUrl,
            'sts_wsdl'           => $this->stsWsdl ?? '',
            'sts_operation'      => $this->stsOperation,
            'request_type'       => $this->requestType,
            'trust_namespace'    => $this->trustNamespace,
            'token_type'         => $this->tokenType,
            'claims'             => $claims,
            'cert_identity'      => $certIdentity,
            'sts_client_options' => $this->stsClientOptions,
        ]);
    }

    /**
     * Resolve claims, skipping null or empty string values.
     *
     * @return array<string,string>
     */
    protected function resolveClaims(?RequestInterface $request = null): array
    {
        $resolved = [];
        foreach ($this->claims as $claimKey => $claimVal) {
            if (null === $claimVal) {
                continue;
            }
            $rawVal = HeaderValueResolver::resolve($claimVal, $request);
            $val    = \is_array($rawVal) ? implode(',', $rawVal) : $rawVal;
            if ('' !== $val) {
                $resolved[(string) $claimKey] = $val;
            }
        }

        return $resolved;
    }

    /**
     * Execute STS Issue request and extract the <wsse:Security> / SAML token XML.
     *
     * @param array<string,mixed>       $runtimeOptions
     * @param null|array<string,string> $resolvedClaims
     *
     * @return array{token: string, expires_in: int}
     */
    protected function fetchToken(#[\SensitiveParameter] array $runtimeOptions = [], ?RequestInterface $request = null, ?array $resolvedClaims = null): array
    {
        $resolvedClaims ??= $this->resolveClaims($request);

        $clientOptions = array_merge([
            'timeout'         => 15,
            'connect_timeout' => 5,
        ], $this->stsClientOptions);

        if (isset($runtimeOptions['proxy']) && !isset($clientOptions['proxy'])) {
            $clientOptions['proxy'] = $runtimeOptions['proxy'];
        }
        if (isset($runtimeOptions['verify']) && !isset($clientOptions['verify'])) {
            $clientOptions['verify'] = $runtimeOptions['verify'];
        }
        if (isset($runtimeOptions['cert']) && !isset($clientOptions['cert'])) {
            $clientOptions['cert'] = $runtimeOptions['cert'];
        }
        if (isset($runtimeOptions['ssl_key']) && !isset($clientOptions['ssl_key'])) {
            $clientOptions['ssl_key'] = $runtimeOptions['ssl_key'];
        }
        if (isset($runtimeOptions['curl']) && \is_array($runtimeOptions['curl'])) {
            $clientOptions['curl'] = array_replace($runtimeOptions['curl'], $clientOptions['curl'] ?? []);
        }

        if (null !== $this->cert && '' !== $this->cert) {
            CertificateMaterializer::bindToRequestOptions(
                $clientOptions,
                $this->cert,
                $this->key,
                $this->certPassword,
                null,
                $this->inMemoryCert,
            );
        }

        if (!empty($clientOptions['proxy']) && \is_string($clientOptions['proxy']) && !str_contains($clientOptions['proxy'], '://')) {
            $clientOptions['proxy'] = 'http://'.$clientOptions['proxy'];
        }

        if (!empty($clientOptions['headers']) && \is_array($clientOptions['headers'])) {
            $stsRequest               = $request ?? new Psr7Request('POST', $this->stsUrl);
            $clientOptions['headers'] = HeaderValueResolver::resolveAll($clientOptions['headers'], $stsRequest);
        }

        $clientOptions['_gserverless_auth_applied'] = true;

        $sanitizedStsUrl = UrlRedactor::redact($this->stsUrl);

        // Phase 3: Trace outbound WS-Trust SAML token exchange request
        $instrumentation = new CachedInstrumentation('io.opentelemetry.contrib.php.guzzle');
        SimpleSpan::pre($instrumentation, 'OutboundAuth/fetchWsTrustToken', [
            'auth.sts_url'   => $sanitizedStsUrl,
            'auth.wsdl_mode' => (null !== $this->stsWsdl && '' !== $this->stsWsdl) ? 'true' : 'false',
        ]);

        try {
            $pendingRequest = Http::withOptions($clientOptions);

            $useWsdl = null !== $this->stsWsdl
                && ''       !== $this->stsWsdl
                && (file_exists($this->stsWsdl) || str_starts_with($this->stsWsdl, 'http://') || str_starts_with($this->stsWsdl, 'https://'));

            if ($useWsdl) {
                $params              = new \stdClass();
                $params->RequestType = new \SoapVar($this->requestType, XSD_ANYTYPE, '', '', '', $this->trustNamespace);
                $params->TokenType   = new \SoapVar($this->tokenType, XSD_ANYTYPE, '', '', '', $this->trustNamespace);

                if (!empty($resolvedClaims)) {
                    $claimsObj = new \stdClass();
                    foreach ($resolvedClaims as $claimKey => $claimVal) {
                        if ('' !== $claimVal) {
                            $claimsObj->{$claimKey} = new \SoapVar($claimVal, XSD_ANYTYPE, '', '', '', $this->trustNamespace);
                        }
                    }
                    $params->Claims = new \SoapVar($claimsObj, SOAP_ENC_OBJECT, '', '', '', $this->trustNamespace);
                }

                try {
                    $soapClient = $pendingRequest->soap($this->stsWsdl, [
                        'location'   => $this->stsUrl,
                        'trace'      => true,
                        'exceptions' => true,
                    ]);
                    $soapClient->{$this->stsOperation}(new \SoapVar($params, SOAP_ENC_OBJECT));
                    $rawXmlResponse = (string) $soapClient->__getLastResponse();
                } catch (\Throwable $e) {
                    $host = parse_url($this->stsUrl, PHP_URL_HOST) ?? 'unknown-host';
                    ExceptionRedactor::redactChain($e, true);

                    throw new TokenExchangeException(
                        message: \sprintf("[%s] SOAP %s -> STS Token Exchange Error\nURL: %s\nResponse summary:\n%s", $host, $this->stsOperation, $sanitizedStsUrl, UrlRedactor::redactInText($e->getMessage())),
                        code: (int) $e->getCode(),
                        previous: $e,
                        tokenEndpoint: $sanitizedStsUrl,
                    );
                }
            } else {
                $rstXml = $this->buildRstSoapEnvelope($resolvedClaims);

                try {
                    $response = $pendingRequest
                        ->withHeaders([
                            'Content-Type' => 'text/xml; charset=utf-8',
                            'SOAPAction'   => '"'.trim($this->soapAction, '"').'"',
                        ])
                        ->withBody($rstXml, 'text/xml; charset=utf-8')
                        ->post($this->stsUrl)
                    ;

                    if ($response->failed()) {
                        $host        = parse_url($this->stsUrl, PHP_URL_HOST) ?? 'unknown-host';
                        $psrResponse = $response->toPsrResponse();
                        $bodySummary = ExceptionRedactor::summarizeBody($psrResponse) ?? 'No response body';

                        throw new TokenExchangeException(
                            message: \sprintf("[%s] POST -> %d %s\nURL: %s\nResponse summary:\n%s", $host, $response->status(), $response->reason(), $sanitizedStsUrl, $bodySummary),
                            code: $response->status(),
                            tokenEndpoint: $sanitizedStsUrl,
                            response: $psrResponse,
                        );
                    }

                    $rawXmlResponse = $response->body();
                } catch (TokenExchangeException $e) {
                    throw $e;
                } catch (\Throwable $e) {
                    $host = parse_url($this->stsUrl, PHP_URL_HOST) ?? 'unknown-host';
                    ExceptionRedactor::redactChain($e, true);

                    throw new TokenExchangeException(
                        message: \sprintf("[%s] POST -> STS Connection Error\nURL: %s\nResponse summary:\n%s", $host, $sanitizedStsUrl, UrlRedactor::redactInText($e->getMessage())),
                        code: (int) $e->getCode(),
                        previous: $e,
                        tokenEndpoint: $sanitizedStsUrl,
                    );
                }
            }

            $tokenXml  = $this->extractSecurityTokenXml($rawXmlResponse);
            $expiresIn = $this->extractTokenExpiresIn($rawXmlResponse) ?? $this->fallbackTtl;

            SimpleSpan::post([
                'auth.ws_trust_exchange' => 'success',
                'auth.token_expires_in'  => (string) $expiresIn,
            ]);

            return [
                'token'      => $tokenXml,
                'expires_in' => $expiresIn,
            ];
        } catch (\Throwable $e) {
            SimpleSpan::post([
                'auth.ws_trust_exchange'       => 'error',
                'auth.ws_trust_exchange_error' => UrlRedactor::redactInText($e->getMessage()),
            ], $e);

            throw $e;
        }
    }

    /**
     * Extract remaining token lifetime in seconds from <wsu:Expires> or SAML NotOnOrAfter if present.
     */
    protected function extractTokenExpiresIn(#[\SensitiveParameter] string $rawXmlResponse): ?int
    {
        $doc                   = new \DOMDocument();
        $prevUseInternalErrors = libxml_use_internal_errors(true);
        $loaded                = $doc->loadXML($rawXmlResponse, LIBXML_NONET);
        libxml_clear_errors();
        libxml_use_internal_errors($prevUseInternalErrors);

        if (!$loaded) {
            return null;
        }

        $xpath = new \DOMXPath($doc);

        // 1. Check WS-Trust <Lifetime><Expires>
        $expiresNodes = $xpath->query('//*[local-name()="Lifetime"]/*[local-name()="Expires"]');
        if (false !== $expiresNodes && $expiresNodes->length > 0) {
            $text = trim((string) $expiresNodes->item(0)?->textContent);
            if ('' !== $text) {
                $ts = strtotime($text);
                if (false !== $ts) {
                    return max(0, $ts - time());
                }
            }
        }

        // 2. Check SAML <Conditions NotOnOrAfter="..."> or <SubjectConfirmationData NotOnOrAfter="...">
        $notOnOrAfterNodes = $xpath->query('//@NotOnOrAfter');
        if (false !== $notOnOrAfterNodes && $notOnOrAfterNodes->length > 0) {
            $text = trim((string) $notOnOrAfterNodes->item(0)?->nodeValue);
            if ('' !== $text) {
                $ts = strtotime($text);
                if (false !== $ts) {
                    return max(0, $ts - time());
                }
            }
        }

        return null;
    }

    /**
     * Build a WSDL-less SOAP 1.1 RequestSecurityToken XML envelope.
     *
     * @param array<string,string> $resolvedClaims
     */
    protected function buildRstSoapEnvelope(array $resolvedClaims): string
    {
        $doc               = new \DOMDocument('1.0', 'UTF-8');
        $doc->formatOutput = false;

        $soapEnvNs = 'http://schemas.xmlsoap.org/soap/envelope/';
        $envelope  = $doc->createElementNS($soapEnvNs, 'soapenv:Envelope');
        $envelope->setAttributeNS('http://www.w3.org/2000/xmlns/', 'xmlns:wst', $this->trustNamespace);
        $doc->appendChild($envelope);

        $body = $doc->createElementNS($soapEnvNs, 'soapenv:Body');
        $envelope->appendChild($body);

        $rst = $doc->createElementNS($this->trustNamespace, 'wst:RequestSecurityToken');
        $body->appendChild($rst);

        $reqType = $doc->createElementNS($this->trustNamespace, 'wst:RequestType');
        $reqType->appendChild($doc->createTextNode($this->requestType));
        $rst->appendChild($reqType);

        $tokType = $doc->createElementNS($this->trustNamespace, 'wst:TokenType');
        $tokType->appendChild($doc->createTextNode($this->tokenType));
        $rst->appendChild($tokType);

        if (!empty($resolvedClaims)) {
            $claimsEl = $doc->createElementNS($this->trustNamespace, 'wst:Claims');
            foreach ($resolvedClaims as $claimKey => $claimVal) {
                $claimNode = $doc->createElementNS($this->trustNamespace, 'wst:'.$claimKey);
                $claimNode->appendChild($doc->createTextNode($claimVal));
                $claimsEl->appendChild($claimNode);
            }
            $rst->appendChild($claimsEl);
        }

        return (string) $doc->saveXML();
    }

    /**
     * Extract the security token XML from the STS SOAP response.
     */
    protected function extractSecurityTokenXml(#[\SensitiveParameter] string $rawXmlResponse): string
    {
        $sanitizedStsUrl = UrlRedactor::redact($this->stsUrl);

        if ('' === trim($rawXmlResponse)) {
            throw new TokenExchangeException(
                message: \sprintf('[%s] STS returned empty response body', parse_url($this->stsUrl, PHP_URL_HOST) ?? 'unknown-host'),
                tokenEndpoint: $sanitizedStsUrl,
            );
        }

        $doc                   = new \DOMDocument();
        $prevUseInternalErrors = libxml_use_internal_errors(true);
        $loaded                = $doc->loadXML($rawXmlResponse, LIBXML_NONET);
        libxml_clear_errors();
        libxml_use_internal_errors($prevUseInternalErrors);

        if (!$loaded) {
            throw new TokenExchangeException(
                message: \sprintf('[%s] STS returned malformed XML response', parse_url($this->stsUrl, PHP_URL_HOST) ?? 'unknown-host'),
                tokenEndpoint: $sanitizedStsUrl,
            );
        }

        $xpath = new \DOMXPath($doc);

        $requestedTokenNodes = $xpath->query('//*[local-name()="RequestedSecurityToken"]');
        if (false !== $requestedTokenNodes && $requestedTokenNodes->length > 0) {
            $container = $requestedTokenNodes->item(0);
            if ($container instanceof \DOMNode) {
                $innerXml = $this->extractInnerElementXml($doc, $xpath, $container);
                if ('' !== $innerXml) {
                    return $innerXml;
                }
            }
        }

        $rstrNodes = $xpath->query('//*[local-name()="RequestSecurityTokenResponse"]');
        if (false !== $rstrNodes && $rstrNodes->length > 0) {
            $rstr = $rstrNodes->item(0);
            if ($rstr instanceof \DOMNode) {
                $securityNodes = $xpath->query('./*[local-name()="Security"]', $rstr);
                if (false !== $securityNodes && $securityNodes->length > 0) {
                    $secNode = $securityNodes->item(0);
                    if ($secNode instanceof \DOMElement) {
                        return $this->serializeElementWithInScopeNamespaces($doc, $xpath, $secNode);
                    }
                }

                $innerXml = $this->extractInnerElementXml($doc, $xpath, $rstr);
                if ('' !== $innerXml) {
                    return $innerXml;
                }
            }
        }

        throw new TokenExchangeException(
            message: \sprintf('[%s] STS response did not contain a RequestSecurityTokenResponse or RequestedSecurityToken element', parse_url($this->stsUrl, PHP_URL_HOST) ?? 'unknown-host'),
            tokenEndpoint: $sanitizedStsUrl,
        );
    }

    /**
     * Extract inner child element XML from a container DOMNode while preserving inherited namespaces.
     */
    protected function extractInnerElementXml(\DOMDocument $doc, \DOMXPath $xpath, \DOMNode $container): string
    {
        $parts = [];
        foreach ($container->childNodes as $child) {
            if ($child instanceof \DOMElement) {
                $parts[] = $this->serializeElementWithInScopeNamespaces($doc, $xpath, $child);
            }
        }

        return implode('', $parts);
    }

    /**
     * Materialize any in-scope ancestor XML namespace declarations onto the element before serializing
     * so standalone reparsing preserves all namespace bindings.
     */
    protected function serializeElementWithInScopeNamespaces(\DOMDocument $doc, \DOMXPath $xpath, \DOMElement $element): string
    {
        $nsNodes = $xpath->query('namespace::*', $element);
        if (false !== $nsNodes) {
            foreach ($nsNodes as $nsNode) {
                $prefix = (string) ($nsNode->localName ?? '');
                $uri    = (string) ($nsNode->nodeValue ?? '');

                if ('' === $uri || 'xml' === $prefix) {
                    continue;
                }

                if ('' === $prefix || 'xmlns' === $prefix) {
                    if (!$element->hasAttribute('xmlns')) {
                        $element->setAttributeNS('http://www.w3.org/2000/xmlns/', 'xmlns', $uri);
                    }
                } else {
                    $attrName = 'xmlns:'.$prefix;
                    if (!$element->hasAttribute($attrName)) {
                        $element->setAttributeNS('http://www.w3.org/2000/xmlns/', $attrName, $uri);
                    }
                }
            }
        }

        return trim((string) $doc->saveXML($element));
    }

    /**
     * Inject the <wsse:Security> token node into the outgoing SOAP <Header>.
     */
    protected function injectSecurityHeaderIntoSoapEnvelope(string $soapEnvelopeXml, #[\SensitiveParameter] string $securityTokenXml): string
    {
        if (!str_contains($soapEnvelopeXml, 'Envelope') || str_contains($soapEnvelopeXml, 'RequestSecurityToken')) {
            return $soapEnvelopeXml;
        }

        $doc                   = new \DOMDocument();
        $prevUseInternalErrors = libxml_use_internal_errors(true);
        $loaded                = $doc->loadXML($soapEnvelopeXml, LIBXML_NONET);
        libxml_clear_errors();
        libxml_use_internal_errors($prevUseInternalErrors);

        if (!$loaded || !$doc->documentElement instanceof \DOMElement) {
            return $soapEnvelopeXml;
        }

        $envelope = $doc->documentElement;
        $xpath    = new \DOMXPath($doc);

        $headerNodes = $xpath->query('./*[local-name()="Header"]', $envelope);
        $headerNode  = (false !== $headerNodes && $headerNodes->length > 0) ? $headerNodes->item(0) : null;

        if (!$headerNode instanceof \DOMElement) {
            $prefix     = $envelope->prefix;
            $headerTag  = (null !== $prefix && '' !== $prefix) ? $prefix.':Header' : 'Header';
            $headerNode = null !== $envelope->namespaceURI && '' !== $envelope->namespaceURI
                ? $doc->createElementNS($envelope->namespaceURI, $headerTag)
                : $doc->createElement($headerTag);

            $bodyNodes = $xpath->query('./*[local-name()="Body"]', $envelope);
            $bodyNode  = (false !== $bodyNodes && $bodyNodes->length > 0) ? $bodyNodes->item(0) : null;

            if ($bodyNode instanceof \DOMNode) {
                $envelope->insertBefore($headerNode, $bodyNode);
            } else {
                $envelope->appendChild($headerNode);
            }
        }

        $tokenDoc              = new \DOMDocument();
        $prevUseInternalErrors = libxml_use_internal_errors(true);
        $tokenLoaded           = $tokenDoc->loadXML($securityTokenXml, LIBXML_NONET);
        libxml_clear_errors();
        libxml_use_internal_errors($prevUseInternalErrors);

        if ($tokenLoaded && $tokenDoc->documentElement instanceof \DOMElement) {
            $existingSecurityNodes = $xpath->query('./*[local-name()="Security"]', $headerNode);
            if (false !== $existingSecurityNodes) {
                foreach ($existingSecurityNodes as $existingSec) {
                    $headerNode->removeChild($existingSec);
                }
            }

            $tokenRoot = $tokenDoc->documentElement;
            if ('Security' === $tokenRoot->localName) {
                $imported = $doc->importNode($tokenRoot, true);
                $headerNode->appendChild($imported);
            } else {
                $securityEl = $doc->createElementNS($this->wsseNamespace, 'wsse:Security');
                $imported   = $doc->importNode($tokenRoot, true);
                $securityEl->appendChild($imported);
                $headerNode->appendChild($securityEl);
            }
        }

        return (string) $doc->saveXML();
    }
}
