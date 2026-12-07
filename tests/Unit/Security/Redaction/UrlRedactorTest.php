<?php

declare(strict_types=1);

namespace AffordableMobiles\GServerlessSupportLaravel\Tests\Unit\Security\Redaction;

use AffordableMobiles\GServerlessSupportLaravel\Security\Redaction\UrlRedactor;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\TestCase;

/**
 * @internal
 */
#[CoversClass(UrlRedactor::class)]
final class UrlRedactorTest extends TestCase
{
    protected function tearDown(): void
    {
        UrlRedactor::resetCustomSensitiveQueryKeys();
        parent::tearDown();
    }

    public function testRedactsCustomRegisteredSensitiveQueryKeysAndResetsCleanly(): void
    {
        $url = 'https://api.example.com/v1/items?partner_auth=Secret999&nested[partner_auth]=Secret888&page=2';

        self::assertSame($url, UrlRedactor::redact($url));

        UrlRedactor::registerSensitiveQueryKey('  Partner_Auth  ');
        UrlRedactor::registerSensitiveQueryKey('   ');

        self::assertSame(
            'https://api.example.com/v1/items?partner_auth=[REDACTED]&nested[partner_auth]=[REDACTED]&page=2',
            UrlRedactor::redact($url),
        );

        UrlRedactor::resetCustomSensitiveQueryKeys();

        self::assertSame($url, UrlRedactor::redact($url));
    }

    public function testRedactsPathSecretsWhilePreservingSafeSegmentsEmailsAndFilenames(): void
    {
        self::assertSame('', UrlRedactor::redactPath(''));
        self::assertSame('/', UrlRedactor::redactPath('/'));

        // Credential prefix redacts following segment unless it is a safe action segment
        self::assertSame(
            '/v1/tokens/[REDACTED]/details/',
            UrlRedactor::redactPath('/v1/tokens/my-secret-value/details/'),
        );
        self::assertSame(
            '/v1/tokens/refresh',
            UrlRedactor::redactPath('/v1/tokens/refresh'),
        );

        // Matrix params, inline key=value segments, JWTs, bot tokens, well-known prefixes, and high-entropy tokens
        $jwt      = 'eyJhbGciOiJIUzI1NiJ9.eyJzdWIiOiIxMjM0NTY3ODkwIn0.sig123456';
        $hexToken = str_repeat('ab12', 8);
        $opaque   = 'AbCdEf1234567890GhIjKlMn';
        self::assertSame(
            '/v1/items;jsessionid=[REDACTED]/api_key=[REDACTED]/bot[REDACTED]/[REDACTED]/[REDACTED]/[REDACTED]/[REDACTED]',
            UrlRedactor::redactPath("/v1/items;jsessionid=SESS123/api_key=RAWKEY/bot123456:ABC-DEF12345/{$jwt}/sk_live_1234567890/{$hexToken}/{$opaque}"),
        );

        // Emails, service accounts, and filenames with extensions are preserved
        self::assertSame(
            '/v1/projects/-/serviceAccounts/signer@example.iam.gserviceaccount.com:signBlob/schema.xsd',
            UrlRedactor::redactPath('/v1/projects/-/serviceAccounts/signer@example.iam.gserviceaccount.com:signBlob/schema.xsd'),
        );
    }

    public function testPreservesValidHostPortAndIpv6LiteralsAndRedactsTruncatedUserinfo(): void
    {
        self::assertSame(
            'https://api.example.com:8443/v1/items?page=1',
            UrlRedactor::redact('https://api.example.com:8443/v1/items?page=1'),
        );
        self::assertSame(
            'http://[::1]:8080/health',
            UrlRedactor::redact('http://[::1]:8080/health'),
        );
        self::assertSame(
            'Failed: https://[REDACTED] (truncated...)',
            UrlRedactor::redactInText('Failed: https://admin:1234 (truncated...)'),
        );
        self::assertSame(
            '{"url":"https:\/\/[REDACTED] (truncated...)"}',
            UrlRedactor::redactInText('{"url":"https:\/\/admin:1234 (truncated...)"}'),
        );
    }

    public function testRedactsIncompleteTrailingUrlsPlainAndJsonEscaped(): void
    {
        self::assertSame(
            'Prefix https://[REDACTED]',
            UrlRedactor::redactIncompleteTrailingUrl('Prefix https://admin:SuperSecretWithoutEnd'),
        );
        self::assertSame(
            '{"url":"https:\/\/[REDACTED]',
            UrlRedactor::redactIncompleteTrailingUrl('{"url":"https:\/\/admin:SuperSecretWithoutEnd'),
        );
        self::assertSame(
            'No URL here',
            UrlRedactor::redactIncompleteTrailingUrl('No URL here'),
        );
    }

