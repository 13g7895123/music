<?php

namespace App\Controllers;

use App\Controllers\Concerns\AuthTokenTrait;
use App\Helpers\JwtHelper;
use App\Libraries\PortalSso;
use App\Libraries\PortalSsoException;
use App\Models\SsoConsumedTicketModel;
use App\Models\UserModel;
use App\Models\UserSsoIdentityModel;
use App\Models\UserTokenModel;
use CodeIgniter\HTTP\ResponseInterface;

/**
 * Portal SSO：登入（exchange）與帳號綁定。
 *
 * 業務錯誤一律使用 {success:false, message, data, code}，不可回 401
 * （前端 axios 攔截器看到 401 會 refresh 並導回首頁）。
 * auth filter 自己回的 401 除外。
 */
class SsoController extends BaseController
{
    use AuthTokenTrait;

    protected $userModel;
    protected $tokenModel;
    protected $lineLoginLogModel; // AuthTokenTrait 使用；延遲建立

    protected UserSsoIdentityModel $identityModel;
    protected SsoConsumedTicketModel $ticketModel;
    private PortalSso $sso;

    public function __construct()
    {
        helper('cookie');

        $this->userModel = new UserModel();
        $this->tokenModel = new UserTokenModel();
        $this->identityModel = new UserSsoIdentityModel();
        $this->ticketModel = new SsoConsumedTicketModel();
        $this->sso = PortalSso::fromEnvironment();
    }

    /**
     * GET /api/auth/sso/config
     */
    public function config(): ResponseInterface
    {
        return $this->ssoResponse([
            'success' => true,
            'message' => 'OK',
            'data' => [
                'enabled' => $this->sso->isEnabled(),
                'login_url' => $this->sso->loginUrl(),
            ],
        ]);
    }

    /**
     * POST /api/auth/sso/exchange
     */
    public function exchange(): ResponseInterface
    {
        if (! $this->sso->isEnabled()) {
            return $this->ssoError('sso_disabled', 'Portal 單一登入尚未啟用', 503);
        }

        $ticket = $this->inputString('ticket');
        if ($ticket === null) {
            return $this->ssoError('invalid_request', '請求內容不完整', 400);
        }

        try {
            $claims = $this->sso->verifyTicket($ticket);
        } catch (PortalSsoException $e) {
            return $this->ssoError('invalid_ticket', 'Portal 登入憑證無效或已過期，請重新操作', 400);
        }

        if (! $this->consumeTicket($claims)) {
            return $this->ssoError('ticket_used', '此 Portal 登入憑證已使用過，請重新操作', 409);
        }

        $identity = $this->identityModel->findByPortalSub($claims['sub']);
        if (! $identity) {
            return $this->ssoError('not_linked', '此 Portal 帳號尚未與本站帳號綁定，請先使用 LINE 登入並完成綁定', 403);
        }

        $user = $this->userModel->withDeleted()->find((int) $identity['user_id']);
        if (! $user || ($user['deleted_at'] ?? null) !== null || ($user['status'] ?? '') !== 'active') {
            return $this->ssoError('account_disabled', '此帳號已停用，請聯絡管理員', 403);
        }

        $this->identityModel->update((int) $identity['id'], [
            'last_login_at' => date('Y-m-d H:i:s'),
        ]);

        $appToken = $this->generateUserToken((int) $user['id']);
        if (! $appToken) {
            return $this->ssoError('server_error', '無法建立登入狀態，請稍後再試', 500);
        }

        $cookieConfigs = $this->setAuthCookie($appToken['access_token'], $appToken['refresh_token']);

        unset($user['deleted_at']);

        $response = $this->ssoResponse([
            'success' => true,
            'message' => '登入成功',
            'data' => ['user' => $user],
        ]);

        foreach ($cookieConfigs as $cookieConfig) {
            $response->setCookie($cookieConfig);
        }

        return $response;
    }

    /**
     * GET /api/auth/sso/link
     */
    public function linkStatus(): ResponseInterface
    {
        return $this->ssoResponse([
            'success' => true,
            'message' => 'OK',
            'data' => $this->linkData($this->currentUserId()),
        ]);
    }

    /**
     * POST /api/auth/sso/link/start
     */
    public function linkStart(): ResponseInterface
    {
        if (! $this->sso->isEnabled()) {
            return $this->ssoError('sso_disabled', 'Portal 單一登入尚未啟用', 503);
        }

        $loginUrl = $this->sso->loginUrl();
        if ($loginUrl === null) {
            return $this->ssoError('sso_disabled', 'Portal 單一登入尚未啟用', 503);
        }

        try {
            $linkToken = JwtHelper::generateSsoLinkToken($this->currentUserId());
        } catch (\Exception $e) {
            log_message('error', 'Failed to generate SSO link token: ' . get_class($e));
            return $this->ssoError('server_error', '無法建立綁定請求，請稍後再試', 500);
        }

        return $this->ssoResponse([
            'success' => true,
            'message' => 'OK',
            'data' => [
                'login_url' => $loginUrl,
                'link_token' => $linkToken,
            ],
        ]);
    }

