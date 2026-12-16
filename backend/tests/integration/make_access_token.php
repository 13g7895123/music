<?php

/**
 * 測試專用：以本系統的 JWT 金鑰簽發 access token，寫入檔案（不輸出內容）。
 *
 * 用法：php make_access_token.php <user-id> <output-path>
 */
require __DIR__ . '/../../vendor/autoload.php';

// JwtHelper 依賴 CI4 的全域 helpers；這個 CLI 腳本不啟動框架，補上最小實作。
if (! function_exists('env')) {
    function env(string $key, $default = null)
    {
        $value = getenv($key);

        return $value === false ? $default : $value;
    }
}
if (! function_exists('log_message')) {
    function log_message(string $level, string $message): bool
    {
        return true;
    }
}

if ($argc !== 3) {
    fwrite(STDERR, "usage: make_access_token.php <user-id> <output>\n");
    exit(1);
}

$userId = (int) $argv[1];
$output = $argv[2];

$token = \App\Helpers\JwtHelper::generateAccessToken($userId);

file_put_contents($output, $token);
chmod($output, 0644);
