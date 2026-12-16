# Free YouTube 播放清單管理系統

## 專案結構

```
free_youtube/
├── backend/                    # CodeIgniter 4 後端 API
│   ├── app/
│   │   ├── Config/
│   │   ├── Controllers/
│   │   ├── Models/
│   │   ├── Entities/
│   │   └── Database/
│   ├── public/
│   └── tests/
├── frontend/                   # Vue.js 3 前端應用
│   ├── src/
│   │   ├── components/
│   │   ├── views/
│   │   ├── stores/
│   │   ├── services/
│   │   └── router/
│   ├── public/
│   ├── package.json
│   ├── vite.config.js
│   └── vitest.config.js
├── docker/                     # Docker / Compose 部署設定（單一來源）
│   ├── docker-compose.yml
│   ├── envs/                   # .env.<env>.example（入庫）與 .env.<env>（不入庫）
│   └── nginx/
├── scripts/                    # 部署腳本（皆吃 <env> 參數）
│   ├── deploy.sh
│   └── _common.sh              # 共用函式：環境檢查、密鑰偵測、compose 包裝
├── .gitignore
└── README.md

```

## 服務端口

對外只開 `APP_PORT`（Docker 內部 nginx 為唯一入口），其餘服務僅在內部網路互通。

| 服務 | 對外方式 |
|------|----------|
| nginx | `APP_PORT`（預設 80） |
| frontend / backend | 只透過 nginx |
| phpMyAdmin | 只透過 nginx `/pma/` |
| MariaDB | 不對外；經由 phpMyAdmin 或 `docker compose exec mariadb` |

## 快速開始

### 前提條件
- Node.js 18+
- Docker & Docker Compose v2
- Composer (for backend)

### 快速部署

所有環境啟動一律走 `scripts/deploy.sh`，由腳本統一處理「從 `docker/envs/.env.<env>` 複製到 `docker/.env`」的步驟。

```bash
# 1. 從範本建立環境設定（每個環境只需一次，此檔不入庫）
cp docker/envs/.env.development.example docker/envs/.env.development

# 2. 部署
./scripts/deploy.sh development
```

合法環境名：`development` / `production`（白名單定義於 `scripts/_common.sh` 的 `VALID_ENVS`）。

#### 旗標

| 旗標 | 說明 |
| --- | --- |
| `--auto-secrets` | 偵測到弱密鑰自動產生（無互動） |
| `--skip-secrets` | 跳過密鑰偵測（production 需配合 `--i-know-what-im-doing`） |
| `--fail-on-weak` | 偵測到弱密鑰直接 exit 1（CI gate 用） |
| `--skip-port-check` | 跳過 port 佔用預檢查 |
| `-h, --help` | 顯示說明 |

未指定時為互動模式；**非 TTY 環境會自動降為 `--fail-on-weak`**，避免 CI 卡在提示。

#### 密鑰偵測

`deploy.sh` 會掃描 `docker/.env`，依變數名分類（`*_PASS*` / `*_SECRET*` / `JWT_*` / `*_TOKEN` 等），比對弱值樣式（`changeme`、`your_*_here`、空值⋯⋯）。自動產生時會同步寫回 `docker/envs/.env.<env>`，並在終端只顯示前 8 碼。

> ⚠️ **資料庫已初始化時勿輪替 DB 密碼**：MariaDB 只在初始化空 volume 時套用密碼環境變數。若 volume 已存在，輪替 `DB_PASS` / `MYSQL_ROOT_PASSWORD` 不會生效，後端會因密碼不符而連不上。腳本偵測到既有 volume 時會提出警告。

### 本機開發（不走 Docker）

```bash
# 前端
cd frontend && npm install && npm run dev

# 後端（需先執行過 deploy.sh 以產生 backend/.env）
cd backend && composer install && php spark serve
```

### 資料庫管理

phpMyAdmin：`http://localhost:${APP_PORT}/pma/`

帳號密碼為 `docker/envs/.env.<env>` 中的 `DB_USER` / `DB_PASS`（或 `root` / `MYSQL_ROOT_PASSWORD`）。

## CI / CD

GitHub Actions 有兩條 pipeline：

| Workflow | 觸發 | 動作 |
| --- | --- | --- |
| `.github/workflows/ci.yml` | PR、push `master` | backend / frontend 檢查與建置 |
| `.github/workflows/deploy.yml` | `CI` 成功後自動觸發、手動 `workflow_dispatch` | SSH 進主機呼叫 deploy-manager，部署 production |

部署由 **deploy-manager** 統一管理：workflow 只 SSH 進主機跑 `deploy-router.sh <project>`，router 會 `git pull` → 寫入 `.env` → 執行本專案的 `scripts/deploy.sh production --auto-secrets --fail-on-weak`（參數由 deploy-manager `configs/music.json` 的 `deploy_args` 控制）。

