<?php

namespace App\Libraries;

/**
 * 以 YouTube oEmbed 複查影片是否失效
 *
 * 判定規則（SPEC §3）：
 *   400 / 404         → unavailable / not_found
 *   401               → unavailable / embed_restricted
 *   403               → unavailable / private
 *   200               → available
 *   429、5xx、逾時、連線失敗、其他 → unknown
 */
class YouTubeAvailability
{
    public const OEMBED_URL = 'https://www.youtube.com/oembed';
    public const TIMEOUT_SECONDS = 5;

    /**
     * 純函式：HTTP 狀態碼 → 判定結果（不碰網路）
     *
     * @return array{status: string, reason: ?string}
     */
    public static function classifyStatus(?int $httpStatus): array
    {
        return match (true) {
            $httpStatus === 400, $httpStatus === 404 => ['status' => 'unavailable', 'reason' => 'not_found'],
            $httpStatus === 401 => ['status' => 'unavailable', 'reason' => 'embed_restricted'],
            $httpStatus === 403 => ['status' => 'unavailable', 'reason' => 'private'],
            $httpStatus === 200 => ['status' => 'available', 'reason' => null],
            default => ['status' => 'unknown', 'reason' => null],
        };
    }

    /**
     * 呼叫 oEmbed 檢查影片狀態（不拋例外）
     *
     * @return array{status: string, reason: ?string, http_status: int}
     */
    public static function check(string $videoId): array
    {
        $httpStatus = null;

        try {
            $client = service('curlrequest', [
                'timeout' => self::TIMEOUT_SECONDS,
                'connect_timeout' => self::TIMEOUT_SECONDS,
                'http_errors' => false,
            ]);

            $target = 'https://www.youtube.com/watch?v=' . $videoId;
            $url = self::OEMBED_URL
                . '?url=' . rawurlencode($target)
                . '&format=' . rawurlencode('json');

            $response = $client->get($url);
            $httpStatus = (int) $response->getStatusCode();
        } catch (\Throwable $e) {
            log_message('warning', "oEmbed check failed for {$videoId}: {$e->getMessage()}");
            $httpStatus = null;
        }

        $result = self::classifyStatus($httpStatus);
        $result['http_status'] = $httpStatus ?? 0;

        return $result;
    }
}
