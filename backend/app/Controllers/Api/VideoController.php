<?php

namespace App\Controllers\Api;

use CodeIgniter\RESTful\ResourceController;
use CodeIgniter\API\ResponseTrait;
use CodeIgniter\HTTP\Exceptions\HTTPException;
use App\Libraries\YouTubeAvailability;
use App\Models\VideoModel;

class VideoController extends ResourceController
{
    use ResponseTrait;

    protected $modelName = VideoModel::class;
    protected $format    = 'json';
    protected $helpers   = ['response'];

    public function __construct()
    {
        helper('response');
    }

    /**
     * GET /api/videos
     * 取得使用者的影片列表 (分頁)
     */
    public function index()
    {
        try {
            $userId = $this->request->userId ?? null;

            if (!$userId) {
                return $this->fail('未登入', 401);
            }

            $page = (int)($this->request->getVar('page') ?? 1);
            $perPage = (int)($this->request->getVar('per_page') ?? 20);

            // 計算該使用者的影片總數
            $total = $this->model->where('user_id', $userId)->countAllResults(false);
            $videos = $this->model
                ->where('user_id', $userId)
                ->orderBy('created_at', 'DESC')
                ->paginate($perPage, 'default', $page);

            return $this->respond(api_paginated($videos, $page, $perPage, $total), 200);
        } catch (\Exception $e) {
            return $this->fail($e->getMessage(), 500);
        }
    }

    /**
     * GET /api/videos/search
     * 搜尋使用者的影片
     */
    public function search()
    {
        try {
            $userId = $this->request->userId ?? null;

            if (!$userId) {
                return $this->fail('未登入', 401);
            }

            $query = $this->request->getVar('q') ?? '';

            if (strlen($query) < 2) {
                return $this->fail('搜尋詞至少 2 個字元', 400);
            }

            $videos = $this->model->search($query, $userId);

            return $this->respond(api_success($videos, '搜尋成功'), 200);
        } catch (\Exception $e) {
            return $this->fail($e->getMessage(), 500);
        }
    }

    /**
     * GET /api/videos/:id
     * 取得單一影片詳情
     */
    public function show($id = null)
    {
        try {
            $userId = $this->request->userId ?? null;

            if (!$userId) {
                return $this->fail('未登入', 401);
            }

            $video = $this->model
                ->where('id', $id)
                ->where('user_id', $userId)
                ->first();

            if (!$video) {
                return $this->failNotFound('影片不存在或無權限存取');
            }

            return $this->respond(api_success($video, '取得成功'), 200);
        } catch (\Exception $e) {
            return $this->fail($e->getMessage(), 500);
        }
    }

    /**
     * POST /api/videos
     * 建立新影片
     */
    public function create()
    {
        try {
            $userId = $this->request->userId ?? null;

            if (!$userId) {
                return $this->fail('未登入', 401);
            }

            $data = $this->request->getJSON(true);

            // 驗證必填欄位
            if (empty($data['video_id']) || empty($data['title']) || empty($data['youtube_url'])) {
                return $this->fail('缺少必填欄位: video_id, title, youtube_url', 422);
            }

            // 只保留允許的影片欄位；user_id 一律由登入者決定，不採用請求內容的 id / user_id / deleted_at
            $allowedFields = [
                'video_id',
                'title',
                'description',
                'duration',
                'thumbnail_url',
                'youtube_url',
                'channel_id',
                'channel_name',
                'published_at',
            ];
            $payload = [];
            foreach ($allowedFields as $field) {
                if (is_array($data) && array_key_exists($field, $data)) {
                    $payload[$field] = $data[$field];
                }
            }

            $result = $this->model->addOrRestore((int) $userId, $payload);

            if ($result['status'] === 'exists') {
                return $this->fail('該 YouTube 影片已存在於您的影片庫', 409);
            }

            $video = $result['video'];

            return $this->respondCreated(api_success($video, '建立成功'), 201);
        } catch (\Exception $e) {
            return $this->fail($e->getMessage(), 500);
        }
    }

    /**
     * PUT /api/videos/:id
     * 更新影片
     */
    public function update($id = null)
    {
        try {
            $userId = $this->request->userId ?? null;

            if (!$userId) {
                return $this->fail('未登入', 401);
            }

            $video = $this->model
                ->where('id', $id)
                ->where('user_id', $userId)
                ->first();

            if (!$video) {
                return $this->failNotFound('影片不存在或無權限修改');
            }

            $data = $this->request->getJSON(true);

            // 防止修改 user_id
            unset($data['user_id']);

            if (!$this->model->update($id, $data)) {
                return $this->fail('更新失敗: ' . implode(', ', $this->model->errors()), 400);
            }

            $updated = $this->model->find($id);

            return $this->respond(api_success($updated, '更新成功'), 200);
        } catch (\Exception $e) {
            return $this->fail($e->getMessage(), 500);
        }
    }