> 同時傳入 `--auto-secrets` 與 `--fail-on-weak` 時，**後者生效**（旗標依序解析，`--fail-on-weak` 覆寫在後）。亦即 CI 部署為「偵測到弱密鑰即中止」的 gate，不會自動輪替 production 密鑰。

### 主機端準備

1. 在 `repo_path` 先 `git clone` 本專案。
2. 建立 `docker/envs/.env.production`（或讓 GitHub `ENV_PROD` secret 寫入）：
   ```bash
   cp docker/envs/.env.production.example docker/envs/.env.production
   ```
   填入**強密鑰**與真實 LINE 憑證——`--fail-on-weak` 會擋下任何 `changeme` / `your_*_here` 殘留。
3. 在 deploy-manager `configs/music.json` 設定：
   ```json
   {
     "name": "music",
     "repo_path": "/home/<user>/project/music",
     "branch": "master",
     "deploy_args": ["production", "--auto-secrets", "--fail-on-weak"]
   }
   ```

### GitHub Repo 設定

**Variables**

| 名稱 | 必填 | 內容 |
| --- | :---: | --- |
| `PROJECT_NAME` | ✅ | `music`（對應 `deploy-manager/configs/music.json`） |
| `DEPLOY_MANAGER_ROOT` | ❌ | 主機上的 deploy-manager 路徑，未設定 = `$HOME/deploy-manager` |
| `PROJECTS_ROOT` | ❌ | 被部署專案根目錄白名單，未設定 = `$HOME/project` |

**Secrets**

| 名稱 | 必填 | 內容 |
| --- | :---: | --- |
| `SSH_HOST` | ✅ | 部署主機 IP / Hostname |
| `SSH_USER` | ✅ | SSH 帳號 |
| `SSH_PRIVATE_KEY` | ✅ | SSH 私鑰 |
| `SSH_PORT` | ❌ | 非 22 才填 |
| `ENV_PROD` | ❌ | `docker/envs/.env.production` 完整內容。設定 → 部署時覆寫主機 `.env`；未設定 → 保留主機現有 `.env` |

> 建議走 `ENV_PROD` secret 路線：把 `.env.production` 視為 GitHub 唯一真實來源，主機端不保留正式密鑰。

## 技術棧

- **後端**: CodeIgniter 4 + MariaDB
- **前端**: Vue.js 3 + Composition API + Vite
- **容器化**: Docker + Docker Compose
- **API**: RESTful

## 功能特性

- ✅ YouTube 影片儲存與管理
- ✅ 播放清單建立與組織
- ✅ 自動順序播放
- ✅ 拖曳排序
- ✅ 搜尋與篩選
- ✅ 響應式設計

## 公開展示頁（/showcase）

提供一個對外公開的圖片頁，供 NPM 代理或直接分享：

| 路徑 | 說明 |
| --- | --- |
| `GET /showcase` | 圖片展示頁（純白底，圖片本身不帶陰影或圓角） |
| `GET /showcase/image` | 目前設定的圖片原檔（與頁面共用同一組檢查） |
| `GET/PUT /api/public-page/settings` | 讀寫開關與 IP 白名單（需登入） |
| `POST /api/public-page/image` | 上傳展示圖片，multipart 欄位 `image`（需登入） |
| `DELETE /api/public-page/image` | 還原為內建預設圖片（需登入） |

- 設定入口：登入後點導覽列的「展示頁」（`/showcase-settings`）。
- 可切換開關；關閉時上述兩個公開路徑都回 `404`。
- 圖片可直接在設定頁更換：支援 PNG / JPEG / WebP、單檔 10MB 以內。
  上傳檔存於 `writable/uploads/showcase/`（production 由 `backend/writable` volume 保存，
  重新部署不會消失），資料庫只記錄檔名；未上傳時使用內建預設圖。
- 來源 IP 白名單支援 IPv4 / IPv6 與 CIDR，每行一筆；留空表示不限來源。
  不在白名單的請求回 `403`。
- IP 判斷使用 `X-Forwarded-For` 的真實訪客 IP（CI4 的 `proxyIPs` 已信任內網代理，
  取標頭中最左側的值）。NPM 需保留/轉發此標頭；若前面還有 Cloudflare，
  Cloudflare 預設會帶入訪客 IP。
  > ⚠️ 若最前面沒有 Cloudflare 之類會覆寫此標頭的服務，訪客可自行偽造
  > `X-Forwarded-For` 繞過白名單。此白名單適合擋掉一般掃描與誤觸，不是強認證。
- 圖片檔案：預設 `backend/resources/showcase/261023_v1.png`（隨 backend image 一起部署），
  可在設定頁上傳替換；上傳容量上限由 PHP（`upload_max_filesize = 12M`）與
  nginx（`client_max_body_size 12m`）共同決定，程式端再擋 10MB。
- **NPM 設定**：把 `/showcase` 與 `/showcase/image` 代理到本專案的 `APP_PORT`
  （或整個網域代理），路徑需保留，不要改寫成 `/`。

> 首次部署會由 migration 建立 `public_page_settings`，預設為**開啟、不限來源**。
> 若只想讓特定 IP 瀏覽，請先到設定頁填入白名單。

