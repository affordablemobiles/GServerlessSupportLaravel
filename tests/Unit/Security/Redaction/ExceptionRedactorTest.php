<?php

declare(strict_types=1);

namespace AffordableMobiles\GServerlessSupportLaravel\Tests\Unit\Security\Redaction;

use AffordableMobiles\GServerlessSupportLaravel\Http\Telemetry\Exceptions\UpstreamHttpException;
use AffordableMobiles\GServerlessSupportLaravel\Http\Telemetry\Exceptions\UpstreamServerException;
use AffordableMobiles\GServerlessSupportLaravel\Security\Redaction\ExceptionRedactor;
use AffordableMobiles\GServerlessSupportLaravel\Security\Redaction\UrlRedactor;
use GuzzleHttp\Psr7\NoSeekStream;
use GuzzleHttp\Psr7\Request as Psr7Request;
use GuzzleHttp\Psr7\Response as Psr7Response;
use GuzzleHttp\Psr7\StreamDecoratorTrait;
use GuzzleHttp\Psr7\Utils;
use Illuminate\Http\Client\Request as LaravelRequest;
use Illuminate\Http\Client\RequestException;
use Illuminate\Http\Client\Response as LaravelResponse;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\TestCase;
use Psr\Http\Message\StreamInterface;

/**
 * @internal
 */
#[CoversClass(ExceptionRedactor::class)]
#[CoversClass(UpstreamHttpException::class)]
final class ExceptionRedactorTest extends TestCase
{
    protected function tearDown(): void
    {
        UrlRedactor::resetCustomSensitiveQueryKeys();
        parent::tearDown();
    }

    public function testRedactsResponseBodyAndAttachedRequestExceptionBeforeTruncatingMidUserinfoAndMidQuery(): void
    {
        // 1. Cutoff lands mid-userinfo (before '@') for both RequestException (120 chars) and UpstreamServerException (120 chars)
        $userinfoBody = str_repeat('a', 96).' https://admin:SuperSecretPass99@backend.internal/v1/orders?page=1';
        $req          = new LaravelRequest(new Psr7Request('GET', 'https://api.example.com/v1/orders'));
        $psrResp      = new Psr7Response(502, [], $userinfoBody);
        $resp         = new LaravelResponse($psrResp);
        $prev         = $resp->toException();

        self::assertNotNull($prev);
        // Confirm Laravel's raw RequestException indeed cut right inside userinfo before sanitization
        self::assertStringContainsString('https://admin:SuperSecr (truncated...)', $prev->getMessage());

        $upstream = new UpstreamServerException($req, $resp, $prev, 120);

        self::assertStringNotContainsString('admin:', $upstream->getMessage());
        self::assertStringNotContainsString('SuperSecr', $upstream->getMessage());
        self::assertStringContainsString('https://[REDACTED]', $upstream->getMessage());

        self::assertStringNotContainsString('admin:', $prev->getMessage());
        self::assertStringNotContainsString('SuperSecr', $prev->getMessage());
        self::assertStringContainsString('https://[REDACTED]', $prev->getMessage());
        self::assertSame(0, $psrResp->getBody()->tell());

        // Calling RequestException::report() later must not re-populate an unsanitized message
        $prev->report();
        self::assertStringNotContainsString('SuperSecr', $prev->getMessage());

        // 2. Cutoff lands mid-query (inside sensitive parameter value) for both UpstreamServerException and RequestException
        $queryBody = str_repeat('b', 56)." https://api.example.com/items?filter='active'&api_key=TopSecretQueryKey999&sort=asc";
        $psrResp2  = new Psr7Response(500, [], $queryBody);
        $resp2     = new LaravelResponse($psrResp2);
        $prev2     = $resp2->toException();

        self::assertNotNull($prev2);
        // Confirm raw RequestException cut right inside the api_key value before sanitization
        self::assertStringContainsString('api_key=TopSecret (truncated...)', $prev2->getMessage());

        $upstream2 = new UpstreamServerException($req, $resp2, $prev2, 120);

        self::assertStringNotContainsString('TopSec', $upstream2->getMessage());
        self::assertStringContainsString('api_key=[RED', $upstream2->getMessage());
        self::assertStringNotContainsString('TopSec', $prev2->getMessage());
        self::assertStringContainsString('api_key=[RED', $prev2->getMessage());

        // 3. Oversized URL spanning beyond the bounded lookahead read is conservatively redacted
        $oversizedUrlBody = 'Error: https://admin:'.str_repeat('S', 5000).'@backend.internal/api';
        $psrResp3         = new Psr7Response(502, [], $oversizedUrlBody);
        $summary          = ExceptionRedactor::summarizeBody($psrResp3, 120);

        self::assertNotNull($summary);
        self::assertStringNotContainsString('admin', $summary);
        self::assertStringNotContainsString('SSSS', $summary);
        self::assertStringContainsString('https://[REDACTED]', $summary);
        self::assertStringEndsWith(' (truncated...)', $summary);
        self::assertSame(0, $psrResp3->getBody()->tell());

        // 4. Binary trailing byte at truncation boundary returns null, while split valid UTF-8 trims cleanly
        self::assertNull(
            ExceptionRedactor::summarizeBody(new Psr7Response(500, [], "Hello \xFFworld"), 7),
        );
        self::assertSame(
            'Hello  (truncated...)',
            ExceptionRedactor::summarizeBody(new Psr7Response(500, [], 'Hello é world'), 7),
        );
    }

