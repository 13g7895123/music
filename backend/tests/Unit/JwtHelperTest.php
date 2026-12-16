<?php

namespace Tests\Unit;

use App\Helpers\JwtHelper;
use Firebase\JWT\JWT;
use PHPUnit\Framework\TestCase;

final class JwtHelperTest extends TestCase
{
    private const SECRET = 'test-only-jwt-secret-key-0123456789abcdef';

    public function testNbfTwoSecondsInFutureIsAccepted(): void
    {
        $now = time();
        $token = $this->token([
            'iat' => $now,
            'nbf' => $now + 2,
        ]);

        $decoded = JwtHelper::verifyToken($token, 'access');

        $this->assertNotNull($decoded);
        $this->assertSame(1, (int) $decoded->sub);
    }

    public function testNbfSixtySecondsInFutureIsRejected(): void
    {
        $now = time();
        $token = $this->token([
            'iat' => $now,
            'nbf' => $now + 60,
        ]);

        $this->assertNull(JwtHelper::verifyToken($token, 'access'));
    }

    public function testIatTwoSecondsInFutureIsAccepted(): void
    {
        $now = time();
        $token = $this->token([
            'nbf' => $now - 1,
            'iat' => $now + 2,
        ]);

        $decoded = JwtHelper::verifyToken($token, 'access');

        $this->assertNotNull($decoded);
        $this->assertSame(1, (int) $decoded->sub);
    }

    public function testIatSixtySecondsInFutureIsRejected(): void
    {
        $now = time();
        $token = $this->token([
            'nbf' => $now - 1,
            'iat' => $now + 60,
        ]);

        $this->assertNull(JwtHelper::verifyToken($token, 'access'));
    }

    public function testTokenExpiredSixtySecondsAgoIsRejected(): void
    {
        $token = $this->token(['exp' => time() - 60]);

        $this->assertNull(JwtHelper::verifyToken($token, 'access'));
    }

    public function testAccessTokenCannotBeUsedAsSsoLinkToken(): void
    {
        $token = $this->token(['type' => 'access']);

        $this->assertNull(JwtHelper::verifyToken($token, 'sso_link'));
    }

    public function testSsoLinkTokenCannotBeUsedAsAccessToken(): void
    {
        $token = $this->token(['type' => 'sso_link']);

        $this->assertNull(JwtHelper::verifyToken($token, 'access'));
    }

    private function token(array $overrides = []): string
    {
        $now = time();
        $payload = array_merge([
            'iss' => 'http://localhost/',
            'aud' => 'http://localhost/',
            'iat' => $now,
            'nbf' => $now,
            'exp' => $now + 60,
            'sub' => 1,
            'type' => 'access',
            'jti' => bin2hex(random_bytes(8)),
        ], $overrides);

        return JWT::encode($payload, self::SECRET, 'HS256');
    }
}