    /**
     * POST /api/auth/sso/link
     */
    public function link(): ResponseInterface
    {
        if (! $this->sso->isEnabled()) {
            return $this->ssoError('sso_disabled', 'Portal 單一登入尚未啟用', 503);
        }

        $ticket = $this->inputString('ticket');
        $linkToken = $this->inputString('link_token');
        if ($ticket === null || $linkToken === null) {
            return $this->ssoError('invalid_request', '請求內容不完整', 400);
        }

        $userId = $this->currentUserId();

        // 先驗 link token，避免無效請求白白消耗 ticket
        $decoded = JwtHelper::verifyToken($linkToken, 'sso_link');
        if (
            ! $decoded
            || ($decoded->type ?? null) !== 'sso_link'
            || (int) ($decoded->sub ?? 0) !== $userId
            || empty($decoded->jti)
        ) {
            return $this->ssoError('invalid_link_token', '綁定請求無效或已過期，請重新發起綁定', 403);
        }

        try {
            $claims = $this->sso->verifyTicket($ticket);
        } catch (PortalSsoException $e) {
            return $this->ssoError('invalid_ticket', 'Portal 登入憑證無效或已過期，請重新操作', 400);
        }

        if (! $this->consumeTicket($claims)) {
            return $this->ssoError('ticket_used', '此 Portal 登入憑證已使用過，請重新操作', 409);
        }

        $binding = $this->bindIdentity($userId, $claims);
        if (! $binding['ok']) {
            if ($binding['code'] === 'portal_already_linked') {
                return $this->ssoError('portal_already_linked', '此 Portal 帳號已綁定其他帳號', 409);
            }

            return $this->ssoError('user_already_linked', '目前帳號已綁定其他 Portal 帳號，請先解除綁定', 409);
        }

        return $this->ssoResponse([
            'success' => true,
            'message' => '綁定成功',
            'data' => $this->linkData($userId),
        ]);
    }

    /**
     * DELETE /api/auth/sso/link
     */
    public function unlink(): ResponseInterface
    {
        $userId = $this->currentUserId();

        $this->identityModel->where('user_id', $userId)->delete();

        return $this->ssoResponse([
            'success' => true,
            'message' => '已解除綁定',
            'data' => $this->linkData($userId),
        ]);
    }

    /**
     * 建立綁定。衝突一律由 DB UNIQUE 判定，避免先查再寫的競態。
     *
     * @param array{sub: string, jti: string, exp: int, name: ?string} $claims
     *
     * @return array{ok: bool, code?: string}
     */
    private function bindIdentity(int $userId, array $claims): array
    {
        $portalName = $claims['name'] === null ? null : mb_substr($claims['name'], 0, 255);

        $inserted = false;
        try {
            $inserted = (bool) $this->identityModel->insert([
                'user_id' => $userId,
                'portal_sub' => $claims['sub'],
                'portal_name' => $portalName,
                'created_at' => date('Y-m-d H:i:s'),
                'last_login_at' => null,
            ]);
        } catch (\Throwable $e) {
            // UNIQUE 衝突會拋 DatabaseException（DBDebug 開啟時），交給下方判斷
            $inserted = false;
        }

        if ($inserted) {
            return ['ok' => true];
        }

        $bySub = $this->identityModel->findByPortalSub($claims['sub']);
        $byUser = $this->identityModel->findByUserId($userId);

        // 同一組已綁定再綁一次視為成功
        if ($bySub !== null && (int) $bySub['user_id'] === $userId) {
            return ['ok' => true];
        }

        if ($bySub !== null) {
            return ['ok' => false, 'code' => 'portal_already_linked'];
        }

        if ($byUser !== null) {
            return ['ok' => false, 'code' => 'user_already_linked'];
        }

        throw new \RuntimeException('Failed to create SSO binding');
    }

    /**
     * 驗票通過後才消耗 jti；成功後順手清掉過期列。
     *
     * @param array{jti: string, exp: int} $claims
     */
    private function consumeTicket(array $claims): bool
    {
        // 記到「實際可接受的最後時間」為止，避免票券在 5 秒容忍窗內被清掉後重放
        $expiresAt = date('Y-m-d H:i:s', $claims['exp'] + PortalSso::CLOCK_LEEWAY);

        $fresh = $this->ticketModel->consume($claims['jti'], $expiresAt);

        if ($fresh) {
            $this->ticketModel->pruneExpired(date('Y-m-d H:i:s'));
        }

        return $fresh;
    }

    private function linkData(int $userId): array
    {
        $identity = $this->identityModel->findByUserId($userId);

        if ($identity === null) {
            return [
                'linked' => false,
                'portal_name' => null,
                'linked_at' => null,
                'last_login_at' => null,
            ];
        }

        return [
            'linked' => true,
            'portal_name' => $identity['portal_name'],
            'linked_at' => $identity['created_at'],
            'last_login_at' => $identity['last_login_at'],
        ];
    }

    private function currentUserId(): int
    {
        return (int) ($this->request->userId ?? 0);
    }

    /**
     * 取得 JSON body 的字串欄位；缺欄位、型別錯誤或空白都視為無效。
     */
    private function inputString(string $key): ?string
    {
        $data = $this->request->getJSON(true);
        if (! is_array($data) || ! isset($data[$key]) || ! is_string($data[$key])) {
            return null;
        }

        $value = trim($data[$key]);

        return $value === '' ? null : $value;
    }

    private function ssoResponse(array $body, int $status = 200): ResponseInterface
    {
        return $this->response
            ->setStatusCode($status)
            ->setHeader('Cache-Control', 'no-store')
            ->setJSON($body);
    }

    private function ssoError(string $code, string $message, int $status): ResponseInterface
    {
        return $this->ssoResponse([
            'success' => false,
            'message' => $message,
            'data' => null,
            'code' => $code,
        ], $status);
    }
}
