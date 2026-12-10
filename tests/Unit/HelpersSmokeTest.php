<?php

declare(strict_types=1);

namespace AffordableMobiles\GServerlessSupportLaravel\Tests\Unit;

use PHPUnit\Framework\TestCase;

/**
 * @internal
 *
 * @coversNothing
 */
final class HelpersSmokeTest extends TestCase
{
    private ?string $originalKService = null;
    private ?string $originalGaeEnv   = null;

    protected function setUp(): void
    {
        parent::setUp();

        $this->originalKService = isset($_SERVER['K_SERVICE']) ? (string) $_SERVER['K_SERVICE'] : null;
        $this->originalGaeEnv   = isset($_SERVER['GAE_ENV']) ? (string) $_SERVER['GAE_ENV'] : null;

        unset($_SERVER['K_SERVICE'], $_SERVER['GAE_ENV']);
    }

    protected function tearDown(): void
    {
        if (null !== $this->originalKService) {
            $_SERVER['K_SERVICE'] = $this->originalKService;
        } else {
            unset($_SERVER['K_SERVICE']);
        }

        if (null !== $this->originalGaeEnv) {
            $_SERVER['GAE_ENV'] = $this->originalGaeEnv;
        } else {
            unset($_SERVER['GAE_ENV']);
        }

        parent::tearDown();
    }

    public function testServerlessEnvironmentDetectionHelpers(): void
    {
        self::assertFalse(is_cloud_run());
        self::assertFalse(is_gae_std());
        self::assertFalse(is_g_serverless());

        $_SERVER['K_SERVICE'] = 'test-service';
        self::assertTrue(is_cloud_run());
        self::assertTrue(is_g_serverless());

        unset($_SERVER['K_SERVICE']);
        $_SERVER['GAE_ENV'] = 'standard';
        self::assertTrue(is_gae_std());
        self::assertTrue(is_g_serverless());
    }
}
