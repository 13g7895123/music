<?php

namespace App\Libraries;

/**
 * Portal SSO 票券驗證。
 *
 * Portal 以 Ed25519 私鑰簽發短效 JWS（alg=EdDSA）；本系統只持有公鑰。
 * 這個類別只做純驗證，不碰資料庫，方便單元測試。
 */
class PortalSso
{
    /** JWS compact 長度上限 */
    private const MAX_TICKET_LENGTH = 4096;

    /** 允許的時鐘偏差（秒） */
    public const CLOCK_LEEWAY = 5;

    /** Ed25519 SPKI（DER）前綴：302a300506032b6570032100 */
    private const ED25519_SPKI_PREFIX_HEX = '302a300506032b6570032100';

    private ?string $publicKey = null;
    private string $issuer;
    private string $audience;
    private string $portalUrl;

    /**
     * @param string|null $publicKeyRaw 單行 PEM、含 \n 的 PEM，或 PEM 本體的 base64；空值＝停用
     * @param string      $issuer       必須與 ticket 的 iss 完全相同
     * @param string      $audience     預設 music
     * @param string|null $portalUrl    空白時沿用 issuer
     *
     * @throws PortalSsoException 公鑰格式錯誤或缺少 issuer
     */
    public function __construct(?string $publicKeyRaw, string $issuer, string $audience = 'music', ?string $portalUrl = null)
    {
        $this->issuer = trim($issuer);
        $this->audience = trim($audience) !== '' ? trim($audience) : 'music';
        $this->portalUrl = trim((string) $portalUrl);

        $publicKeyRaw = $publicKeyRaw === null ? '' : trim($publicKeyRaw);
        if ($publicKeyRaw === '') {
            return;
        }

        if ($this->issuer === '') {
            throw new PortalSsoException('SSO issuer 未設定');
        }

        $this->publicKey = self::parsePublicKey($publicKeyRaw);
    }

    /**
     * 從環境變數建立。公鑰空白＝停用；公鑰有值但格式錯誤或缺少 issuer
     * 視為設定錯誤：記 error log 並停用，不影響 LINE 登入。
     */
    public static function fromEnvironment(): self
    {
        $raw = trim((string) (env('SSO_PUBLIC_KEY') ?? ''));
        $issuer = trim((string) (env('SSO_ISSUER') ?? ''));
        $audience = trim((string) (env('SSO_AUDIENCE') ?? ''));
        $portalUrl = trim((string) (env('SSO_PORTAL_URL') ?? ''));

        if ($raw === '') {
            return new self(null, $issuer, $audience, $portalUrl);
        }

        if ($issuer === '') {
            log_message('error', 'Portal SSO 設定錯誤：缺少 SSO_ISSUER，已停用 SSO');
            return new self(null, $issuer, $audience, $portalUrl);
        }

        try {
            return new self($raw, $issuer, $audience, $portalUrl);
        } catch (PortalSsoException $e) {
            log_message('error', 'Portal SSO 設定錯誤：公鑰格式無效，已停用 SSO');
            return new self(null, $issuer, $audience, $portalUrl);
        }
    }

    public function isEnabled(): bool
    {
        return $this->publicKey !== null;
    }

    public function audience(): string
    {
        return $this->audience;
    }

    /**
     * Portal 登入入口；停用時為 null。
     */
    public function loginUrl(): ?string
    {
        if (! $this->isEnabled()) {
            return null;
        }

        $base = rtrim($this->portalUrl !== '' ? $this->portalUrl : $this->issuer, '/');
        if ($base === '') {
            return null;
        }

        return $base . '/?sso_target=' . rawurlencode($this->audience);
    }

