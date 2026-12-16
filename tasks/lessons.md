# Lessons

## 2026-10-22 PHP 升版只做 CLI 驗證，漏掉 HTTP 回應被 Deprecated 汙染

- 類別：missing verification
- 失敗模式：PHP 8.1 → 8.4 升版後只跑了 `php -v`、`php -l`、`composer validate`，判定完成；實際上 `app/Config/Boot/production.php` 使用 `E_STRICT`（PHP 8.4 起 deprecated），且該檔開啟 `display_errors=1`，每個 HTTP 回應前都會多一段 Deprecated HTML。
- 偵測訊號：在容器內用 `php -S` 打 `/api/*`，回應 body 出現 `<b>Deprecated</b>`。
- 預防規則：升級 PHP 或框架時，驗證必須包含「升級前 vs 升級後」的 HTTP 回應比對（至少 health、需認證路由、CORS preflight、一條 DB CRUD 流程），不能只做 CLI 檢查。
- Tripwire：`grep -rn "E_STRICT" backend/app backend/public`；HTTP 回應 body `grep -q Deprecated` 應為空。

## 2026-12-16 自簽 JWT 沒有時鐘容忍，造成偶發驗證失敗

- 類別：incorrect assumption（假設系統時鐘只會前進）
- 失敗模式：`nbf`＝簽發當下且 leeway 為 0；時鐘倒退（此 WSL 約每 32 秒退 1.9 秒）時，剛簽的 token 被判為尚未生效。mock 模式會退回 `MOCK_USER_ID`，使錯誤延後到別的步驟才出現。
- 偵測訊號：整合測試偶發失敗、重跑又通過；log 出現 `Cannot handle token with nbf prior to`。
- 預防規則：驗證帶時間的憑證一律設小幅 leeway；測試偶發失敗要查根因，不可只重跑。
- Tripwire：`tests/Unit/JwtHelperTest.php`；驗證登入流程用 `AUTH_MODE=line`，不要只用 mock。
