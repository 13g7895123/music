# SPEC：修正影片重新加入、手動移除、公開除錯端點

## 問題與根因

| # | 現象（已重現或讀碼確認） | 根因 |
| --- | --- | --- |
| 1 | 刪除過的影片再加入會 500：`Duplicate entry ... unique_user_video` | `videos` 是軟刪除，但唯一鍵 `(user_id, video_id)` 仍包含已刪除列；重複檢查卻看不到已刪除列 |
| 2 | 播放清單的手動「移除影片」一律 404 | 前端傳 YouTube ID，API 要的是 `playlist_items.id` |
| 3 | `/api/debug/line-login/*`、`/api/auth/line/logs/*` 不用登入即可讀取登入紀錄與使用者名稱 | 路由沒有 filter，controller 也沒檢查環境 |

## A. 後端（只動 `backend/`）

### A1. 重新加入影片時還原已刪除列

- 在 `VideoModel` 新增共用方法，供 `VideoController::create()` 與 `ExtensionController::addVideo()` 使用：
  - 同一使用者有未刪除的同 `video_id` → 維持 409 與既有回應格式。
  - 有已軟刪除的列 → 還原同一列（`id` 不變）：`deleted_at = NULL`、以這次送來的資料更新、`created_at` 設為現在（列表依此排序，視為新加入）。未送來的欄位保留原值。
  - 都沒有 → 照常新增。
- 成功還原一律回 201，回應結構與新增相同，前端與擴充功能不需要改。
- 並行加入同一影片不可 500：唯一鍵衝突要轉成既有的 409。
- 任何情況都不可碰到其他使用者的資料；不可由請求內容指定 `id`、`user_id`、`deleted_at`。
- 不改唯一鍵、不新增 migration。`removed_video_logs` 的歷史紀錄保留。

### A2. `Playlists::removeItem()`

- API 契約不變：`DELETE /api/playlists/{playlistId}/items/{playlist_items.id}`。
- 刪除、遞補、更新 `item_count` 包成單一 transaction，先 `FOR UPDATE` 鎖定播放清單列，再重新讀取項目的 `position`。
- 遞補 UPDATE 必須 `ORDER BY position ASC`，避免撞 `(playlist_id, position)` 唯一鍵。
- 失敗時全部 rollback 並回 500，不洩漏 SQL 細節。既有的 401 / 400 / 404 / 200 回應不變。

### A3. 關閉公開除錯端點

- 新增 filter（例如 `devonly`），套用到 `debug/line-login` 與 `auth/line/logs` 兩個群組的全部路由。
- `ENVIRONMENT` 不是 `development` 或 `testing` 時一律回 404，內容不透露端點存在。未設定環境時必須視為 production（預設關閉）。
- development 行為不變。`/api/auth/line/login` 與 `/api/auth/line/callback` 不可受影響。
- 不可只加登入檢查：系統沒有管理員角色，任何 LINE 使用者都能登入。

## B. 前端（只動 `frontend/`）

- `PlaylistDetail.vue` 手動移除改傳 `item.playlist_item_id`。`item.id` 是 `videos.id`，不可使用。
- `playlistStore.removeItemFromPlaylist` 的本地過濾改用 `playlist_item_id`；ID 可能是字串或數字，一律以 `String()` 比對；`playlistItems` 可能不是陣列，要防護。
- 移除成功後項目與數量即時更新，且只扣一次。目前頁面有 watcher 會跟著 `playlistItems` 更新，不可再重複 `splice` 或重複扣數。
- 正在播放同一份清單時，播放佇列要同步：用既有的 `globalPlayerStore.removeFromQueue(video_id)`。移除別首不可中斷播放；移除目前這首就接著播下一首；播放其他清單或「所有影片」時不可影響佇列。
- API 失敗時畫面與佇列完全不變，並顯示錯誤。
- 等待 API 期間不可重複送出。

## C. 不在範圍

- 通知 API 的權限、舊的 `video_library` 表、管理員角色。
- 前端 `/line-logs` 頁：它呼叫的 `/api/line-logs` 本來就不存在，頁面原本就無法使用。

## D. 驗收條件

1. 手動刪除或自動移除過的影片，可從網站與擴充功能 API 重新加入，回 201、`id` 不變、出現在列表最前面；未刪除的影片仍回 409。
2. 使用者 A 的還原不影響使用者 B；8 個並行加入只有 1 個 201，其餘 409，沒有 500。
3. 手動移除清單的第一首、中間、最後一首都成功，`position` 連續、`item_count` 正確。
4. production 下兩組除錯端點全部回 404，LINE 登入路由不受影響；development 下照常可用。
5. 既有的失效影片自動移除功能不退步，`php -l`、ESLint、Vitest、build 全部通過。