## Portal 單一登入（SSO）

已用 LINE 登入的帳號可以把 Portal 帳號綁定到本站，之後可從 Portal 直接登入。
Portal 是身分提供者，以 Ed25519 私鑰簽發 60 秒的一次性 ticket（JWS，`alg=EdDSA`）；
本站只持有公鑰，且只接受**明確綁定過**的 Portal 帳號，不自動建立帳號、不依名稱比對。
協定定義見 Portal 的 `skills/portal-sso/SKILL.md`。

### 設定（env）

| 變數 | 說明 |
| --- | --- |
| `SSO_PUBLIC_KEY` | Portal 公鑰。**建議貼「PEM 本體的 base64」單行**（無空白，不會觸發 `.env` 解析問題）；也接受單行 PEM（換行寫成 `\n`）。必須是 Ed25519 SPKI（DER 44 bytes）。**留空＝停用** |
| `SSO_ISSUER` | 與 Portal 的 issuer 完全相同 |
| `SSO_AUDIENCE` | 預設 `music`，需與 Portal「SSO 管理」設定的 audience 相同 |
| `SSO_PORTAL_URL` | 導向 Portal 的網址；留空沿用 `SSO_ISSUER` |

公鑰轉成建議格式：

```bash
grep -v -- '-----' sso_ed25519.pub.pem | tr -d '\n'; echo
```

`scripts/deploy.sh` 同步 `docker/.env` 到 `backend/.env` 時，會自動為 `SSO_PUBLIC_KEY`
加上單引號，避免本機 CI4 DotEnv 因值含空白而啟動失敗。

公鑰有值但格式錯誤（或缺少 `SSO_ISSUER`）時，SSO 會停用並寫 error log，LINE 登入不受影響。
停用時 `GET /api/auth/sso/config` 回 `enabled: false`，網站行為與未導入 SSO 前相同。
上線時記得一併更換 `JWT_SECRET_KEY`（≥ 32 字元），所有人需重新登入。

### API

所有回應格式為 `{ success, message, data }`，錯誤另帶 `code`，並附 `Cache-Control: no-store`。
業務錯誤**不使用 401**（401 只保留給 `auth` filter 的未登入）。

| Method | Path | 驗證 | 說明 |
| --- | --- | --- | --- |
| GET | `/api/auth/sso/config` | 無 | `{ enabled, login_url }` |
| POST | `/api/auth/sso/exchange` | 無 | `{ ticket }`：登入並設定與 LINE 登入相同的 cookie，回傳 `{ user }` |
| GET | `/api/auth/sso/link` | 登入 | `{ linked, portal_name, linked_at, last_login_at }` |
| POST | `/api/auth/sso/link/start` | 登入 | `{ login_url, link_token }`（link token 10 分鐘） |
| POST | `/api/auth/sso/link` | 登入 | `{ ticket, link_token }`：建立綁定 |
| DELETE | `/api/auth/sso/link` | 登入 | 解除綁定（沒有綁定也回成功） |

錯誤碼：`sso_disabled` 503、`invalid_request` 400、`invalid_ticket` 400、`ticket_used` 409、
`not_linked` 403、`account_disabled` 403、`invalid_link_token` 403、
`portal_already_linked` 409、`user_already_linked` 409。

### 驗證流程

1. 驗 ticket：`alg=EdDSA` → 公鑰驗章 → `iss`／`aud`／`exp`／`nbf`／`iat`（容忍 5 秒）
   → `sub`／`jti` → 拒絕任何非空 `typ`（Portal 用同一把金鑰簽 agent 票券）。
2. 通過後才以 `INSERT IGNORE` 消耗 `jti`；重放回 `ticket_used`。
3. 綁定時先驗 link token（HS256、type `sso_link`、`sub` 必須是目前登入者），再驗並消耗 ticket。
4. 綁定衝突由 DB UNIQUE 判定（併發安全）；同一組重複綁定視為成功。
5. 軟刪除或非 `active` 的使用者不可用 SSO 登入（恢復仍走 LINE）。

### 測試

```bash
# 後端單元測試（於 backend/，需先 composer install）
cd backend && vendor/bin/phpunit

# HTTP／migration 整合測試（拋棄式 docker，需 Docker）
cd backend && tests/integration/run.sh
```

整合測試只會建立／刪除 `music-sso-test-*` 容器與網路，使用 `mariadb:10.6`，
不會動到既有容器或正式資料。

### 停用與回滾

清空 `SSO_PUBLIC_KEY` 並重啟 backend 即停用 SSO；既有綁定資料與新資料表可保留。
`user_sso_identities`、`sso_consumed_tickets` 可安全留在資料庫。

## 開發指南

詳見 `/specs/002-playlist-database/` 中的規劃文件：
- `spec.md` - 功能規格書
- `plan.md` - 技術實作計畫
- `tasks.md` - 實作任務列表
- `data-model.md` - 資料庫設計
