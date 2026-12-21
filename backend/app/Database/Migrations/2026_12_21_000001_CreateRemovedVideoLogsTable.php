<?php

namespace App\Database\Migrations;

use CodeIgniter\Database\Migration;

/**
 * 失效 YouTube 影片自動移除紀錄
 *
 * 播放器回報錯誤、後端以 oEmbed 複查確認為 unavailable 後寫入一筆；
 * playlists 欄位為 JSON 陣列：[{"id":1,"name":"..."}]，不在任何清單時為 []。
 */
class CreateRemovedVideoLogsTable extends Migration
{
    public function up()
    {
        $this->db->query(<<<'SQL'
            CREATE TABLE IF NOT EXISTS `removed_video_logs` (
                `id` INT UNSIGNED NOT NULL AUTO_INCREMENT,
                `user_id` INT(11) UNSIGNED NOT NULL,
                `video_id` VARCHAR(50) NOT NULL COMMENT 'YouTube 影片 ID',
                `title` VARCHAR(255) NOT NULL,
                `youtube_url` VARCHAR(500) NOT NULL,
                `thumbnail_url` VARCHAR(500) NULL,
                `channel_name` VARCHAR(255) NULL,
                `reason` VARCHAR(30) NOT NULL,
                `player_error_code` SMALLINT NOT NULL,
                `http_status` SMALLINT NOT NULL,
                `playlists` TEXT NOT NULL,
                `created_at` DATETIME NOT NULL,
                PRIMARY KEY (`id`),
                KEY `idx_user_created` (`user_id`, `created_at`),
                CONSTRAINT `fk_removed_video_logs_user_id` FOREIGN KEY (`user_id`) REFERENCES `users` (`id`) ON DELETE CASCADE
            ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci
            SQL);
    }

    public function down()
    {
        $this->forge->dropTable('removed_video_logs', true);
    }
}
