<?php

namespace App\Database\Migrations;

use CodeIgniter\Database\Migration;

/**
 * 清除 line_login_logs 內既有的金鑰／權杖片段。
 *
 * 只把欄位清為 NULL，不刪除任何列。此為不可還原的資料清理，
 * 因此 down() 不做事。
 */
class CleanLineLoginLogsSecrets extends Migration
{
    public function up()
    {
        if (! $this->db->tableExists('line_login_logs')) {
            return;
        }

        // token 生成細節（debugInfo）可能含金鑰長度、token 片段、jti、hash、SQL
        $this->db->query(
            "UPDATE `line_login_logs` SET `response_data` = NULL WHERE `step` LIKE 'generate_token%'"
        );

        // state 相關步驟不得保留 state 內容或其片段
        $this->db->query(
            "UPDATE `line_login_logs` "
            . "SET `request_data` = NULL, `response_data` = NULL "
            . "WHERE `step` LIKE 'decode_state%' OR `step` IN ('generate_state', 'validate_state')"
        );
    }

    public function down()
    {
        // 清理後的資料無法還原，刻意 no-op。
    }
}
