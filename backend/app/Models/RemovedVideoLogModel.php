<?php

namespace App\Models;

use CodeIgniter\Model;

class RemovedVideoLogModel extends Model
{
    protected $table      = 'removed_video_logs';
    protected $primaryKey = 'id';

    protected $useAutoIncrement = true;

    protected $returnType     = 'array';
    protected $useSoftDeletes = false;

    protected $allowedFields = [
        'user_id',
        'video_id',
        'title',
        'youtube_url',
        'thumbnail_url',
        'channel_name',
        'reason',
        'player_error_code',
        'http_status',
        'playlists',
        'created_at',
    ];

    protected $useTimestamps = false;

    protected $validationRules    = [];
    protected $validationMessages = [];
    protected $skipValidation     = false;
}
