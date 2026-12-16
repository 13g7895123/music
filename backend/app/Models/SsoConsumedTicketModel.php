<?php

namespace App\Models;

use CodeIgniter\Model;

/**
 * Portal ticket 的 jti 消耗記錄。
 *
 * 以 INSERT IGNORE 的受影響筆數判斷是否為第一次使用；
 * 主鍵與並發插入都由資料庫保證唯一。
 */
class SsoConsumedTicketModel extends Model
{
    protected $table = 'sso_consumed_tickets';
    protected $primaryKey = 'jti';
    protected $useAutoIncrement = false;
    protected $returnType = 'array';
    protected $useSoftDeletes = false;
    protected $protectFields = true;

    protected $allowedFields = [
        'jti',
        'expires_at',
    ];

    protected $useTimestamps = false;

    /**
     * 登記 jti。回傳 true 表示這次是第一次使用；false 表示已用過。
     */
    public function consume(string $jti, string $expiresAt): bool
    {
        $this->db->table($this->table)
            ->ignore(true)
            ->insert([
                'jti' => $jti,
                'expires_at' => $expiresAt,
            ]);

        return $this->db->affectedRows() === 1;
    }

    /**
     * 清掉已過期的列（成功驗票後順手呼叫）。
     */
    public function pruneExpired(string $before): void
    {
        $this->db->table($this->table)
            ->where('expires_at <', $before)
            ->delete();
    }
}
