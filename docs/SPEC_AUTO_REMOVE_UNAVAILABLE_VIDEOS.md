# SPEC：失效 YouTube 影片自動移除與紀錄

## 1. 目標

播放清單播到壞掉的 YouTube 影片（已刪除、私人、禁止嵌入）時，系統自動把它從清單與影片庫移除、繼續播下一首，並留下可查詢的紀錄。

## 2. 現況

- `FloatingPlayer.vue` 沒有處理 `onError`，播到失效影片會停在錯誤畫面。
- `videos` 是影片庫（軟刪除），`playlist_items.video_id` 參照 `videos.id`。系統清單「所有影片」由 `videos` 組成，所以只刪 `playlist_items` 不夠。
- `GET /api/playlists/:id` 的 `items[]` 是 `playlist_items` join `videos`，`v.*` 會覆蓋同名欄位：`item.id` = `videos.id`、`item.video_id` = **YouTube ID**、`item.playlist_item_id` = `playlist_items.id`。
- `playlist_items` 有唯一鍵 `(playlist_id, position)`。

## 3. 偵測規則（兩個訊號都成立才移除）

前端播放器報錯後回報後端，後端再用 YouTube oEmbed 複查。這樣斷線、限流、地區限制都不會誤刪。

**訊號 A：IFrame Player `onError` 代碼**

| 代碼 | 意義 | 前端行為 |
| --- | --- | --- |
| 2 / 100 / 101 / 150 | ID 無效／不存在或私人／禁止嵌入 | 回報後端複查 |
| 5、153、其他 | 播放器或 referrer 設定問題 | 不回報、不移除，只跳下一首 |

**訊號 B：後端 oEmbed HTTP 狀態**

| 狀態 | `status` | `reason` | 移除 |
| --- | --- | --- | --- |
| 400 / 404 | `unavailable` | `not_found` | 是 |
| 401 | `unavailable` | `embed_restricted`（私人或禁止嵌入） | 是 |
| 403 | `unavailable` | `private` | 是 |
| 200 | `available` | null | 否（可能是地區限制） |
| 429、5xx、逾時、連線失敗、其他 | `unknown` | null | 否 |

## 4. 後端（只動 `backend/`）

### 4.1 Migration `2026_12_21_000001_CreateRemovedVideoLogsTable`

`removed_video_logs`（InnoDB / utf8mb4）：

| 欄位 | 型別 |
| --- | --- |
| `id` | INT UNSIGNED PK AI |
| `user_id` | INT(11) UNSIGNED NOT NULL，FK `users.id` ON DELETE CASCADE |
| `video_id` | VARCHAR(50) NOT NULL（YouTube ID） |
| `title` | VARCHAR(255) NOT NULL |
| `youtube_url` | VARCHAR(500) NOT NULL |
| `thumbnail_url` | VARCHAR(500) NULL |
| `channel_name` | VARCHAR(255) NULL |
| `reason` | VARCHAR(30) NOT NULL |
| `player_error_code` | SMALLINT NOT NULL |
| `http_status` | SMALLINT NOT NULL |
| `playlists` | TEXT NOT NULL，JSON `[{"id":1,"name":"..."}]`，不在任何清單時為 `[]` |
| `created_at` | DATETIME NOT NULL |

索引：`(user_id, created_at)`。`down()` 刪表。

### 4.2 `POST /api/videos/report-unavailable`（auth filter）

Request：`{ "video_id": "<YouTube ID>", "error_code": 100 }`

- 未登入 401；`video_id` 非字串、空白或超過 50 字，或 `error_code` 不在 `2,100,101,150` → 422。
- 在目前使用者未刪除的 `videos` 找不到 → 200，`status: "not_in_library"`，且**不呼叫** oEmbed。
- 其餘呼叫 oEmbed（timeout 5 秒、query 必須正確編碼、不拋 HTTP 例外），依 §3 判定。

Response（`api_success` envelope）的 `data`，四種 `status` 都是同一結構：

```json
{
  "status": "unavailable | available | unknown | not_in_library",
  "removed": true,
  "video_id": "xxxxxxxxxxx",
  "title": "影片標題",
  "reason": "not_found | embed_restricted | private",
  "playlists": [{ "id": 1, "name": "我的清單" }]
}
```

`removed` 只在 `unavailable` 為 true；否則 `reason` 為 null、`playlists` 為 `[]`。`not_in_library` 的 `title` 為 null。

**移除流程**（單一 DB transaction，oEmbed 呼叫放在 transaction 外）：

1. `SELECT ... FOR UPDATE` 重新鎖定該 `videos` 列；已被別的請求移除就回 `not_in_library`，不重複寫紀錄。
2. 找出該使用者所有含此影片的播放清單。
3. 刪除這些 `playlist_items`，將後續 `position` 遞補。遞補的 UPDATE 必須 `ORDER BY position ASC`，避免撞唯一鍵。
4. 更新各清單的 `item_count`。
5. 寫入 `removed_video_logs`（內容取自 DB 快照，不採用前端傳來的標題）。
6. 軟刪除 `videos` 列（與現有手動刪除一致）。