    public function testRedactsJsonEscapedUrlsInDiagnosticBodies(): void
    {
        $body      = '{"error":"upstream_failed","url":"https:\/\/user:pass@api.example.com\/token?client_secret=secret123&page=1"}';
        $sanitized = UrlRedactor::redactInText($body);

        self::assertStringNotContainsString('secret123', $sanitized);
        self::assertStringNotContainsString('user:pass', $sanitized);
        self::assertStringContainsString('client_secret=[REDACTED]', $sanitized);
        self::assertStringContainsString('page=1', $sanitized);
    }

    public function testRedactsUrlsWithApostrophesWithoutSwallowingEnclosingSingleQuotes(): void
    {
        // 1. Plain URL with apostrophes in query value
        $plain = UrlRedactor::redactInText(
            "Upstream error calling https://api.example.com/items?filter='active'&api_key=secret123 during sync"
        );
        self::assertStringNotContainsString('secret123', $plain);
        self::assertSame(
            "Upstream error calling https://api.example.com/items?filter='active'&api_key=[REDACTED] during sync",
            $plain,
        );

        // 2. OData-style multiple apostrophes and commas inside query value
        $odata = UrlRedactor::redactInText(
            "GET https://api.example.com/items?filter=in('active','pending')&api_key=odataSecret99"
        );
        self::assertStringNotContainsString('odataSecret99', $odata);
        self::assertSame(
            "GET https://api.example.com/items?filter=in('active','pending')&api_key=[REDACTED]",
            $odata,
        );

        // 3. JSON-escaped URL with apostrophes in query value
        $json = UrlRedactor::redactInText(
            '{"url":"https:\/\/api.example.com\/items?filter=\'active\'&api_key=secret123"}'
        );
        self::assertStringNotContainsString('secret123', $json);
        self::assertSame(
            '{"url":"https:\/\/api.example.com\/items?filter=\'active\'&api_key=[REDACTED]"}',
            $json,
        );

        // 4. Enclosing single quotes around a URL must not be swallowed
        $singleQuoted = UrlRedactor::redactInText(
            "Request failed for 'https://api.example.com/items?api_key=secret123': timeout"
        );
        self::assertStringNotContainsString('secret123', $singleQuoted);
        self::assertSame(
            "Request failed for 'https://api.example.com/items?api_key=[REDACTED]': timeout",
            $singleQuoted,
        );

        // 5. Enclosing single quotes around a URL that also contains internal apostrophes
        $nestedQuotes = UrlRedactor::redactInText(
            "Failed 'https://api.example.com/items?filter='active'&api_key=secret123'"
        );
        self::assertStringNotContainsString('secret123', $nestedQuotes);
        self::assertSame(
            "Failed 'https://api.example.com/items?filter='active'&api_key=[REDACTED]'",
            $nestedQuotes,
        );

        // 6. Enclosing single quotes around a JSON-escaped URL
        $singleQuotedJson = UrlRedactor::redactInText(
            "Failed 'https:\\/\\/api.example.com\\/items?filter='active'&api_key=secret123'"
        );
        self::assertStringNotContainsString('secret123', $singleQuotedJson);
        self::assertSame(
            "Failed 'https:\\/\\/api.example.com\\/items?filter='active'&api_key=[REDACTED]'",
            $singleQuotedJson,
        );

        // 7. Adjacent single-quoted URLs without whitespace
        $adjacent = UrlRedactor::redactInText(
            "'https://a.example.com/items?page=1','https://b.example.com/items?api_key=secret456'"
        );
        self::assertStringNotContainsString('secret456', $adjacent);
        self::assertSame(
            "'https://a.example.com/items?page=1','https://b.example.com/items?api_key=[REDACTED]'",
            $adjacent,
        );

        // 8. URL at the end of a single-quoted phrase preserves the closing quote
        $quotedPhrase = UrlRedactor::redactInText(
            "'Error calling https://api.example.com/items?filter='active'&api_key=secret789'"
        );
        self::assertStringNotContainsString('secret789', $quotedPhrase);
        self::assertSame(
            "'Error calling https://api.example.com/items?filter='active'&api_key=[REDACTED]'",
            $quotedPhrase,
        );

        // 9. Single-quoted dicts/key-values must not corrupt trailing fields or leak subsequent URLs
        self::assertSame(
            "{'url':'https://api.example.com/items?api_key=[REDACTED]','status':'failed'}",
            UrlRedactor::redactInText(
                "{'url':'https://api.example.com/items?api_key=secret123','status':'failed'}"
            ),
        );
        self::assertSame(
            "{'url':'https://api.example.com/items?filter=in('active','pending')&api_key=[REDACTED]','status':'failed'}",
            UrlRedactor::redactInText(
                "{'url':'https://api.example.com/items?filter=in('active','pending')&api_key=secret123','status':'failed'}"
            ),
        );
        self::assertSame(
            "{'url':'https:\\/\\/api.example.com\\/items?api_key=[REDACTED]','status':'failed'}",
            UrlRedactor::redactInText(
                "{'url':'https:\\/\\/api.example.com\\/items?api_key=secret123','status':'failed'}"
            ),
        );
        self::assertSame(
            "url='https://a.example.com/items?page=1',next=https://b.example.com/items?api_key=[REDACTED]",
            UrlRedactor::redactInText(
                "url='https://a.example.com/items?page=1',next=https://b.example.com/items?api_key=SECRET456"
            ),
        );
        self::assertSame(
            "url='https://a.example.com/path',next=https://[REDACTED]@b.example.com/x",
            UrlRedactor::redactInText(
                "url='https://a.example.com/path',next=https://admin:SUPERSECRET@b.example.com/x"
            ),
        );

        // 10. Backtick-wrapped (Guzzle format), paren-wrapped, and nested query URLs
        self::assertSame(
            'Client error: `GET https://api.example.com/v1/[REDACTED]` resulted in 401',
            UrlRedactor::redactInText(
                'Client error: `GET https://api.example.com/v1/eyJhbGciOiJIUzI1NiJ9.eyJzdWIiOiIxMjM0NTY3ODkwIn0.sig123456` resulted in 401'
            ),
        );
        self::assertSame(
            'Error (https://api.example.com/v1/[REDACTED]) failed',
            UrlRedactor::redactInText(
                'Error (https://api.example.com/v1/eyJhbGciOiJIUzI1NiJ9.eyJzdWIiOiIxMjM0NTY3ODkwIn0.sig123456) failed'
            ),
        );
        self::assertSame(
            'https://a.example.com/login?redirect=https://b.example.com/cb?api_key=[REDACTED]',
            UrlRedactor::redactInText(
                'https://a.example.com/login?redirect=https://b.example.com/cb?api_key=NESTEDSECRET'
            ),
        );
    }

