<?php

namespace Tests\Unit;

use App\Libraries\PortalSso;
use App\Libraries\PortalSsoException;
use PHPUnit\Framework\TestCase;

final class PortalSsoTest extends TestCase
{
    private string $secretKey;
    private string $publicKey;
    private string $der;
    private string $pem;
    private int $now = 1700000000;

    protected function setUp(): void
    {
        $pair = sodium_crypto_sign_keypair();
        $this->secretKey = sodium_crypto_sign_secretkey($pair);
        $this->publicKey = sodium_crypto_sign_publickey($pair);
        $this->der = $this->spkiDer($this->publicKey);
        $this->pem = $this->pemFromDer($this->der);
    }

    public function testValidTicketIsAccepted(): void
    {
        $sso = $this->sso();

        $claims = $sso->verifyTicket($this->ticket(), $this->now);

        $this->assertSame('portal-user-1', $claims['sub']);
        $this->assertSame('ticket-jti-1', $claims['jti']);
        $this->assertSame($this->now + 60, $claims['exp']);
        $this->assertSame('Portal User', $claims['name']);
    }

    public function testTicketWithWrongSignatureIsRejected(): void
    {
        $other = sodium_crypto_sign_keypair();
        $ticket = $this->ticket([], sodium_crypto_sign_secretkey($other));

        $this->expectException(PortalSsoException::class);
        $this->sso()->verifyTicket($ticket, $this->now);
    }

    public function testAlgNoneIsRejected(): void
    {
        $ticket = $this->ticket([], null, ['alg' => 'none', 'typ' => 'JWT']);

        $this->expectException(PortalSsoException::class);
        $this->sso()->verifyTicket($ticket, $this->now);
    }

    public function testAlgHS256IsRejected(): void
    {
        $ticket = $this->ticket([], null, ['alg' => 'HS256', 'typ' => 'JWT']);

        $this->expectException(PortalSsoException::class);
        $this->sso()->verifyTicket($ticket, $this->now);
    }

    public function testTamperedPayloadIsRejected(): void
    {
        $parts = explode('.', $this->ticket());
        $payload = $this->fromBase64Url($parts[1]);
        $payload = str_replace('portal-user-1', 'portal-user-2', $payload);
        $parts[1] = $this->base64Url($payload);

        $this->expectException(PortalSsoException::class);
        $this->sso()->verifyTicket(implode('.', $parts), $this->now);
    }

    public function testWrongIssuerIsRejected(): void
    {
        $ticket = $this->ticket(['iss' => 'https://other.example']);

        $this->expectException(PortalSsoException::class);
        $this->sso()->verifyTicket($ticket, $this->now);
    }

    public function testWrongAudienceIsRejected(): void
    {
        $ticket = $this->ticket(['aud' => 'coupang']);

        $this->expectException(PortalSsoException::class);
        $this->sso()->verifyTicket($ticket, $this->now);
    }

    public function testAudienceArrayContainingTargetIsAccepted(): void
    {
        $ticket = $this->ticket(['aud' => ['coupang', 'music']]);

        $claims = $this->sso()->verifyTicket($ticket, $this->now);

        $this->assertSame('portal-user-1', $claims['sub']);
    }

    public function testAudienceArrayWithoutTargetIsRejected(): void
    {
        $ticket = $this->ticket(['aud' => ['coupang', 'other']]);

        $this->expectException(PortalSsoException::class);
        $this->sso()->verifyTicket($ticket, $this->now);
    }

    public function testExpiredTicketIsRejected(): void
    {
        $ticket = $this->ticket(['exp' => $this->now - 6]);

        $this->expectException(PortalSsoException::class);
        $this->sso()->verifyTicket($ticket, $this->now);
    }

    public function testExpiredTicketWithinLeewayIsAccepted(): void
    {
        $ticket = $this->ticket(['exp' => $this->now - 5]);

        $claims = $this->sso()->verifyTicket($ticket, $this->now);

        $this->assertSame($this->now - 5, $claims['exp']);
    }

    public function testMissingExpIsRejected(): void
    {
        $claims = $this->baseClaims();
        unset($claims['exp']);

        $this->expectException(PortalSsoException::class);
        $this->sso()->verifyTicket($this->ticketWithClaims($claims), $this->now);
    }