    /**
     * 驗證 ticket，成功回傳已驗證的 claims。
     *
     * 檢查順序：alg → 簽章 → iss/aud/exp/nbf/iat → sub/jti → typ。
     * 任何失敗都丟 PortalSsoException；不消耗 jti（由呼叫端在通過後處理）。
     *
     * @return array{sub: string, jti: string, exp: int, name: ?string}
     *
     * @throws PortalSsoException
     */
    public function verifyTicket(string $ticket, ?int $now = null): array
    {
        if (! $this->isEnabled()) {
            throw new PortalSsoException('SSO disabled');
        }

        $now = $now ?? time();
        $ticket = trim($ticket);

        if ($ticket === '' || strlen($ticket) > self::MAX_TICKET_LENGTH) {
            throw new PortalSsoException('Ticket length invalid');
        }

        $parts = explode('.', $ticket);
        if (count($parts) !== 3) {
            throw new PortalSsoException('Ticket is not a compact JWS');
        }

        [$encodedHeader, $encodedPayload, $encodedSignature] = $parts;

        // 1. 先檢查 header alg
        $headerRaw = self::base64UrlDecode($encodedHeader);
        $header = $headerRaw === null ? null : json_decode($headerRaw, true);
        if (! is_array($header) || ($header['alg'] ?? null) !== 'EdDSA') {
            throw new PortalSsoException('Unexpected alg');
        }

        // 2. 驗簽章（只簽 header.payload 的原始編碼字串）
        $signature = self::base64UrlDecode($encodedSignature);
        if ($signature === null || strlen($signature) !== SODIUM_CRYPTO_SIGN_BYTES) {
            throw new PortalSsoException('Signature length invalid');
        }

        try {
            $valid = sodium_crypto_sign_verify_detached(
                $signature,
                $encodedHeader . '.' . $encodedPayload,
                $this->publicKey
            );
        } catch (\Throwable $e) {
            throw new PortalSsoException('Signature verification failed');
        }

        if (! $valid) {
            throw new PortalSsoException('Signature mismatch');
        }

        // 3. 解 payload
        $payloadRaw = self::base64UrlDecode($encodedPayload);
        $payload = $payloadRaw === null ? null : json_decode($payloadRaw, true);
        if (! is_array($payload)) {
            throw new PortalSsoException('Payload is not a JSON object');
        }

        // iss 必須完全相同
        if (! is_string($payload['iss'] ?? null) || ! hash_equals($this->issuer, $payload['iss'])) {
            throw new PortalSsoException('Issuer mismatch');
        }

        // aud 可為字串或陣列
        if (! $this->audienceMatches($payload['aud'] ?? null)) {
            throw new PortalSsoException('Audience mismatch');
        }

        // exp 必填；nbf／iat 有就驗，容忍 5 秒
        if (! isset($payload['exp']) || ! is_numeric($payload['exp'])) {
            throw new PortalSsoException('Missing exp');
        }
        $expiresAt = (float) $payload['exp'];
        if ($now > $expiresAt + self::CLOCK_LEEWAY) {
            throw new PortalSsoException('Ticket expired');
        }

        if (array_key_exists('nbf', $payload)) {
            if (! is_numeric($payload['nbf'])) {
                throw new PortalSsoException('Invalid nbf');
            }
            if ($now + self::CLOCK_LEEWAY < (float) $payload['nbf']) {
                throw new PortalSsoException('Ticket not yet valid');
            }
        }

        if (array_key_exists('iat', $payload)) {
            if (! is_numeric($payload['iat'])) {
                throw new PortalSsoException('Invalid iat');
            }
            if ($now + self::CLOCK_LEEWAY < (float) $payload['iat']) {
                throw new PortalSsoException('Ticket issued in the future');
            }
        }

        // sub、jti 為非空字串且長度 ≤ 64
        foreach (['sub', 'jti'] as $claim) {
            $value = $payload[$claim] ?? null;
            if (! is_string($value) || trim($value) === '' || strlen($value) > 64) {
                throw new PortalSsoException('Invalid ' . $claim);
            }
        }

        // Portal 用同一把金鑰簽 agent 模組票券；任何非空 typ 都不是給本系統的登入票。
        if (array_key_exists('typ', $payload) && $payload['typ'] !== null && $payload['typ'] !== '') {
            throw new PortalSsoException('Ticket has typ');
        }

        return [
            'sub' => $payload['sub'],
            'jti' => $payload['jti'],
            'exp' => (int) $expiresAt,
            'name' => is_string($payload['name'] ?? null) ? $payload['name'] : null,
        ];
    }

    /**
     * 解析 Ed25519 公鑰：接受 PEM（含字面 \n）或 PEM 本體的 base64。
     * 必須是 Ed25519 SPKI（DER 44 bytes，前綴 302a300506032b6570032100）。
     *
     * @return string 32 bytes raw public key
     *
     * @throws PortalSsoException
     */
    public static function parsePublicKey(string $raw): string
    {
        $value = trim($raw, " \t\n\r\0\x0B\"'");

        // env 檔常把換行寫成字面 \n
        $value = str_replace(['\\r\\n', '\\n', '\\r'], "\n", $value);

        if (str_contains($value, '-----BEGIN')) {
            if (! preg_match('/-----BEGIN PUBLIC KEY-----(.*?)-----END PUBLIC KEY-----/s', $value, $matches)) {
                throw new PortalSsoException('Public key PEM 格式錯誤');
            }
            $base64 = preg_replace('/\s+/', '', $matches[1]);
        } else {
            $base64 = preg_replace('/\s+/', '', $value);
        }

        if ($base64 === null || $base64 === '') {
            throw new PortalSsoException('Public key 內容為空');
        }

        $der = base64_decode($base64, true);
        if ($der === false) {
            throw new PortalSsoException('Public key 不是合法 base64');
        }

        $prefix = hex2bin(self::ED25519_SPKI_PREFIX_HEX);
        if (strlen($der) !== 44 || substr($der, 0, 12) !== $prefix) {
            throw new PortalSsoException('Public key 不是 Ed25519 SPKI');
        }

        return substr($der, 12, 32);
    }

    private function audienceMatches(mixed $audience): bool
    {
        if (is_string($audience)) {
            return hash_equals($this->audience, $audience);
        }

        if (is_array($audience) && array_is_list($audience)) {
            foreach ($audience as $item) {
                if (is_string($item) && hash_equals($this->audience, $item)) {
                    return true;
                }
            }
        }

        return false;
    }

    private static function base64UrlDecode(string $value): ?string
    {
        // JWS 必須是不含 padding 的 base64url
        if ($value === '' || ! preg_match('/^[A-Za-z0-9_-]+$/', $value)) {
            return null;
        }

        $padded = strtr($value, '-_', '+/');
        $remainder = strlen($padded) % 4;
        if ($remainder !== 0) {
            $padded .= str_repeat('=', 4 - $remainder);
        }

        $decoded = base64_decode($padded, true);

        return $decoded === false ? null : $decoded;
    }
}
