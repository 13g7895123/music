<?php

namespace App\Controllers\Api;

use App\Models\RemovedVideoLogModel;
use CodeIgniter\API\ResponseTrait;
use CodeIgniter\Controller;

/**
 * 失效影片移除紀錄 API
 */
class RemovedVideoController extends Controller
{
    use ResponseTrait;

    // 必須是 json，否則 respond() 不會輸出標準 API envelope
    protected $format = 'json';
    protected $helpers = ['response'];

    /**
     * GET /api/removed-videos?page=1&per_page=20
     */
    public function index()
    {
        $userId = $this->request->userId ?? null;

        if (!$userId) {
            return $this->fail('未登入', 401);
        }

        $pageRaw = $this->request->getGet('page');
        $page = ($pageRaw !== null && is_numeric($pageRaw)) ? (int) $pageRaw : 1;
        $page = max(1, $page);

        $perPageRaw = $this->request->getGet('per_page');
        $perPage = ($perPageRaw !== null && is_numeric($perPageRaw)) ? (int) $perPageRaw : 20;
        $perPage = max(1, min(100, $perPage));

        $model = new RemovedVideoLogModel();

        $total = $model->builder()
            ->where('user_id', $userId)
            ->countAllResults();

        $rows = $model->builder()
            ->where('user_id', $userId)
            ->orderBy('created_at', 'DESC')
            ->orderBy('id', 'DESC')
            ->limit($perPage, ($page - 1) * $perPage)
            ->get()
            ->getResultArray();

        $items = array_map([self::class, 'presentLog'], $rows);

        return $this->respond(api_paginated($items, $page, $perPage, (int) $total), 200);
    }

    private static function presentLog(array $row): array
    {
        $decoded = json_decode((string) $row['playlists'], true);
        $playlists = [];

        if (is_array($decoded)) {
            foreach ($decoded as $playlist) {
                if (is_array($playlist) && isset($playlist['id'], $playlist['name'])) {
                    $playlists[] = [
                        'id' => (int) $playlist['id'],
                        'name' => (string) $playlist['name'],
                    ];
                }
            }
        }

        return [
            'id' => (int) $row['id'],
            'video_id' => $row['video_id'],
            'title' => $row['title'],
            'youtube_url' => $row['youtube_url'],
            'thumbnail_url' => $row['thumbnail_url'],
            'channel_name' => $row['channel_name'],
            'reason' => $row['reason'],
            'player_error_code' => (int) $row['player_error_code'],
            'http_status' => (int) $row['http_status'],
            'playlists' => $playlists,
            'created_at' => $row['created_at'],
        ];
    }
}
