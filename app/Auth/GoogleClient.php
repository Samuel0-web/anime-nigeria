<?php
namespace App\Auth;

use App\Services\SystemConfigService;
use GuzzleHttp\Client;
use Psr\Http\Message\ResponseInterface;
use RuntimeException;

class GoogleClient {
    // =========================================================================
    // CONSTANTS
    // =========================================================================
    private const GOOGLE_AUTH_URL = 'https://accounts.google.com/o/oauth2/v2/auth';
    private const GOOGLE_TOKEN_URL = 'https://oauth2.googleapis.com/token';
    private const GOOGLE_USERINFO_URL = 'https://www.googleapis.com/oauth2/v3/userinfo';
    private const DEFAULT_SCOPE = 'openid email profile';
    private const HTTP_TIMEOUT = 10;

    // =========================================================================
    // PROPERTIES
    // =========================================================================
    private Client $http;
    private string $clientId;
    private string $clientSecret;
    private string $redirectUri;

    // =========================================================================
    // CONSTRUCTOR
    // =========================================================================
    /**
     * @param array|null $config {client_id, client_secret, redirect_uri}. Null reads the effective
     *        configuration (an admin override, else the environment) when the client is created,
     *        so a change applies to the next request and there is nothing to invalidate.
     * @throws RuntimeException when Google sign-in is not configured or a saved override is unreadable.
     */
    public function __construct(?array $config = null) {
        $config ??= SystemConfigService::make()->googleOAuthEffective();

        $this->http = new Client([
            'timeout' => self::HTTP_TIMEOUT,
            'http_errors' => false,
        ]);

        $this->clientId = (string) $config['client_id'];
        $this->clientSecret = (string) $config['client_secret'];
        $this->redirectUri = (string) $config['redirect_uri'];
    }

    // =========================================================================
    // PUBLIC API - OAuth Flow
    // =========================================================================
    
    /**
     * Generate Google's OAuth authorization URL.
     */
    public function getAuthorizationUrl(string $state): string {
        $params = [
            'client_id' => $this->clientId,
            'redirect_uri' => $this->redirectUri,
            'response_type' => 'code',
            'scope' => self::DEFAULT_SCOPE,
            'state' => $state,
            'access_type' => 'offline',
            'prompt' => 'select_account',
        ];

        return self::GOOGLE_AUTH_URL . '?' . http_build_query($params);
    }

    /**
     * Exchange authorization code for access token.
     */
    public function exchangeCode(string $code): array {
        $response = $this->http->post(self::GOOGLE_TOKEN_URL, [
            'form_params' => [
                'code' => $code,
                'client_id' => $this->clientId,
                'client_secret' => $this->clientSecret,
                'redirect_uri' => $this->redirectUri,
                'grant_type' => 'authorization_code',
            ],
        ]);

        $token = $this->decodeResponse($response);

        if (empty($token['access_token'])) {
            throw new RuntimeException(
                $token['error_description'] ?? 'Unable to obtain Google access token.'
            );
        }

        return $token;
    }

    /**
     * Retrieve the authenticated Google user's profile.
     */
    public function getUser(string $accessToken): array {
        $response = $this->http->get(self::GOOGLE_USERINFO_URL, [
            'headers' => [
                'Authorization' => 'Bearer ' . $accessToken,
            ],
        ]);

        if ($response->getStatusCode() >= 300) {
            throw new RuntimeException('Unable to retrieve Google profile.');
        }

        $user = $this->decodeResponse($response);

        if (!empty($user['error'])) {
            throw new RuntimeException('Unable to retrieve Google profile.');
        }

        return $user;
    }

    /**
     * Checks the client ID and secret with Google WITHOUT a user: an authorization-code exchange
     * using a deliberately invalid code. Wrong credentials give "invalid_client"; accepted
     * credentials with the bogus code give "invalid_grant". It cannot prove the redirect URI is
     * registered for the client: only a real sign-in can. Nothing here is logged.
     *
     * @return 'accepted'|'redirect_mismatch'|'rejected'|'unconfirmed'
     */
    public function verifyCredentials(): string {
        try {
            $response = $this->http->post(self::GOOGLE_TOKEN_URL, [
                'form_params' => [
                    'code' => 'anime-nigeria-credential-check',
                    'client_id' => $this->clientId,
                    'client_secret' => $this->clientSecret,
                    'redirect_uri' => $this->redirectUri,
                    'grant_type' => 'authorization_code',
                ],
            ]);
            $body = json_decode((string) $response->getBody(), true);
        } catch (\Throwable) {
            return 'unconfirmed';
        }

        $error = is_array($body) ? (string) ($body['error'] ?? '') : '';

        return match ($error) {
            'invalid_client' => 'rejected',
            'invalid_grant' => 'accepted',
            'redirect_uri_mismatch' => 'redirect_mismatch',
            default => 'unconfirmed',
        };
    }

    // =========================================================================
    // PRIVATE - Helpers
    // =========================================================================
    /**
     * Decode JSON response with consistent error handling.
     */
    private function decodeResponse(ResponseInterface $response): array {
        return json_decode($response->getBody()->getContents(), true, 512,
            JSON_THROW_ON_ERROR
        );
    }
}