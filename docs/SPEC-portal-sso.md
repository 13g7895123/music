# SPEC：Portal SSO 登入＋綁定 LINE 帳號（含 LINE 除錯 API 收斂）

日期：2026-12-16　風險：高（登入、金鑰、公開端點）　狀態：程式完成，待上線

## 1. 目標

1. 關閉不需登入就能讀的 LINE 登入記錄與除錯 API，並停止記錄金鑰／權杖片段。
2. 已用 LINE 登入的使用者可以把 Portal 帳號綁到自己的 Music 帳號；之後可從 Portal 直接登入，看到原本的播放清單。
3. LINE 登入流程與既有資料不變。

Portal（`/home/jarvis/project/idea/76_portal`）**不改程式**，只在管理頁新增 audience。協定：`76_portal/skills/portal-sso/SKILL.md`。
參考實作（先登入、再連結）：`47_coupang-analysis/docs/sso-portal.md`、`backend/internal/service/sso.go`、`frontend/utils/ssoLink.ts`、`frontend/pages/sso/callback.vue`。

## 2. 決策

- 不自動建立帳號、不用名稱比對；未綁定的 Portal 帳號一律拒絕，提示先用 LINE 登入並綁定。
- 一個 Portal 帳號 ↔ 一個 Music 使用者（雙向唯一）。已綁定時不覆寫，需先解除。
- 登出不連動（不做 single logout）；不做角色限制。
- SSO 端點的業務錯誤**不可回 401**：前端 axios 攔截器看到 401 會去 refresh 並導回首頁。`auth` filter 自己回的 401 除外。
- 不記錄 ticket、link token、JWT、公鑰以外的金鑰內容。

## 3. 階段一：安全收斂（後端＋前端）

後端：
- 刪除 `auth/line/logs/*` 與 `debug/line-login/*` 全部路由，刪除 `LineLoginDebug.php`，以及 `Auth.php` 中因此沒有路由的方法（`lineLoginErrors`、`lineLoginSession`、`lineLoginUserHistory`、`getLineLoginLogs`、`getLineLoginErrors`、`seedTestLogs`）。刪除 `scripts/check_line_logs.sh`。`docs/old` 不動。
- `generateUserToken()`：`$debugInfo` 與 log 不得含 `key_prefix`、`key_length`、token `prefix`、`jti`、hash 片段、SQL `last_query`、例外 `trace`；只留成功與否、步驟、例外類別。`setAuthCookie()` 移除 `token_preview`。
- 檢查 `Auth.php`、`AuthFilter.php`、`JwtHelper.php` 其他 log：不得輸出 cookie 內容（AuthFilter 的 `cookie_header`）、code、state、token 或金鑰片段；`line_login_logs` 也不得寫入 state 內容（`state_preview`、`decoded_state`）。
- Migration：`UPDATE line_login_logs SET response_data = NULL WHERE step LIKE 'generate_token%'`；`decode_state*`／`generate_state`／`validate_state` 的 `request_data`、`response_data` 一併清為 NULL。只清欄位，不刪列；`down()` 為 no-op 並註明不可還原。

前端：刪除 `/line-logs` 路由與 `LineLoginLogs.vue`；`services/api.js` 攔截器不得把 request `data`／`headers` 與 response `data`／`headers` 印到 console（SSO ticket 與 link token 會經過這裡），只印 method、url、status。

營運（上線時由使用者執行，不寫進程式）：更換 `JWT_SECRET_KEY`（≥ 32 字元），所有人需重新登入。

## 4. 階段二：後端 SSO

### 設定（env，經 `docker/docker-compose.yml` 傳入 backend；兩個 `.env.*.example` 補上；確認 `scripts/_common.sh` 的 env 同步也有帶到）

| 變數 | 說明 |
|---|---|
| `SSO_PUBLIC_KEY` | Portal 公鑰。單行，接受 PEM（換行寫成 `\n`）或 PEM 本體的 base64。空白＝停用 |
| `SSO_ISSUER` | 與 ticket `iss` 完全相同 |
| `SSO_AUDIENCE` | 預設 `music` |
| `SSO_PORTAL_URL` | 空白時用 `SSO_ISSUER` |