任何一步失敗就全部 rollback 並回 500，錯誤細節只寫 log，不回傳給前端。

### 4.3 `GET /api/removed-videos?page=1&per_page=20`（auth filter）

只回傳目前使用者的紀錄，依 `created_at DESC, id DESC`，`per_page` 限 1–100、`page` 最小 1。使用 `api_paginated`；`playlists` 要解碼成陣列，`id`、`player_error_code`、`http_status` 為整數。

### 4.4 結構

- oEmbed 檢查與狀態判定放 `App\Libraries\YouTubeAvailability`，其中「HTTP 狀態 → 結果」是不碰網路的純函式。
- Model：`RemovedVideoLogModel`。Controller 可新增 `Api\RemovedVideoController`。
- 注意 `tasks/todo.md` 記載的坑：使用 `ResponseTrait` 的 controller 不可自訂 `format()` 方法。

## 5. 前端（只動 `frontend/`）

### 5.1 API service

`videoService.reportUnavailable(videoId, errorCode)`、`removedVideoService.getLogs(page, perPage)`。

### 5.2 `globalPlayerStore.removeFromQueue(videoId)`

- 從 `currentPlaylist.items` 移除所有符合 `video_id` 的項目。必須**建立新陣列**，不可 `splice`，因為該陣列與 `PlaylistDetail` 共用參照。
- `currentIndex`、`playHistory`、`playForward`、`shuffleBag` 都要重新對應：丟掉被移除的索引，較大的索引前移。
- 移除的是目前這首：順序模式播原本的下一首（原為最後一首則回第一首）；隨機模式依既有的前進／隨機池規則選下一首；被移除的那首不進歷史。
- 移除的不是目前這首：播放不中斷。
- 清單變空，或播放的是該單一影片：`clear()`。

### 5.3 `FloatingPlayer.vue` 的 `onError`

1. 記下出錯當下的影片；同一 `video_id` 處理中不重複回報。
2. 可回報的代碼 → 呼叫 API。
   - `removed: true` → `removeFromQueue`、同步各 store、toast：`「標題」已失效，已自動移除並留下紀錄`。
   - `not_in_library` → 只 `removeFromQueue`，不說已留下紀錄。
   - `available` / `unknown` / 請求失敗 → 不移除，toast 告知無法播放、已略過。
3. 不移除時，若使用者仍停在該影片且清單超過一首就跳下一首（`loopMode` 為 `single` 也一樣）。等待期間使用者已切歌，則不可再動目前播放。
4. **防無限跳歌**：連續失敗且未移除的次數達到清單長度就暫停並提示；成功進入 PLAYING 時歸零。單一影片失敗則暫停。

### 5.4 畫面同步

移除後不需重新整理：`videoStore.videos` / `allVideos`、`PlaylistDetail` 的項目與數量、`PlaylistManager` 的數量都要更新。同步依 `video_id` 執行且可重複執行，數量不可重複扣。

### 5.5 移除紀錄頁 `/removed-videos`（`requireAuth`）

- 每筆顯示：縮圖（載入失敗要有替代圖示）、標題、頻道、原因、原本所在清單、移除時間、YouTube 連結（`target="_blank" rel="noopener noreferrer"`）。
- 原因文字：`not_found` → 影片不存在或已刪除；`embed_restricted` → 私人影片或禁止嵌入；`private` → 私人影片。
- 分頁、載入中、空狀態、錯誤與重試狀態齊全。
- 入口放在「影片庫」與「播放清單」頁首，不加進主導覽列（手機版已擁擠）。
- 沿用 `design-tokens.css`、`BaseButton` 與 heroicons；手機寬度 375px 不可橫向溢出。

## 6. 素材

不需要新圖片，heroicons 已足夠，因此不開 asset 子 session。

## 7. 不在範圍

- 定時或背景掃描整個影片庫（本次只在播放時偵測）。
- 從紀錄一鍵還原。
- 首頁貼網址播放、訪客歷史、瀏覽器擴充功能、舊的 `video_library` 表。

## 8. 驗收條件

1. 清單中的失效影片播放時：自動移除、播下一首、紀錄頁多一筆。
2. 同一影片在多個清單：全部移除，`position` 連續、`item_count` 正確，只有一筆紀錄且列出所有清單。
3. oEmbed 回 200、429、5xx 或逾時：資料完全不變。
4. 使用者 A 的回報不影響使用者 B 的同一影片，也看不到 B 的紀錄。
5. 重複或並行回報只產生一筆紀錄。
6. 整份清單都無法播放但未確認失效時，會停下而不是無限跳歌。
7. Migration up / down、`php -l`、ESLint、Vitest、Vite build 全數通過。
