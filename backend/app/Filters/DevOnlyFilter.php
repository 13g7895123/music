<?php

namespace App\Filters;

use CodeIgniter\Filters\FilterInterface;
use CodeIgniter\HTTP\RequestInterface;
use CodeIgniter\HTTP\ResponseInterface;
use Config\Services;

/**
 * 僅允許在開發／測試環境存取的路由
 *
 * 其他環境（含未設定 CI_ENVIRONMENT 時，CI4 預設為 production）一律回 404，
 * 內容不透露端點存在。
 */
class DevOnlyFilter implements FilterInterface
{
    public function before(RequestInterface $request, $arguments = null)
    {
        $environment = defined('ENVIRONMENT') ? ENVIRONMENT : 'production';

        if (!in_array($environment, ['development', 'testing'], true)) {
            return Services::response()
                ->setStatusCode(404)
                ->setJSON([
                    'status' => 'error',
                    'code' => 404,
                    'message' => 'Not Found',
                ]);
        }

        return $request;
    }

    public function after(RequestInterface $request, ResponseInterface $response, $arguments = null)
    {
        return $response;
    }
}
