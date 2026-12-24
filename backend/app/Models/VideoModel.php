<?php

namespace App\Models;

use CodeIgniter\Model;

class VideoModel extends Model
{
    /** 擴充功能 API 一次最多回傳的影片數 */
    public const EXTENSION_MAX_VIDEOS = 2000;

    protected $table      = 'videos';
    protected $primaryKey = 'id';

    protected $useAutoIncrement = true;

    protected $returnType       = \App\Entities\Video::class;
    protected $useSoftDeletes   = true;

    protected $allowedFields = [
        'user_id',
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

    protected $useTimestamps = true;
    protected $createdField  = 'created_at';
    protected $updatedField  = 'updated_at';
    protected $deletedField  = 'deleted_at';

    protected $validationRules    = [];
    protected $validationMessages = [];
    protected $skipValidation     = false;

    /**
     * 新增使用者的影片；若同一使用者已有同一部影片的軟刪除列，則還原該列（id 不變）
     *
     * 回傳 status：
     * - created：新增成功
     * - restored：還原成功
     * - exists：該使用者已有未刪除的同一部影片
     *
     * @param int   $userId        影片擁有者（一律由此設定，不接受請求內容指定）
     * @param array $data          要寫入的欄位；只採用 allowedFields 內的白名單欄位
     * @param array $insertDefaults 僅在新增時補上的預設值（還原時不覆蓋未送來的欄位）
     *
     * @return array{status: string, video: mixed}
     */
    public function addOrRestore(int $userId, array $data, array $insertDefaults = []): array
    {
        $videoId = $data['video_id'] ?? null;
        if (!is_string($videoId) || trim($videoId) === '') {
            throw new \InvalidArgumentException('缺少 video_id');
        }

        // 不接受請求指定 id / user_id / deleted_at；只取 allowedFields 內的資料欄位
        $allowedFields = array_values(array_diff($this->allowedFields, ['user_id', 'video_id']));

        $fields = [];
        foreach ($allowedFields as $field) {
            if (array_key_exists($field, $data)) {
                $fields[$field] = $data[$field];
            }
        }

        $defaults = [];
        foreach ($allowedFields as $field) {
            if (array_key_exists($field, $insertDefaults)) {
                $defaults[$field] = $insertDefaults[$field];
            }
        }

        $db  = $this->db;
        $now = date('Y-m-d H:i:s');

        // 並行請求可能同時新增或還原同一列，最多重試幾次讓失敗的一方改判為 exists
        for ($attempt = 0; $attempt < 3; $attempt++) {
            $query = $db->table('videos')
                ->where('user_id', $userId)
                ->where('video_id', $videoId)
                ->get();

            if ($query === false) {
                throw new \RuntimeException('查詢影片失敗');
            }

            $existing = $query->getRowArray();

            if ($existing !== null && $existing['deleted_at'] === null) {
                return ['status' => 'exists', 'video' => $this->find($existing['id'])];
            }

            if ($existing !== null) {
                $update = $fields;
                $update['deleted_at'] = null;
                $update['created_at'] = $now;
                $update['updated_at'] = $now;

                try {
                    $result = $db->table('videos')
                        ->where('id', $existing['id'])
                        ->where('user_id', $userId)
                        ->where('deleted_at IS NOT NULL', null, false)
                        ->update($update);
                } catch (\Throwable $e) {
                    throw new \RuntimeException('還原影片失敗', 0, $e);
                }

                if ($result === false) {
                    throw new \RuntimeException('還原影片失敗');
                }

                if ($db->affectedRows() === 1) {
                    return ['status' => 'restored', 'video' => $this->find($existing['id'])];
                }

                // 已被其他並行請求還原，重新讀取後改判 exists
                continue;
            }

            $insert = array_merge($defaults, $fields);
            $insert['user_id']    = $userId;
            $insert['video_id']   = $videoId;
            $insert['created_at'] = $now;
            $insert['updated_at'] = $now;
            $insert['deleted_at'] = null;

            try {
                $result = $db->table('videos')->insert($insert);
            } catch (\Throwable $e) {
                if ($this->isDuplicateKeyError($e, $db)) {
                    continue;
                }
                throw new \RuntimeException('建立影片失敗', 0, $e);
            }

            if ($result === false) {
                if ($this->isDuplicateKeyError(null, $db)) {
                    continue;
                }
                throw new \RuntimeException('建立影片失敗');
            }

            $id = (int) $db->insertID();

            return ['status' => 'created', 'video' => $this->find($id)];
        }

        // 重試耗盡：若對方已成功寫入，回報已存在；否則視為失敗
        $query = $db->table('videos')
            ->where('user_id', $userId)
            ->where('video_id', $videoId)
            ->where('deleted_at', null)
            ->get();

        $active = $query === false ? null : $query->getRowArray();

        if ($active !== null) {
            return ['status' => 'exists', 'video' => $this->find($active['id'])];
        }

        throw new \RuntimeException('建立影片失敗');
    }

    /**
     * 判斷是否為唯一鍵衝突（MySQL 1062），相容 DBDebug true / false 兩種環境
     */
    private function isDuplicateKeyError(?\Throwable $e, $db): bool
    {
        if ($e !== null) {
            if ((int) $e->getCode() === 1062) {
                return true;
            }

            if (stripos($e->getMessage(), 'Duplicate entry') !== false) {
                return true;
            }
        }

        $error = $db->error();
        if (is_array($error) && (int) ($error['code'] ?? 0) === 1062) {
            return true;
        }

        return false;
    }

    /**
     * 取得使用者的影片
     */
    public function getUserVideos(int $userId)
    {
        return $this->builder()
                    ->where('user_id', $userId)
                    ->orderBy('created_at', 'DESC')
                    ->get()
                    ->getResult($this->returnType);
    }

    /**
     * 擴充功能用：使用者未刪除的影片（新到舊，最多 EXTENSION_MAX_VIDEOS 首）
     *
     * total 是同條件的實際總數，可能大於回傳列數
     *
     * @return array{total: int, rows: array<int, array<string, mixed>>}
     */
    public function listForExtension(int $userId): array
    {
        $builder = $this->db->table('videos')
            ->select('video_id, title, channel_name, thumbnail_url, duration')
            ->where('user_id', $userId)
            ->where('deleted_at', null);

        $total = $builder->countAllResults(false);
        $rows = $builder->orderBy('created_at', 'DESC')
            ->orderBy('id', 'DESC')
            ->limit(self::EXTENSION_MAX_VIDEOS)
            ->get()
            ->getResultArray();

        return ['total' => (int) $total, 'rows' => $rows];
    }

    /**
     * 根據 YouTube 影片 ID 取得使用者的影片
     */
    public function findByYoutubeId(string $videoId, ?int $userId = null)
    {
        $builder = $this->where('video_id', $videoId);
        
        if ($userId !== null) {
            $builder->where('user_id', $userId);
        }
        
        return $builder->first();
    }

    /**
     * 搜尋使用者的影片
     */
    public function search(string $query, ?int $userId = null)
    {
        $builder = $this->builder();
        
        if ($userId !== null) {
            $builder->where('user_id', $userId);
        }
        
        return $builder->groupStart()
                    ->like('title', $query)
                    ->orLike('description', $query)
                    ->orLike('channel_name', $query)
                    ->groupEnd()
                    ->get()
                    ->getResult($this->returnType);
    }

    /**
     * 取得最近新增的影片
     */
    public function getRecentVideos(int $limit = 10, ?int $userId = null)
    {
        $builder = $this->builder();
        
        if ($userId !== null) {
            $builder->where('user_id', $userId);
        }
        
        return $builder->orderBy('created_at', 'DESC')
                    ->limit($limit)
                    ->get()
                    ->getResult($this->returnType);
    }

    /**
     * 取得指定頻道的影片
     */
    public function getVideosByChannel(string $channelId, ?int $userId = null)
    {
        $builder = $this->where('channel_id', $channelId);
        
        if ($userId !== null) {
            $builder->where('user_id', $userId);
        }
        
        return $builder->orderBy('published_at', 'DESC')->findAll();
    }

    /**
     * 檢查影片是否存在
     */
    public function exists(string $videoId, ?int $userId = null): bool
    {
        $builder = $this->where('video_id', $videoId);
        
        if ($userId !== null) {
            $builder->where('user_id', $userId);
        }
        
        return $builder->first() !== null;
    }
}
