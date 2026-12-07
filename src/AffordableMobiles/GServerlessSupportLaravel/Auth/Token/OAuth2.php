<?php

declare(strict_types=1);

namespace AffordableMobiles\GServerlessSupportLaravel\Auth\Token;

use AffordableMobiles\GServerlessSupportLaravel\Auth\Exception\InvalidTokenException;
use AffordableMobiles\GServerlessSupportLaravel\Integration\Guzzle\Tools as GuzzleTools;
use Google\Auth\Credentials\GCECredentials;
use Google\Cloud\Core\ExponentialBackoff;
use GuzzleHttp\Client;

class OAuth2
{
    /**
     * Connection timeout when speaking to
     * the metadata server.
     */
    public const VALIDATE_CONNECTION_TIMEOUT_S = 0.5;

    /**
     * Timeout for the whole request when talking
     * to the metadata server.
     */
    public const VALIDATE_REQUEST_TIMEOUT_S = 1;

    /**
     * The URI of the token info endpoint.
     */
    public const TOKENINFO_ENDPOINT_URI = 'https://oauth2.googleapis.com/tokeninfo';

    /**
     * Fetch an OAuth2 access_token,
     * which via the metadata server can't have custom scopes.
     *
     * @return string
     */
    public static function fetchToken()
    {
        return (string) (self::fetchTokenWithExpiry()['access_token'] ?? '');
    }

    /**
     * Fetch an OAuth2 access token payload including remaining lifetime metadata (`expires_in`)
     * directly from GCECredentials.
     *
     * @return array<string,mixed>
     */
    public static function fetchTokenWithExpiry(): array
    {
        $g = new GCECredentials();

        return $g->fetchAuthToken();
    }

    /**
     * Validate an OAuth2 access_token.
     *
     * @param string the access_token to validate
     * @param mixed $token
     *
     * @return array returns decoded token information from the tokeninfo endpoint
     *
     * @throws InvalidTokenException if the token is invalid
     */
    public static function validateToken(#[\SensitiveParameter] $token)
    {
        $response = null;

        try {
            $clientParams = [
                'allow_redirects' => false,
                'connect_timeout' => self::VALIDATE_CONNECTION_TIMEOUT_S,
                'timeout'         => self::VALIDATE_REQUEST_TIMEOUT_S,
            ];

            // create the HTTP client
            $client = new Client($clientParams);

            // make the request
            $response = (new ExponentialBackoff(6, [self::class, 'shouldRetry']))->execute([$client, 'get'], [
                self::TOKENINFO_ENDPOINT_URI.'?access_token='.$token,
            ]);

            $response = json_decode($response->getBody(), true);
        } catch (\Exception $e) {
            throw new InvalidTokenException('Access Token Validation Exception: Remote Token Check Failed');
        }

        return $response;
    }

    public static function shouldRetry($ex, $retryAttempt = 1)
    {
        if (GuzzleTools::isConnectionError($ex, self::VALIDATE_CONNECTION_TIMEOUT_S)) {
            return true;
        }

        return false;
    }
}