    public function testNotBeforeInFutureIsRejected(): void
    {
        $ticket = $this->ticket(['nbf' => $this->now + 6]);

        $this->expectException(PortalSsoException::class);
        $this->sso()->verifyTicket($ticket, $this->now);
    }

    public function testNotBeforeWithinLeewayIsAccepted(): void
    {
        $ticket = $this->ticket(['nbf' => $this->now + 5]);

        $claims = $this->sso()->verifyTicket($ticket, $this->now);

        $this->assertSame('portal-user-1', $claims['sub']);
    }

    public function testIssuedAtInFutureIsRejected(): void
    {
        $ticket = $this->ticket(['iat' => $this->now + 6]);

        $this->expectException(PortalSsoException::class);
        $this->sso()->verifyTicket($ticket, $this->now);
    }

    public function testMissingSubIsRejected(): void
    {
        $claims = $this->baseClaims();
        unset($claims['sub']);

        $this->expectException(PortalSsoException::class);
        $this->sso()->verifyTicket($this->ticketWithClaims($claims), $this->now);
    }

    public function testEmptySubIsRejected(): void
    {
        $ticket = $this->ticket(['sub' => '  ']);

        $this->expectException(PortalSsoException::class);
        $this->sso()->verifyTicket($ticket, $this->now);
    }

    public function testTooLongSubIsRejected(): void
    {
        $ticket = $this->ticket(['sub' => str_repeat('a', 65)]);

        $this->expectException(PortalSsoException::class);
        $this->sso()->verifyTicket($ticket, $this->now);
    }

    public function testMissingJtiIsRejected(): void
    {
        $claims = $this->baseClaims();
        unset($claims['jti']);

        $this->expectException(PortalSsoException::class);
        $this->sso()->verifyTicket($this->ticketWithClaims($claims), $this->now);
    }

    public function testTooLongJtiIsRejected(): void
    {
        $ticket = $this->ticket(['jti' => str_repeat('b', 65)]);

        $this->expectException(PortalSsoException::class);
        $this->sso()->verifyTicket($ticket, $this->now);
    }

    public function testNonEmptyTypIsRejected(): void
    {
        $ticket = $this->ticket(['typ' => 'agent']);

        $this->expectException(PortalSsoException::class);
        $this->sso()->verifyTicket($ticket, $this->now);
    }

    public function testEmptyTypIsAccepted(): void
    {
        $ticket = $this->ticket(['typ' => '']);

        $claims = $this->sso()->verifyTicket($ticket, $this->now);

        $this->assertSame('portal-user-1', $claims['sub']);
    }

    public function testTicketLongerThanLimitIsRejected(): void
    {
        $this->expectException(PortalSsoException::class);
        $this->sso()->verifyTicket(str_repeat('a', 4097), $this->now);
    }

    public function testNonCompactTicketIsRejected(): void
    {
        $this->expectException(PortalSsoException::class);
        $this->sso()->verifyTicket('a.b', $this->now);
    }

    public function testPaddedBase64UrlIsRejected(): void
    {
        $ticket = $this->ticket() . '=';

        $this->expectException(PortalSsoException::class);
        $this->sso()->verifyTicket($ticket, $this->now);
    }

    public function testHeaderThatIsNotJsonIsRejected(): void
    {
        $header = $this->base64Url('not-json');
        $payload = $this->base64Url(json_encode($this->baseClaims()));
        $signature = $this->base64Url(sodium_crypto_sign_detached($header . '.' . $payload, $this->secretKey));

        $this->expectException(PortalSsoException::class);
        $this->sso()->verifyTicket($header . '.' . $payload . '.' . $signature, $this->now);
    }

    public function testPublicKeyAcceptsPemBase64Body(): void
    {
        $sso = new PortalSso(base64_encode($this->der), 'https://portal.example', 'music');

        $claims = $sso->verifyTicket($this->ticket(), $this->now);

        $this->assertSame('portal-user-1', $claims['sub']);
    }

    public function testPublicKeyAcceptsPemWithLiteralBackslashN(): void
    {
        $singleLine = str_replace("\n", '\\n', $this->pem);
        $sso = new PortalSso($singleLine, 'https://portal.example', 'music');

        $claims = $sso->verifyTicket($this->ticket(), $this->now);

        $this->assertSame('portal-user-1', $claims['sub']);
    }

