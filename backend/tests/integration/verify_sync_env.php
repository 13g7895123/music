<?php

/**
 * 測試專用：用 CI4 DotEnv 載入指定目錄的 .env，確認 SSO_PUBLIC_KEY 可被
 * PortalSso::parsePublicKey() 解析。
 *
 * 用法：php verify_sync_env.php <dotenv-directory>
 */
require __DIR__ . '/../../vendor/autoload.php';

use App\Libraries\PortalSso;
use CodeIgniter\Config\DotEnv;

if ($argc !== 2) {
    fwrite(STDERR, "usage: verify_sync_env.php <dotenv-directory>\n");
    exit(2);
}

try {
    $vars = (new DotEnv($argv[1]))->parse();
} catch (\Throwable $e) {
    fwrite(STDERR, "DotEnv parse failed: " . get_class($e) . "\n");
    exit(1);
}

$value = $vars['SSO_PUBLIC_KEY'] ?? null;
if (! is_string($value) || trim($value) === '') {
    fwrite(STDERR, "SSO_PUBLIC_KEY missing\n");
    exit(1);
}

try {
    $key = PortalSso::parsePublicKey($value);
} catch (\Throwable $e) {
    fwrite(STDERR, "PortalSso parse failed: " . get_class($e) . "\n");
    exit(1);
}

if (strlen($key) !== 32) {
    fwrite(STDERR, "Unexpected public key length\n");
    exit(1);
}

echo "ok\n";
