<?php

namespace App\Controllers\Concerns;

use App\Helpers\JwtHelper;
use App\Models\LineLoginLogModel;

/**
 * 認證 token 產生與 cookie 設定。
 *
 * 由 Auth（LINE／mock／refresh）與 SsoController 共用，避免兩份實作行為分歧。
 * 使用此 trait 的控制器必須提供 $tokenModel（UserTokenModel）與 $request，
 * 並宣告 $lineLoginLogModel（可為 null，第一次寫入記錄時才建立）。
 */
trait AuthTokenTrait
{
    /**
     * 取得 LINE 登入記錄 model（延遲建立，避免公開端點在沒有資料庫時就初始化）。
     */
    protected function authLoginLogModel(): LineLoginLogModel
    {
        if (! $this->lineLoginLogModel instanceof LineLoginLogModel) {
            $this->lineLoginLogModel = new LineLoginLogModel();
        }

        return $this->lineLoginLogModel;
    }

    /**
     * 生成應用 token（JWT access + refresh）並寫入 user_tokens。
     *
     * 記錄內容只保留成功與否、步驟與例外類別；不得寫入金鑰、token 片段、
     * jti、hash 片段、SQL 或 trace。
     *
     * @return array|null
     */
    protected function generateUserToken(int $userId): ?array
    {
        $debugInfo = [];
        $sessionId = session_id() ?: 'no-session-' . uniqid();

        try {
            $debugInfo['start'] = [
                'user_id' => $userId,
                'timestamp' => date('Y-m-d H:i:s'),
                'session_id' => $sessionId,
            ];

            // 只確認金鑰存在，不記錄長度或片段。
            $secretKey = getenv('JWT_SECRET_KEY');
            if (empty($secretKey)) {
                $secretKey = $_ENV['JWT_SECRET_KEY'] ?? null;
            }
            $debugInfo['jwt_secret_check'] = [
                'has_key' => ! empty($secretKey),
            ];

            // 生成 JWT access token
            try {
                $accessToken = JwtHelper::generateAccessToken($userId);
                $debugInfo['access_token'] = ['success' => true];
            } catch (\Exception $e) {
                $debugInfo['access_token'] = [
                    'success' => false,
                    'error_class' => get_class($e),
                ];

                $this->authLoginLogModel()->insert([
                    'session_id' => $sessionId,
                    'step' => 'generate_token_access_fail',
                    'status' => 'error',
                    'error_message' => 'Access token generation failed: ' . get_class($e),
                    'response_data' => json_encode($debugInfo),
                ]);
                throw $e;
            }

            // 取得裝置資訊並生成 JWT refresh token
            $userAgent = $this->request->getUserAgent()->getAgentString();
            $ipAddress = $this->request->getIPAddress();
            $deviceId = md5($userAgent . $ipAddress);

            try {
                $refreshToken = JwtHelper::generateRefreshToken($userId, $deviceId);
                $debugInfo['refresh_token'] = ['success' => true];
            } catch (\Exception $e) {
                $debugInfo['refresh_token'] = [
                    'success' => false,
                    'error_class' => get_class($e),
                ];

                $this->authLoginLogModel()->insert([
                    'session_id' => $sessionId,
                    'step' => 'generate_token_refresh_fail',
                    'status' => 'error',
                    'error_message' => 'Refresh token generation failed: ' . get_class($e),
                    'response_data' => json_encode($debugInfo),
                ]);
                throw $e;
            }

            // 解碼 refresh token 取得 jti（用於撤銷機制）；jti 不寫入記錄。
            $jti = null;
            try {
                $refreshDecoded = JwtHelper::decode($refreshToken);
                $jti = $refreshDecoded->jti ?? null;
                $debugInfo['jwt_decode'] = ['success' => ! empty($jti)];
            } catch (\Exception $e) {
                $debugInfo['jwt_decode'] = [
                    'success' => false,
                    'error_class' => get_class($e),
                ];
                // 解碼失敗不是致命錯誤，繼續處理
            }

            // 準備將 refresh token 資訊存入資料庫
            $refreshExpireSeconds = (int) getenv('JWT_REFRESH_TOKEN_EXPIRE') ?: 2592000;
            $accessExpireSeconds = (int) getenv('JWT_ACCESS_TOKEN_EXPIRE') ?: 900;

            $tokenData = [
                'user_id' => $userId,
                'access_token' => hash('sha256', $accessToken), // 保留用於相容性
                'refresh_token' => $jti ?: hash('sha256', $refreshToken), // 優先使用 jti
                'token_type' => 'jwt',
                'expires_at' => date('Y-m-d H:i:s', time() + $refreshExpireSeconds),
                'device_id' => $deviceId,
                'user_agent' => $userAgent,
                'ip_address' => $ipAddress,
            ];

            // 嘗試插入資料庫
            try {
                $inserted = $this->tokenModel->insert($tokenData);

                if (! $inserted) {
                    $debugInfo['db_insert'] = ['success' => false];

                    $this->authLoginLogModel()->insert([
                        'session_id' => $sessionId,
                        'step' => 'generate_token_db_insert_fail',
                        'status' => 'error',
                        'error_message' => 'Database insert failed',
                        'response_data' => json_encode($debugInfo),
                    ]);

                    log_message('error', 'Failed to insert token data to database');
                    return null;
                }

                $debugInfo['db_insert'] = ['success' => true];
            } catch (\Exception $e) {
                $debugInfo['db_insert'] = [
                    'success' => false,
                    'error_class' => get_class($e),
                ];

                $this->authLoginLogModel()->insert([
                    'session_id' => $sessionId,
                    'step' => 'generate_token_db_exception',
                    'status' => 'error',
                    'error_message' => 'Database exception: ' . get_class($e),
                    'response_data' => json_encode($debugInfo),
                ]);
                throw $e;
            }

            // 成功生成 token - 只記錄步驟與成功狀態
            $this->authLoginLogModel()->insert([
                'session_id' => $sessionId,
                'step' => 'generate_token_success_detail',
                'status' => 'success',
                'response_data' => json_encode($debugInfo),
            ]);

            return [
                'access_token' => $accessToken,
                'refresh_token' => $refreshToken,
                'access_expires_in' => $accessExpireSeconds,
                'refresh_expires_in' => $refreshExpireSeconds,
            ];
        } catch (\Exception $e) {
            $debugInfo['exception'] = ['class' => get_class($e)];

            $this->authLoginLogModel()->insert([
                'session_id' => $sessionId,
                'step' => 'generate_token_exception',
                'status' => 'error',
                'error_message' => get_class($e),
                'response_data' => json_encode($debugInfo),
            ]);

            log_message('error', 'Failed to generate JWT token: ' . get_class($e));
            return null;
        }
    }