    public function testRedactsPathlessUrlsWithAtInQueryAndFragmentWithoutExposingSecrets(): void
    {
        self::assertSame(
            'https://api.example.com?email=alice@example.net&api_key=[REDACTED]',
            UrlRedactor::redact('https://api.example.com?email=alice@example.net&api_key=TopSecret123'),
        );

        self::assertSame(
            'https://api.example.com#email=alice@example.net&token=[REDACTED]',
            UrlRedactor::redact('https://api.example.com#email=alice@example.net&token=FragSecret123'),
        );

        self::assertSame(
            'https://[REDACTED]@api.example.com?email=alice@example.net&api_key=[REDACTED]',
            UrlRedactor::redact('https://user:pass@api.example.com?email=alice@example.net&api_key=TopSecret123'),
        );

        self::assertSame(
            'https://[REDACTED]@api.example.com?api_key=[REDACTED]',
            UrlRedactor::redact('https://alice@corp.example:secret@api.example.com?api_key=TopSecret123'),
        );
    }

    public function testRedactsAdjacentCommaAndSemicolonDelimitedUrlsPlainAndJsonEscaped(): void
    {
        $plainComma = UrlRedactor::redactInText(
            'https://a.example.com/items?page=1,https://b.example.com/items?api_key=SecretMarker123'
        );
        self::assertStringNotContainsString('SecretMarker123', $plainComma);
        self::assertSame(
            'https://a.example.com/items?page=1,https://b.example.com/items?api_key=[REDACTED]',
            $plainComma,
        );

        $plainSemicolon = UrlRedactor::redactInText(
            'https://a.example.com/items?page=1;https://b.example.com/items?api_key=SecretMarker123'
        );
        self::assertStringNotContainsString('SecretMarker123', $plainSemicolon);
        self::assertSame(
            'https://a.example.com/items?page=1;https://b.example.com/items?api_key=[REDACTED]',
            $plainSemicolon,
        );

        $jsonComma = UrlRedactor::redactInText(
            '{"urls":"https:\/\/a.example.com\/items?page=1,https:\/\/b.example.com\/items?api_key=SecretMarker123"}'
        );
        self::assertStringNotContainsString('SecretMarker123', $jsonComma);
        self::assertSame(
            '{"urls":"https:\/\/a.example.com\/items?page=1,https:\/\/b.example.com\/items?api_key=[REDACTED]"}',
            $jsonComma,
        );

        $jsonSemicolon = UrlRedactor::redactInText(
            '{"urls":"https:\/\/a.example.com\/items?page=1;https:\/\/user:pass@b.example.com\/items?token=SecretMarker456"}'
        );
        self::assertStringNotContainsString('SecretMarker456', $jsonSemicolon);
        self::assertStringNotContainsString('user:pass', $jsonSemicolon);
        self::assertSame(
            '{"urls":"https:\/\/a.example.com\/items?page=1;https:\/\/[REDACTED]@b.example.com\/items?token=[REDACTED]"}',
            $jsonSemicolon,
        );

        // Mixed JSON-escaped and plain adjacent URLs preserve their respective escaping
        self::assertSame(
            '{"urls":"https:\/\/a.example.com\/items?page=1,https://b.example.com/items?api_key=[REDACTED]"}',
            UrlRedactor::redactInText(
                '{"urls":"https:\/\/a.example.com\/items?page=1,https://b.example.com/items?api_key=SecretMarker789"}'
            ),
        );

        // Unclosed and balanced parentheses containing adjacent URLs with userinfo or outer query secrets
        self::assertSame(
            'https://a.example.com/items(1,https://[REDACTED]@b.example.com/items',
            UrlRedactor::redactInText(
                'https://a.example.com/items(1,https://user:pass@b.example.com/items'
            ),
        );
        self::assertSame(
            'https://a.example.com/items(1,https://[REDACTED]@b.example.com/items)?api_key=[REDACTED]',
            UrlRedactor::redactInText(
                'https://a.example.com/items(1,https://user:pass@b.example.com/items)?api_key=OuterSecret'
            ),
        );
        self::assertSame(
            'https://a.example.com/items?filter=(https://b.example.com/x,https://c.example.com/y?token=[REDACTED])&page=1&api_key=[REDACTED]',
            UrlRedactor::redactInText(
                'https://a.example.com/items?filter=(https://b.example.com/x,https://c.example.com/y?token=InnerSecret)&page=1&api_key=OuterSecret'
            ),
        );
    }

