<?php

namespace App\Database\Migrations;

use CodeIgniter\Database\Migration;

/**
 * Portal SSO：Portal 帳號 ↔ Music 使用者綁定，以及一次性 ticket 的 jti 記錄。
 */
class CreateSsoTables extends Migration
{
    public function up()
    {
        // 一個 Music 使用者只能綁一個 Portal 帳號；一個 Portal 帳號只能綁一個使用者。
        // portal_sub 區分大小寫（Portal sub 是字串識別碼）。
        $this->db->query(<<<'SQL'
            CREATE TABLE IF NOT EXISTS `user_sso_identities` (
                `id` INT(11) UNSIGNED NOT NULL AUTO_INCREMENT,
                `user_id` INT(11) UNSIGNED NOT NULL,
                `portal_sub` VARCHAR(64) CHARACTER SET utf8mb4 COLLATE utf8mb4_bin NOT NULL,
                `portal_name` VARCHAR(255) NULL,
                `created_at` DATETIME NOT NULL,
                `last_login_at` DATETIME NULL,
                PRIMARY KEY (`id`),
                UNIQUE KEY `uniq_user_sso_identities_user_id` (`user_id`),
                UNIQUE KEY `uniq_user_sso_identities_portal_sub` (`portal_sub`),
                CONSTRAINT `fk_user_sso_identities_user_id`
                    FOREIGN KEY (`user_id`) REFERENCES `users` (`id`)
                    ON DELETE CASCADE ON UPDATE CASCADE
            ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci
            SQL);

        // jti 主鍵搭配 INSERT IGNORE 的受影響筆數，提供原子性的重放防護。
        $this->db->query(<<<'SQL'
            CREATE TABLE IF NOT EXISTS `sso_consumed_tickets` (
                `jti` VARCHAR(64) CHARACTER SET utf8mb4 COLLATE utf8mb4_bin NOT NULL,
                `expires_at` DATETIME NOT NULL,
                PRIMARY KEY (`jti`),
                KEY `idx_sso_consumed_tickets_expires_at` (`expires_at`)
            ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci
            SQL);
    }

    public function down()
    {
        $this->db->query('DROP TABLE IF EXISTS `sso_consumed_tickets`');
        $this->db->query('DROP TABLE IF EXISTS `user_sso_identities`');
    }
}