    /**
     * 設置認證 Cookies 到 Response 對象
     *
     * 注意：此方法返回 cookie 配置數組，需要手動附加到 response 中
     * 這是為了解決 CodeIgniter redirect() 會覆蓋 cookies 的問題
     *
     * @param string      $accessToken  Access token
     * @param string|null $refreshToken Refresh token (optional)
     * @return array Cookie configurations for manual setting
     */
    protected function setAuthCookie(string $accessToken, ?string $refreshToken = null): array
    {
        $isProduction = getenv('CI_ENVIRONMENT') === 'production';
        $cookieDomain = getenv('COOKIE_DOMAIN', '');

        $cookies = [];

        // Access Token Cookie（短期有效）
        $accessExpireSeconds = (int) getenv('JWT_ACCESS_TOKEN_EXPIRE', 900); // 預設 15 分鐘
        $accessCookieConfig = [
            'name' => 'access_token',
            'value' => $accessToken,
            'expire' => $accessExpireSeconds,
            'path' => '/',
            'secure' => $isProduction,
            'httponly' => true,
            'samesite' => 'Lax',
        ];

        if (! empty($cookieDomain)) {
            $accessCookieConfig['domain'] = $cookieDomain;
        }

        $cookies[] = $accessCookieConfig;

        log_message('info', '🍪 Setting access_token cookie: ' . json_encode([
            'expires_in' => $accessExpireSeconds . 's',
            'secure' => $accessCookieConfig['secure'],
            'httponly' => $accessCookieConfig['httponly'],
            'samesite' => $accessCookieConfig['samesite'],
            'domain' => $accessCookieConfig['domain'] ?? '(not set)',
            'path' => $accessCookieConfig['path'],
        ]));

        // Refresh Token Cookie（長期有效）
        if ($refreshToken !== null) {
            $refreshExpireSeconds = (int) getenv('JWT_REFRESH_TOKEN_EXPIRE', 2592000); // 預設 30 天
            $refreshCookieConfig = [
                'name' => 'refresh_token',
                'value' => $refreshToken,
                'expire' => $refreshExpireSeconds,
                'path' => '/',
                'secure' => $isProduction,
                'httponly' => true,
                'samesite' => 'Lax',
            ];

            if (! empty($cookieDomain)) {
                $refreshCookieConfig['domain'] = $cookieDomain;
            }

            $cookies[] = $refreshCookieConfig;

            log_message('info', '🍪 Setting refresh_token cookie: ' . json_encode([
                'expires_in' => $refreshExpireSeconds . 's',
                'secure' => $refreshCookieConfig['secure'],
                'httponly' => $refreshCookieConfig['httponly'],
                'samesite' => $refreshCookieConfig['samesite'],
                'domain' => $refreshCookieConfig['domain'] ?? '(not set)',
                'path' => $refreshCookieConfig['path'],
            ]));
        }

        return $cookies;
    }
}