公鑰必須是 Ed25519 SPKI（DER 共 44 bytes，前綴 `302a300506032b6570032100`），否則視為設定錯誤：SSO 停用並記 error log，LINE 登入不受影響。

### 資料表（新 migration）
- `user_sso_identities`：`id`、`user_id`（UNIQUE，型別與 `users.id` 相同，FK → `users.id` ON DELETE CASCADE）、`portal_sub` VARCHAR(64) UNIQUE（區分大小寫）、`portal_name` VARCHAR(255) NULL、`created_at`、`last_login_at` NULL。
- `sso_consumed_tickets`：`jti` VARCHAR(64) 主鍵、`expires_at`（索引）。用 `INSERT IGNORE` 的受影響筆數判斷是否第一次使用；成功後順手清掉過期列。

### 驗票（獨立類別 `App\Libraries\PortalSso`，驗證邏輯不碰 DB，方便單元測試）
1. 長度上限 4096；三段 base64url；先檢查 header `alg === 'EdDSA'`，再以 `sodium_crypto_sign_verify_detached` 驗章。
2. `iss` 完全相同；`aud`（字串或陣列）包含設定值；`exp` 必填、`nbf`／`iat` 有就驗，容忍 5 秒；`sub`、`jti` 為非空字串且長度 ≤ 64。
3. **payload 含非空 `typ` 一律拒絕**（Portal 用同一把金鑰簽 agent 模組票券）。
4. 通過後才消耗 `jti`。時間用可注入的 now。

### API（皆在 `/api/auth/sso`，回應 `Cache-Control: no-store`；格式沿用 `{success, message, data}`，錯誤多一個 `code`）

| Method | Path | 驗證 | 行為 |
|---|---|---|---|
| GET | `config` | 無 | `data: {enabled, login_url}`；`login_url = <portal>/?sso_target=<aud>`，停用時為 null |
| POST | `exchange` | 無 | `{ticket}` → 找綁定 → 設定與 LINE 登入相同的 cookie；`data: {user}`（同 `GET auth/user` 的欄位） |
| GET | `link` | auth | `data: {linked, portal_name, linked_at, last_login_at}` |
| POST | `link/start` | auth | `data: {login_url, link_token}` |
| POST | `link` | auth | `{ticket, link_token}` → 建立綁定，回傳同 GET `link` |
| DELETE | `link` | auth | 解除自己的綁定；沒有綁定也回成功 |

- `link_token`：HS256（沿用 `JwtHelper` 的金鑰與 type 檢查），type `sso_link`、`sub`＝Music user id、隨機 jti、10 分鐘。必須與目前登入者一致；不可當 access／refresh token 用，反之亦然。**先驗 link token，再驗並消耗 ticket**。
- 軟刪除或非 active 的使用者不可用 SSO 登入（不自動恢復；恢復仍走 LINE）。
- 綁定衝突靠 DB UNIQUE 判定（並發安全），不可先查再寫當唯一保護。

錯誤碼：`server_error` 500（非預期錯誤）、`sso_disabled` 503、`invalid_request` 400、`invalid_ticket` 400（含過期、簽章錯）、`ticket_used` 409、`not_linked` 403、`account_disabled` 403、`invalid_link_token` 403、`portal_already_linked` 409（Portal 帳號已綁別人）、`user_already_linked` 409（自己已綁另一個 Portal）。同一組已綁定再綁一次視為成功。對外訊息用繁中，不透露驗票細節。

共用：token 生成與 cookie 設定現在是 `Auth` 的 private 方法；用最小改動讓新的 `SsoController` 共用（例如抽成 trait），不可複製一份，LINE 與 mock 行為不變。