    public function testRedactsPercentEncodedNestedUrlsWithBoundedRecursion(): void
    {
        $singleEncoded = UrlRedactor::redact(
            'https://a.example/login?redirect=https%3A%2F%2Fb.example%2Fcb%3Fapi_key%3DSECRET_VALUE'
        );
        self::assertStringNotContainsString('SECRET_VALUE', $singleEncoded);
        self::assertSame(
            'https://a.example/login?redirect=https%3A%2F%2Fb.example%2Fcb%3Fapi_key%3D%5BREDACTED%5D',
            $singleEncoded,
        );

        $doubleEncoded = UrlRedactor::redact(
            'https://a.example/login?redirect=https%253A%252F%252Fb.example%252Fcb%253Fapi_key%253DDOUBLE_SECRET'
        );
        self::assertStringNotContainsString('DOUBLE_SECRET', $doubleEncoded);
        self::assertSame(
            'https://a.example/login?redirect=https%253A%252F%252Fb.example%252Fcb%253Fapi_key%253D%255BREDACTED%255D',
            $doubleEncoded,
        );

        $chainedNested = UrlRedactor::redact(
            'https://a.example/login?next=https%3A%2F%2Fb.example%2Flogin%3Fredirect%3Dhttps%253A%252F%252Fc.example%252Fcb%253Fapi_key%253DCHAIN_SECRET'
        );
        self::assertStringNotContainsString('CHAIN_SECRET', $chainedNested);

        $encodedUserinfo = UrlRedactor::redact(
            'https://a.example/login?redirect=HTTPS%3A%2F%2Fuser%3Apass%40b.example%2Fcb%3Fpage%3D1'
        );
        self::assertStringNotContainsString('user', $encodedUserinfo);
        self::assertStringNotContainsString('pass', $encodedUserinfo);

        $embeddedInTextParam = UrlRedactor::redact(
            'https://a.example/err?msg=see%20https%3A%2F%2Fb.example%2Fcb%3Fapi_key%3DMSG_SECRET'
        );
        self::assertStringNotContainsString('MSG_SECRET', $embeddedInTextParam);

        // Partially percent-encoded (RFC 3986 legal query delimiters) nested URLs
        $partialQuery = UrlRedactor::redact(
            'https://a.example/login?redirect=https://b.example/cb%3Fapi_key%3DPARTIAL_SECRET'
        );
        self::assertStringNotContainsString('PARTIAL_SECRET', $partialQuery);

        $partialAmp = UrlRedactor::redact(
            'https://a.example/login?redirect=https://b.example/cb?page=1%26api_key=AMP_SECRET'
        );
        self::assertStringNotContainsString('AMP_SECRET', $partialAmp);

        $partialUserinfo = UrlRedactor::redact(
            'https://a.example/login?redirect=https://user%3Apass%40b.example/cb'
        );
        self::assertStringNotContainsString('user', $partialUserinfo);
        self::assertStringNotContainsString('pass', $partialUserinfo);

        // Mixed unencoded + percent-encoded URLs and multiple URLs inside a single query value
        $mixedUrls = UrlRedactor::redact(
            'https://a.example/x?note=see%20https://safe.example/ok%20and%20https%3A%2F%2Fb.example%2Fcb%3Fapi_key%3DMIXED_SECRET'
        );
        self::assertStringNotContainsString('MIXED_SECRET', $mixedUrls);

        $encodedMultiComma = UrlRedactor::redact(
            'https://a.example/login?urls=https%3A%2F%2Fb.example%2Fitems%2Chttps%3A%2F%2Fuser%3Apass%40c.example%2Fitems'
        );
        self::assertStringNotContainsString('pass', $encodedMultiComma);

        $encodedMultiSpace = UrlRedactor::redact(
            'https://a.example/login?urls=https%3A%2F%2Fb.example%2Fitems%20https%3A%2F%2Fuser%3Apass%40c.example%2Fitems'
        );
        self::assertStringNotContainsString('pass', $encodedMultiSpace);

        $unencodedMultiComma = UrlRedactor::redact(
            'https://a.example/login?urls=https://b.example/items,https://user:pass@c.example/items'
        );
        self::assertSame(
            'https://a.example/login?urls=https://b.example/items,https://[REDACTED]@c.example/items',
            $unencodedMultiComma,
        );

        // Percent-encoded non-HTTP nested URLs with userinfo
        $encodedFtp = UrlRedactor::redact(
            'https://a.example/login?redirect=ftp%3A%2F%2Fuser%3Apass%40b.example%2Ffile'
        );
        self::assertStringNotContainsString('user', $encodedFtp);
        self::assertStringNotContainsString('pass', $encodedFtp);

        // Non-URL and safe percent-encoded URL values without secrets are left untouched
        self::assertSame(
            'https://a.example/items?name=John%20Doe&pct=100%25',
            UrlRedactor::redact('https://a.example/items?name=John%20Doe&pct=100%25'),
        );
        self::assertSame(
            'https://a.example/login?redirect=https://b.example/items?name=John%20Doe',
            UrlRedactor::redact('https://a.example/login?redirect=https://b.example/items?name=John%20Doe'),
        );

        // Deeply repeated percent-encoding is bounded and terminates cleanly
        $deeplyEncoded = 'https://b.example/cb?api_key=DEEP';
        for ($i = 0; $i < 12; ++$i) {
            $deeplyEncoded = rawurlencode($deeplyEncoded);
        }
        $boundedResult = UrlRedactor::redact('https://a.example/login?redirect='.$deeplyEncoded);
        self::assertStringStartsWith('https://a.example/login?redirect=', $boundedResult);
    }

    public function testRedactsJwtUrlsFollowedByProsePunctuation(): void
    {
        $jwt = 'eyJhbGciOiJIUzI1NiJ9.eyJzdWIiOiIxMjM0NTY3ODkwIn0.sig123456';

        self::assertSame(
            'Request failed for https://api.example.com/v1/[REDACTED].',
            UrlRedactor::redactInText("Request failed for https://api.example.com/v1/{$jwt}."),
        );
        self::assertSame(
            'Saw https://api.example.com/v1/[REDACTED], retrying next endpoint;',
            UrlRedactor::redactInText("Saw https://api.example.com/v1/{$jwt}, retrying next endpoint;"),
        );
        self::assertSame(
            'Failed on https://api.example.com/v1/[REDACTED]; aborting.',
            UrlRedactor::redactInText("Failed on https://api.example.com/v1/{$jwt}; aborting."),
        );
        self::assertSame(
            '{"detail":"https:\/\/api.example.com\/v1\/[REDACTED]."}',
            UrlRedactor::redactInText('{"detail":"https:\/\/api.example.com\/v1\/'.$jwt.'."}'),
        );
    }
}
