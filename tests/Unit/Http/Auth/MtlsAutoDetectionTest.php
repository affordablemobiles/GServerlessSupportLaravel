<?php

declare(strict_types=1);

namespace AffordableMobiles\GServerlessSupportLaravel\Tests\Unit\Http\Auth;

use AffordableMobiles\GServerlessSupportLaravel\Http\Auth\OutboundAuth;
use AffordableMobiles\GServerlessSupportLaravel\Http\Auth\Strategies\MtlsAuthenticator;
use GuzzleHttp\Psr7\Request;
use PHPUnit\Framework\TestCase;

/**
 * @internal
 *
 * @covers \AffordableMobiles\GServerlessSupportLaravel\Http\Auth\OutboundAuth
 */
final class MtlsAutoDetectionTest extends TestCase
{
    public function testFromConfigAutoDetectsMtlsDriverWhenCertProvidedWithoutDriver(): void
    {
        $pem = "-----BEGIN CERTIFICATE-----\nMIIBIjANBgkqhkiG9w0BAQEFAAOCAQ8A\n-----END CERTIFICATE-----";

        $authenticator = OutboundAuth::fromConfig([
            'cert' => $pem,
        ]);

        self::assertInstanceOf(MtlsAuthenticator::class, $authenticator);

        $options = [];
        $request = new Request('GET', 'https://mtls.example.com/resource');
        $authenticator->authenticate($request, $options);

        self::assertTrue(isset($options['curl']) || isset($options['cert']));
    }

    public function testFromConfigAutoDetectsNestedMtlsArrayWithoutDriver(): void
    {
        $pem = "-----BEGIN CERTIFICATE-----\nMIIBIjANBgkqhkiG9w0BAQEFAAOCAQ8A\n-----END CERTIFICATE-----";

        $authenticator = OutboundAuth::fromConfig([
            'mtls' => [
                'cert' => $pem,
            ],
        ]);

        self::assertInstanceOf(MtlsAuthenticator::class, $authenticator);
    }
}