    public function testInvalidBase64PublicKeyIsRejected(): void
    {
        $this->expectException(PortalSsoException::class);
        PortalSso::parsePublicKey('!!! not base64 !!!');
    }

    public function testNonEd25519SpkiIsRejected(): void
    {
        $badDer = hex2bin('302a300506032b6570032101') . $this->publicKey;

        $this->expectException(PortalSsoException::class);
        PortalSso::parsePublicKey(base64_encode($badDer));
    }

    public function testRawPublicKeyWithoutSpkiPrefixIsRejected(): void
    {
        $this->expectException(PortalSsoException::class);
        PortalSso::parsePublicKey(base64_encode($this->publicKey));
    }

    public function testPemWithWrongLabelIsRejected(): void
    {
        $wrong = "-----BEGIN ED25519 PUBLIC KEY-----\n" . base64_encode($this->der) . "\n-----END ED25519 PUBLIC KEY-----\n";

        $this->expectException(PortalSsoException::class);
        PortalSso::parsePublicKey($wrong);
    }

    public function testLoginUrlUsesIssuerWhenPortalUrlEmpty(): void
    {
        $sso = new PortalSso($this->pem, 'https://portal.example/', 'music');

        $this->assertSame('https://portal.example/?sso_target=music', $sso->loginUrl());
    }

    public function testLoginUrlPrefersPortalUrl(): void
    {
        $sso = new PortalSso($this->pem, 'https://issuer.example/', 'music', 'https://portal.example/');

        $this->assertSame('https://portal.example/?sso_target=music', $sso->loginUrl());
    }

    public function testLoginUrlEncodesAudience(): void
    {
        $sso = new PortalSso($this->pem, 'https://portal.example', 'music app');

        $this->assertSame('https://portal.example/?sso_target=music%20app', $sso->loginUrl());
    }

    public function testDisabledWhenPublicKeyEmpty(): void
    {
        $sso = new PortalSso('', 'https://portal.example', 'music');

        $this->assertFalse($sso->isEnabled());
        $this->assertNull($sso->loginUrl());
    }

    public function testVerifyTicketFailsWhenDisabled(): void
    {
        $sso = new PortalSso(null, 'https://portal.example', 'music');

        $this->expectException(PortalSsoException::class);
        $sso->verifyTicket($this->ticket(), $this->now);
    }

    private function sso(): PortalSso
    {
        return new PortalSso($this->pem, 'https://portal.example', 'music');
    }

    private function baseClaims(): array
    {
        return [
            'iss' => 'https://portal.example',
            'aud' => 'music',
            'sub' => 'portal-user-1',
            'jti' => 'ticket-jti-1',
            'iat' => $this->now,
            'nbf' => $this->now - 5,
            'exp' => $this->now + 60,
            'name' => 'Portal User',
            'role' => 'user',
        ];
    }

    private function ticket(array $overrides = [], ?string $secretKey = null, array $header = ['alg' => 'EdDSA', 'typ' => 'JWT']): string
    {
        return $this->ticketWithClaims(array_merge($this->baseClaims(), $overrides), $secretKey, $header);
    }

    private function ticketWithClaims(array $claims, ?string $secretKey = null, array $header = ['alg' => 'EdDSA', 'typ' => 'JWT']): string
    {
        $encodedHeader = $this->base64Url(json_encode($header));
        $encodedPayload = $this->base64Url(json_encode($claims));
        $signature = sodium_crypto_sign_detached(
            $encodedHeader . '.' . $encodedPayload,
            $secretKey ?? $this->secretKey
        );

        return $encodedHeader . '.' . $encodedPayload . '.' . $this->base64Url($signature);
    }

    private function spkiDer(string $publicKey): string
    {
        return hex2bin('302a300506032b6570032100') . $publicKey;
    }

    private function pemFromDer(string $der): string
    {
        return "-----BEGIN PUBLIC KEY-----\n"
            . rtrim(chunk_split(base64_encode($der), 64, "\n"), "\n")
            . "\n-----END PUBLIC KEY-----\n";
    }

    private function base64Url(string $value): string
    {
        return rtrim(strtr(base64_encode($value), '+/', '-_'), '=');
    }

    private function fromBase64Url(string $value): string
    {
        $padded = strtr($value, '-_', '+/');
        $padded .= str_repeat('=', (4 - strlen($padded) % 4) % 4);

        return base64_decode($padded, true);
    }
}
