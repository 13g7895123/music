<?php

namespace App\Libraries;

/**
 * Portal SSO 驗票失敗（內部使用；對外一律回 invalid_ticket，不揭露細節）。
 */
class PortalSsoException extends \RuntimeException
{
}
