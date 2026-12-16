<?php

/**
 * 測試專用：以給定的 Ed25519 私鑰簽一張 Portal ticket，寫入檔案（不輸出內容）。
 *
 * 用法：php make_ticket.php <secret-key-path> <output-path> <sub> <name>
 */
if ($argc !== 5) {
    fwrite(STDERR, "usage: make_ticket.php <secret> <output> <sub> <name>\n");
    exit(1);
}

$secret = file_get_contents($argv[1]);
$output = $argv[2];
$sub = $argv[3];
$name = $argv[4];

$now = time();
$claims = [
    'iss' => getenv('SSO_ISSUER') ?: 'https://portal.example',
    'aud' => getenv('SSO_AUDIENCE') ?: 'music',
    'sub' => $sub,
    'jti' => bin2hex(random_bytes(16)),
    'iat' => $now,
    'nbf' => $now - 5,
    'exp' => $now + 60,
    'name' => $name,
    'role' => 'user',
];

$encode = static fn (string $value): string =>
    rtrim(strtr(base64_encode($value), '+/', '-_'), '=');

$header = $encode(json_encode(['alg' => 'EdDSA', 'typ' => 'JWT']));
$payload = $encode(json_encode($claims, JSON_UNESCAPED_SLASHES));
$signature = sodium_crypto_sign_detached($header . '.' . $payload, $secret);

file_put_contents($output, $header . '.' . $payload . '.' . $encode($signature));
chmod($output, 0644);
