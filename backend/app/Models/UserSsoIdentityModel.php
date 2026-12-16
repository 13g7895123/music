<?php

namespace App\Models;

use CodeIgniter\Model;

class UserSsoIdentityModel extends Model
{
    protected $table = 'user_sso_identities';
    protected $primaryKey = 'id';
    protected $useAutoIncrement = true;
    protected $returnType = 'array';
    protected $useSoftDeletes = false;
    protected $protectFields = true;

    protected $allowedFields = [
        'user_id',
        'portal_sub',
        'portal_name',
        'created_at',
        'last_login_at',
    ];

    protected $useTimestamps = false;

    public function findByPortalSub(string $portalSub): ?array
    {
        return $this->where('portal_sub', $portalSub)->first();
    }

    public function findByUserId(int $userId): ?array
    {
        return $this->where('user_id', $userId)->first();
    }
}