### 測試
建立 `backend/phpunit.xml` 與 `backend/tests/`（repo 目前沒有後端測試）。測試金鑰在測試中動態產生。至少涵蓋：正確票、簽章錯、`alg=none`／HS256、iss／aud 錯、aud 陣列、過期、nbf 未到、缺 sub／jti、含 typ、公鑰格式（PEM、base64、壞的、非 Ed25519）。
另用拋棄式 MariaDB＋實際 HTTP 驗證：綁定→登入→重放 409→未綁定 403→兩種衝突→他人 link token 403→access token 冒充 link token 403→解除→軟刪除拒絕→LINE／mock 登入不變→被刪的除錯路由 404。並跑 migration up／down／up。

## 5. 階段二：前端

- `services/api.js` 加 `ssoService`（六個端點）。
- 路由 `/sso/callback`（公開）→ `views/SsoCallback.vue`：
  1. 讀 `ticket` 後**立刻** `history.replaceState` 從網址移除（保留 vue-router 的 state）。
  2. 本分頁 sessionStorage 有 link token → 取出並立即刪除 → 呼叫 `link` → 成功導到 `/account`。沒有 → 呼叫 `exchange` → 成功後 `checkAuth()` 再導到 `/`。
  3. 防重複送出；缺 ticket、各錯誤碼顯示清楚說明與下一步。`not_linked`：「請先用 LINE 登入，再到帳號設定綁定 Portal」並附 LINE 登入按鈕。
- 路由 `/account`（requireAuth）→ `views/AccountSettings.vue`：顯示 LINE 帳號名稱與頭像、Portal 綁定狀態；「連結 Portal 帳號」「解除綁定」（需確認）。SSO 停用時顯示未啟用，不給按鈕。
- `UserMenu.vue`：未登入且 SSO 啟用時，LINE 按鈕旁加「Portal 登入」；已登入時名稱／頭像可進 `/account`。SSO config 讀取失敗時只顯示 LINE 登入。
- link token 存 sessionStorage 並記建立時間，超過 10 分鐘視為不存在；按「Portal 登入」前先清掉殘留的 link token。
- 沿用現有樣式變數與元件，不加套件；375px 不破版；鍵盤可操作，狀態訊息用 `role="status"`／`role="alert"`。
- Vitest：callback 的登入／綁定／缺 ticket／錯誤碼／只送一次／網址移除 ticket；link token 過期；帳號頁三種狀態；UserMenu 按鈕顯示條件。

## 6. 分工（team：`music-sso`）
- 後端（claude＋ollama）：`backend/**`、`docker/**`、`scripts/**`、`README.md`。
- 前端（gemini-4-hydrogen-high）：`frontend/**`。
- 沒有素材需求。雙方都不 commit、不 push，不碰 `261023_v1.png`、實際的 `.env.*`、執行中的容器與正式站。

## 7. 驗收
- [x] §3 路由全部 404，程式與 log 不再輸出金鑰、權杖片段。
- [x] §4 測試與 HTTP 驗證全過；LINE 與 mock 登入行為不變。
- [x] §5 測試、build 通過；真瀏覽器走完綁定與登入。
- [x] SSO 未設定時，網站行為與現在相同。

## 8. 上線與回滾
1. Portal「SSO 管理」新增 audience `music`、callback `https://<music 網域>/sso/callback`，從「整合資料」複製公鑰與 issuer。
2. Music 設定 `SSO_*`、更換 `JWT_SECRET_KEY`，部署並跑 migration。
3. 用 LINE 登入 → 帳號設定綁定 → 登出 → 從 Portal 點卡片登入。

回滾：清空 `SSO_PUBLIC_KEY` 即停用 SSO，LINE 登入不受影響；新表可保留。記錄清理不可還原。

## 9. Results（2026-12-16，未 commit、未部署）
- 後端：PHPUnit 44 項；`backend/tests/integration/run.sh` 連續 5 次通過（每次 85 項檢查）。
- 前端：Vitest 57 項、build 通過。
- 端對端：真後端（LINE 模式）＋Chromium 375px，19 項通過；Portal 以測試金鑰模擬，**尚未對真實 Portal 驗證**。
- 審查時追加：本系統 JWT 驗證加 5 秒時鐘容忍；`sync_backend_env` 為 `SSO_PUBLIC_KEY` 加引號；未定義的 `/api/*` 改回 JSON 404。