    public function testSummarizeBodyHandlesBoundaryConditionsSafely(): void
    {
        self::assertNull(ExceptionRedactor::summarizeBody(new Psr7Response(500, [], 'body'), 0));
        self::assertNull(ExceptionRedactor::summarizeBody(new Psr7Response(500, [], 'body'), -10));
        self::assertNull(ExceptionRedactor::summarizeBody(new Psr7Response(500, [], ''), 50));

        $nonSeekable = new Psr7Response(500, [], new NoSeekStream(Utils::streamFor('non-seekable body')));
        self::assertNull(ExceptionRedactor::summarizeBody($nonSeekable, 50));

        $shortResp = new Psr7Response(500, [], 'Error calling https://user:pass@api.example.com/v1?api_key=Secret123');
        self::assertSame(
            'Error calling https://[REDACTED]@api.example.com/v1?api_key=[REDACTED]',
            ExceptionRedactor::summarizeBody($shortResp, 200),
        );
        self::assertSame(0, $shortResp->getBody()->tell());
    }

    public function testRedactChainPreservesIdentityScrubsErrorsAndExceptionsAndOptionallyDetaches(): void
    {
        $root  = new \Error('Inner error https://user:rootpass@db.internal/connect?password=SecretRoot');
        $mid   = new \RuntimeException('Middle https://api.example.com/v1?token=SecretMid', 0, $root);
        $outer = new \LogicException('Outer https://api.example.com/v2?api_key=SecretOuter', 0, $mid);

        $returned = ExceptionRedactor::redactChain($outer, false);

        self::assertSame($outer, $returned);
        self::assertSame($mid, $outer->getPrevious());
        self::assertSame($root, $mid->getPrevious());
        self::assertSame('Outer https://api.example.com/v2?api_key=[REDACTED]', $outer->getMessage());
        self::assertSame('Middle https://api.example.com/v1?token=[REDACTED]', $mid->getMessage());
        self::assertSame('Inner error https://[REDACTED]@db.internal/connect?password=[REDACTED]', $root->getMessage());

        // Now detach previous on outer exception
        ExceptionRedactor::redactChain($outer, true);
        self::assertNull($outer->getPrevious());
    }

    public function testRedactChainFallsBackWhenRequestExceptionStreamThrowsAndStillScrubsAndDetachesChain(): void
    {
        $innerStream    = Utils::streamFor('Error https://admin:SuperSecret@api.example.com/v1?api_key=LEAKED_KEY');
        $throwingStream = new class($innerStream) implements StreamInterface {
            use StreamDecoratorTrait;

            private StreamInterface $stream;
            private int $rewinds = 0;

            public function rewind(): void
            {
                ++$this->rewinds;
                if ($this->rewinds >= 3) {
                    throw new \RuntimeException('Stream closed');
                }

                $this->stream->rewind();
            }
        };

        $reqEx = new RequestException(new LaravelResponse(new Psr7Response(502, [], $throwingStream)));
        $prev  = new \RuntimeException('Prev https://user:PrevSecret@db.internal/x?token=PREV_LEAK');

        $prevProp = new \ReflectionProperty(\Exception::class, 'previous');
        $prevProp->setValue($reqEx, $prev);

        ExceptionRedactor::redactChain($reqEx, true);

        self::assertStringNotContainsString('SuperSecret', $reqEx->getMessage());
        self::assertStringNotContainsString('LEAKED_KEY', $reqEx->getMessage());
        self::assertStringContainsString('https://[REDACTED]@api.example.com/v1?api_key=[REDACTED]', $reqEx->getMessage());
        self::assertTrue($reqEx->hasBeenSummarized);
        self::assertNull($reqEx->getPrevious());
        self::assertSame('Prev https://[REDACTED]@db.internal/x?token=[REDACTED]', $prev->getMessage());
    }

    public function testRedactChainHandlesUntruncatedRequestExceptionHeadersAndBody(): void
    {
        RequestException::dontTruncate();

        try {
            $psrResp = new Psr7Response(
                502,
                ['X-Debug-Url' => 'https://user:HeaderSecret@api.example.com/v1?api_key=HDR_KEY'],
                'Body https://user:BodySecret@api.example.com/v2?token=BODY_TOK',
            );
            $reqEx = new RequestException(new LaravelResponse($psrResp));

            ExceptionRedactor::redactChain($reqEx, false);

            self::assertStringNotContainsString('HeaderSecret', $reqEx->getMessage());
            self::assertStringNotContainsString('HDR_KEY', $reqEx->getMessage());
            self::assertStringNotContainsString('BodySecret', $reqEx->getMessage());
            self::assertStringNotContainsString('BODY_TOK', $reqEx->getMessage());
            self::assertStringContainsString('https://[REDACTED]@api.example.com/v1?api_key=[REDACTED]', $reqEx->getMessage());
            self::assertStringContainsString('https://[REDACTED]@api.example.com/v2?token=[REDACTED]', $reqEx->getMessage());
            self::assertTrue($reqEx->hasBeenSummarized);
        } finally {
            RequestException::truncate();
        }
    }
}
