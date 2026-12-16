<?php

require __DIR__ . '/../vendor/autoload.php';

// 單元測試不啟動 CI4，補上 JwtHelper 需要的最小全域 helpers。
if (! function_exists('env')) {
    function env(string $key, $default = null)
    {
        if (array_key_exists($key, $_ENV)) {
            return $_ENV[$key];
        }
        if (array_key_exists($key, $_SERVER)) {
            return $_SERVER[$key];
        }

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

$jwtSecret = 'test-only-jwt-secret-key-0123456789abcdef';
putenv('JWT_SECRET_KEY=' . $jwtSecret);
$_ENV['JWT_SECRET_KEY'] = $jwtSecret;
$_SERVER['JWT_SECRET_KEY'] = $jwtSecret;
putenv('app.baseURL=http://localhost/');