    /**
     * DELETE /api/videos/:id
     * 刪除影片
     */
    public function delete($id = null)
    {
        try {
            $userId = $this->request->userId ?? null;

            if (!$userId) {
                return $this->fail('未登入', 401);
            }

            $video = $this->model
                ->where('id', $id)
                ->where('user_id', $userId)
                ->first();

            if (!$video) {
                return $this->failNotFound('影片不存在或無權限刪除');
            }

            $this->model->delete($id);

            return $this->respond(api_success(null, '刪除成功'), 200);
        } catch (\Exception $e) {
            return $this->fail($e->getMessage(), 500);
        }
    }

    /**
     * POST /api/videos/report-unavailable
     * 播放器回報失效影片，後端以 oEmbed 複查後自動移除並寫入紀錄
     */
    public function reportUnavailable()
    {
        $userId = $this->request->userId ?? null;

        if (!$userId) {
            return $this->fail('未登入', 401);
        }

        try {
            $payload = $this->request->getJSON(true);
        } catch (HTTPException) {
            return $this->fail('請求格式錯誤，需為 JSON 物件', 400);
        }

        if (!is_array($payload)) {
            return $this->fail('請求格式錯誤，需為 JSON 物件', 400);
        }

        $videoId = $payload['video_id'] ?? null;
        if (!is_string($videoId)) {
            return $this->fail('video_id 需為字串', 422);
        }

        $videoId = trim($videoId);
        if ($videoId === '' || mb_strlen($videoId) > 50) {
            return $this->fail('video_id 不可空白且最多 50 字', 422);
        }

        $errorCode = $payload['error_code'] ?? null;
        if (is_string($errorCode) && preg_match('/^\d+$/', $errorCode)) {
            $errorCode = (int) $errorCode;
        }
        if (!is_int($errorCode) || !in_array($errorCode, [2, 100, 101, 150], true)) {
            return $this->fail('error_code 不正確', 422);
        }

        $db = db_connect();

        // 在目前使用者未刪除的影片庫尋找；不在影片庫就不呼叫 oEmbed
        $video = $db->table('videos')
            ->where('user_id', $userId)
            ->where('video_id', $videoId)
            ->where('deleted_at', null)
            ->get()
            ->getRowArray();

        if (!$video) {
            return $this->respond(api_success([
                'status' => 'not_in_library',
                'removed' => false,
                'video_id' => $videoId,
                'title' => null,
                'reason' => null,
                'playlists' => [],
            ]), 200);
        }

        // oEmbed 呼叫放在 transaction 外
        $availability = YouTubeAvailability::check($videoId);

        if ($availability['status'] !== 'unavailable') {
            return $this->respond(api_success([
                'status' => $availability['status'],
                'removed' => false,
                'video_id' => $video['video_id'],
                'title' => $video['title'],
                'reason' => null,
                'playlists' => [],
            ]), 200);
        }

        $reason = $availability['reason'];
        $httpStatus = (int) $availability['http_status'];

        $db->transBegin();

        try {
            // 讓同一使用者的移除流程互斥，必須在交易內第一個一般 SELECT 建立快照前取得鎖
            $userLocked = $db->query(
                'SELECT `id` FROM `users` WHERE `id` = ? FOR UPDATE',
                [$userId]
            )->getRowArray();

            if (!$userLocked) {
                throw new \RuntimeException('找不到使用者');
            }

            // 1. 重新鎖定 videos 列；已被其他請求移除就不重複寫紀錄
            $locked = $db->query(
                'SELECT * FROM `videos` WHERE `id` = ? AND `user_id` = ? AND `deleted_at` IS NULL FOR UPDATE',
                [$video['id'], $userId]
            )->getRowArray();

            if (!$locked) {
                $db->transRollback();

                return $this->respond(api_success([
                    'status' => 'not_in_library',
                    'removed' => false,
                    'video_id' => $videoId,
                    'title' => null,
                    'reason' => null,
                    'playlists' => [],
                ]), 200);
            }

            // 2. 找出該使用者所有含此影片的播放清單（鎖定讀取，避免讀到舊快照）
            $playlistRows = $db->query(
                'SELECT p.`id`, p.`name`
                   FROM `playlists` p
                   INNER JOIN `playlist_items` pi ON pi.`playlist_id` = p.`id`
                  WHERE p.`user_id` = ? AND p.`deleted_at` IS NULL AND pi.`video_id` = ?
                  ORDER BY p.`id` ASC
                  FOR UPDATE',
                [$userId, $locked['id']]
            )->getResultArray();

            $playlistsById = [];
            foreach ($playlistRows as $row) {
                $playlistId = (int) $row['id'];
                if (!isset($playlistsById[$playlistId])) {
                    $playlistsById[$playlistId] = [
                        'id' => $playlistId,
                        'name' => (string) $row['name'],
                    ];
                }
            }
            $playlists = array_values($playlistsById);
            $playlistRows = $playlists;

            // 3. 刪除 playlist_items 並遞補後續 position；4. 更新各清單 item_count
            foreach ($playlistRows as $playlistRow) {
                $playlistId = (int) $playlistRow['id'];

                $itemRows = $db->query(
                    'SELECT `id`, `position` FROM `playlist_items`
                      WHERE `playlist_id` = ? AND `video_id` = ?
                      ORDER BY `position` DESC
                      FOR UPDATE',
                    [$playlistId, $locked['id']]
                )->getResultArray();

                foreach ($itemRows as $itemRow) {
                    $removedPosition = (int) $itemRow['position'];

                    $db->query(
                        'DELETE FROM `playlist_items` WHERE `id` = ?',
                        [$itemRow['id']]
                    );

                    $db->query(
                        'UPDATE `playlist_items`
                            SET `position` = `position` - 1
                          WHERE `playlist_id` = ? AND `position` > ?
                          ORDER BY `position` ASC',
                        [$playlistId, $removedPosition]
                    );
                }

                $countRows = $db->query(
                    'SELECT `id` FROM `playlist_items` WHERE `playlist_id` = ? FOR UPDATE',
                    [$playlistId]
                )->getResultArray();

                $db->table('playlists')
                    ->where('id', $playlistId)
                    ->update(['item_count' => count($countRows)]);
            }

            // 5. 寫入移除紀錄（內容取自 DB 快照，不採用前端傳來的標題）
            $inserted = $db->table('removed_video_logs')->insert([
                'user_id' => $userId,
                'video_id' => $locked['video_id'],
                'title' => $locked['title'],
                'youtube_url' => $locked['youtube_url'],
                'thumbnail_url' => $locked['thumbnail_url'],
                'channel_name' => $locked['channel_name'],
                'reason' => $reason,
                'player_error_code' => $errorCode,
                'http_status' => $httpStatus,
                'playlists' => json_encode($playlists, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES),
                'created_at' => date('Y-m-d H:i:s'),
            ]);

            if (!$inserted) {
                throw new \RuntimeException('寫入 removed_video_logs 失敗');
            }

            // 6. 軟刪除 videos 列（與現有手動刪除一致）
            $now = date('Y-m-d H:i:s');
            $db->table('videos')
                ->where('id', $locked['id'])
                ->update([
                    'deleted_at' => $now,
                    'updated_at' => $now,
                ]);

            if ($db->transStatus() === false) {
                throw new \RuntimeException('transaction status failed');
            }

            $db->transCommit();

            return $this->respond(api_success([
                'status' => 'unavailable',
                'removed' => true,
                'video_id' => $locked['video_id'],
                'title' => $locked['title'],
                'reason' => $reason,
                'playlists' => $playlists,
            ]), 200);
        } catch (\Throwable $e) {
            $db->transRollback();
            log_message('error', "report-unavailable failed for user={$userId} video={$videoId}: {$e->getMessage()}");

            return $this->fail('處理失效影片時發生錯誤', 500);
        }
    }

    /**
     * POST /api/videos/check
     * 檢查影片是否存在於使用者的影片庫
     */
    public function check()
    {
        try {
            $userId = $this->request->userId ?? null;

            if (!$userId) {
                return $this->fail('未登入', 401);
            }

            $videoId = $this->request->getVar('video_id');

            if (!$videoId) {
                return $this->fail('缺少 video_id 參數', 400);
            }

            $video = $this->model->findByYoutubeId($videoId, $userId);
            $exists = $video !== null;

            return $this->respond(api_success([
                'exists' => $exists,
                'video' => $video
            ], '檢查完成'), 200);
        } catch (\Exception $e) {
            return $this->fail($e->getMessage(), 500);
        }
    }
}
