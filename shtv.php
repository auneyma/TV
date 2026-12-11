<?php
/*
 * Shanghai TV live HLS proxy & Cache optimized.
 *
 * Usage:
 *   http://127.0.0.1/shtv/shtv.php               Generates M3U playlist
 *   http://127.0.0.1/shtv/shtv.php?id=dfws       Dragon TV / Dongfang TV
 *   http://127.0.0.1/shtv/shtv.php?id=dfws4k     Dragon TV 4K
 *   http://127.0.0.1/shtv/shtv.php?id=21         First Finance
 */

error_reporting(E_ALL);
ini_set('display_errors', 0); // 生产环境关闭报错输出，避免破坏 m3u8 格式

const BESTV_RESOURCE_HOST = 'bp-resource-dfl.bestv.cn';
const BESTV_DEFAULT_RATE = '3';
const SHTV_TXIPTV_BASE_URL = 'http://218.1.208.13:7777/tsfile/live/';
const SHTV_API_BASE_URL = 'https://bp-api.bestv.cn';
const SHTV_H5_CHANNEL_ID = '199999';
const SHTV_H5_DEVICE_ID = '1899999';
const SHTV_H5_PARAM_AES_KEY = 'UITN25LMUQC436IM';
const SHTV_H5_PARAM_SIGN_SECRET = 'C8F5954G8B61A93EDT4594BB8C318852';
const SHTV_H5_HEADER_SECRET_KEY0 = '0e4dac5a9587862b0706c5fd2465c0de';

// 缓存配置
$cacheDir = __DIR__ . '/cache/';
if (!file_exists($cacheDir)) {
    @mkdir($cacheDir, 0777, true);
}
// 站点目录不可写时（常见于只读挂载/权限收紧），退回系统临时目录，避免直接 500/502
if (!is_dir($cacheDir) || !is_writable($cacheDir)) {
    $cacheDir = rtrim(sys_get_temp_dir(), '/') . '/nbtv_shtv/';
    if (!is_dir($cacheDir)) {
        @mkdir($cacheDir, 0777, true);
    }
}
$cacheTime = 10 * 60; // 缓存 10 分钟

const BESTV_CHANNELS = [
    'dfws' => ['h5_id' => '2030', 'name' => '东方卫视'],
    'dfws4k' => ['h5_id' => '2030', 'name' => '东方卫视 4K'],
    'ash' => ['h5_id' => '2029', 'name' => '动感上海'],
    'shxwzh' => ['h5_id' => '20', 'name' => '上海新闻综合'],
    'shds' => ['h5_id' => '18', 'name' => '上海都市'],
    'jsxw' => ['h5_id' => '1600', 'name' => '纪实人文'],
    'dycj' => ['h5_id' => '21', 'name' => '第一财经'],
    'wxty' => ['h5_id' => '1605', 'name' => '五星体育'],
    'mdy' => ['h5_id' => '1601', 'name' => '上海外语 (ShanghaiEye)'],
];

$headers = buildBestvHeaders();

// ---- 自检：?diag=1（逐项 flush 输出，502 时用它定位卡在哪一步）----
if (!empty($_GET['diag'])) {
    runDiag();
    exit;
}

$media = $_GET['media'] ?? '';
if ($media !== '') {
    proxyBestvMedia($media, $headers);
}

$id = $_GET['id'] ?? null;

// 如果没有传递 id 参数，输出 M3U 播放列表
if ($id === null) {
    header('Content-Type: application/vnd.apple.mpegurl; charset=utf-8');
    echo "#EXTM3U\n\n";
    $selfUrl = currentScriptUrl();
    foreach (BESTV_CHANNELS as $cid => $info) {
        $name = $info['name'];
        echo "#EXTINF:-1 tvg-id=\"$cid\" tvg-name=\"$name\" group-title=\"上海广电\",$name\n";
        echo $selfUrl . "?id=" . $cid . "\n\n";
    }
    exit;
}

$channel = strtolower((string) $id);
$rate = (string) ($_GET['rate'] ?? '');

// 检查本地缓存
$cacheFile = $cacheDir . 'shtv_' . md5($channel . '_' . $rate) . '.txt';
$playlistUrl = '';

if (file_exists($cacheFile) && (time() - filemtime($cacheFile) < $cacheTime)) {
    $playlistUrl = trim(file_get_contents($cacheFile));
}

// 缓存不存在或已过期，重新通过 API 解析
if ($playlistUrl === '') {
    $playlistUrl = resolveBestvPlaylistUrl($channel, $rate);
    @file_put_contents($cacheFile, $playlistUrl);
}

$playlist = @httpRequest($playlistUrl, $headers);

// 如果缓存的 URL 失效（上游返回空），清除缓存并重试一次
if (trim($playlist) === '') {
    @unlink($cacheFile);
    $playlistUrl = resolveBestvPlaylistUrl($channel, $rate);
    @file_put_contents($cacheFile, $playlistUrl);
    $playlist = httpRequest($playlistUrl, $headers);
}

if (trim($playlist) === '') {
    $last = isset($GLOBALS['nbtvLastHttpError']) ? $GLOBALS['nbtvLastHttpError'] : '上游无响应';
    errorResponse(502, 'Upstream returned an empty playlist (' . $last . ') ' . $playlistUrl);
}

$rewritten = rewritePlaylist($playlist, $playlistUrl, currentScriptUrl() . '?media=');

header('Content-Type: application/vnd.apple.mpegurl; charset=utf-8');
header('Content-Disposition: inline; filename=index.m3u8');
header('Cache-Control: no-cache, no-store, must-revalidate');
echo $rewritten;
exit;

function proxyBestvMedia(string $target, array $headers): void
{
    $target = normalizeBestvUrl(urldecode($target));
    if (!isAllowedBestvUrl($target)) {
        errorResponse(400, 'Invalid media URL');
    }

    $body = httpRequest($target, $headers);
    $path = parse_url($target, PHP_URL_PATH) ?: '';
    $filename = basename($path ?: 'media');

    if (stripos($path, '.m3u8') !== false) {
        header('Content-Type: application/vnd.apple.mpegurl; charset=utf-8');
        header('Content-Disposition: inline; filename="' . addcslashes($filename ?: 'index.m3u8', '"\\') . '"');
        header('Cache-Control: no-cache');
        echo rewritePlaylist($body, $target, currentScriptUrl() . '?media=');
        exit;
    }

    header('Content-Type: ' . mediaContentType($path));
    header('Content-Disposition: inline; filename="' . addcslashes($filename ?: 'segment.ts', '"\\') . '"');
    header('Cache-Control: no-cache');
    echo $body;
    exit;
}

function resolveBestvPlaylistUrl(string $channel, string $rate): string
{
    if (isset(BESTV_CHANNELS[$channel])) {
        $entry = BESTV_CHANNELS[$channel];
        if (isset($entry['h5_id'])) {
            return fetchShtvH5ChannelUrl((string) $entry['h5_id']);
        }

        if (isset($entry['txiptv_id'])) {
            return txiptvPlaylistUrl((string) $entry['txiptv_id']);
        }
    } elseif (preg_match('/^\d+$/', $channel)) {
        $resourceId = $channel;
        $defaultRate = BESTV_DEFAULT_RATE;
        $selectedRate = $rate !== '' ? $rate : $defaultRate;
        return 'https://' . BESTV_RESOURCE_HOST . '/' . rawurlencode($resourceId) . '/' . rawurlencode($selectedRate) . '/video.m3u8';
    } else {
        errorResponse(404, 'Unknown BesTV channel');
    }

    errorResponse(404, 'Unknown BesTV channel configuration');
}

function txiptvPlaylistUrl(string $id): string
{
    if (!preg_match('/^\d+$/', $id)) {
        errorResponse(400, 'Invalid Shanghai IPTV id');
    }

    return SHTV_TXIPTV_BASE_URL . rawurlencode($id) . '_1.m3u8?key=txiptv&playlive=1&authid=0';
}

function fetchShtvH5ChannelUrl(string $h5Id): string
{
    foreach (fetchShtvH5Channels() as $channel) {
        if ((string) ($channel['id'] ?? '') !== $h5Id) {
            continue;
        }

        return resolveShtvH5PlayableUrl($channel);
    }

    errorResponse(404, 'Unknown Shanghai H5 channel');
}

function fetchShtvH5Channels(): array
{
    static $channels = null;
    if ($channels !== null) {
        return $channels;
    }

    $path = '/cms/api/live/channels/v3';
    $body = json_encode(
        ['params' => encryptShtvH5Params([
            'channelid' => SHTV_H5_CHANNEL_ID,
            'devid' => SHTV_H5_DEVICE_ID,
        ])],
        JSON_UNESCAPED_SLASHES
    );

    if ($body === false) {
        errorResponse(500, 'Failed to encode BesTV H5 request');
    }

    $responseBody = httpPostJson(
        SHTV_API_BASE_URL . $path,
        $body,
        buildShtvH5Headers($path)
    );
    $response = decryptShtvH5Response($responseBody);

    if (($response['code'] ?? null) !== 0 || empty($response['ss']) || !is_array($response['dt'] ?? null)) {
        errorResponse(502, 'BesTV H5 API returned an invalid channel list');
    }

    $channels = $response['dt'];
    return $channels;
}

function resolveShtvH5PlayableUrl(array $channel): string
{
    $playList = fetchShtvH5PlayList($channel);
    $liveItem = null;

    foreach ($playList as $item) {
        if (!empty($item['liveNow'])) {
            $liveItem = $item;
            break;
        }
    }

    if ($liveItem === null && isset($playList[0]) && is_array($playList[0])) {
        $liveItem = $playList[0];
    }

    if ($liveItem !== null) {
        $quality = selectShtvH5Quality($liveItem['qualitys'] ?? []);
        if ($quality !== null) {
            $url = (string) ($quality['qualityUrl'] ?? '');
            if ($url !== '') {
                return !empty($quality['remoteAuth'])
                    ? appendQueryParams($url, buildShtvRemoteAuthParams())
                    : $url;
            }
        }
    }

    $url = (string) ($channel['channelUrl'] ?? '');
    if ($url === '') {
        errorResponse(502, 'BesTV H5 channel has no playback URL');
    }

    return $url;
}

function fetchShtvH5PlayList(array $channel): array
{
    $channelCode = (string) ($channel['channelCode'] ?? '');
    if ($channelCode === '') {
        return [];
    }

    $date = date('Y-m-d');
    $dates = $channel['tvDateVoList'] ?? [];
    if (is_array($dates) && $dates !== []) {
        $lastDate = end($dates);
        if (is_array($lastDate) && !empty($lastDate['date'])) {
            $date = (string) $lastDate['date'];
        }
    }

    $path = '/cms/api/live/play/v3';
    $body = json_encode(
        ['params' => encryptShtvH5Params([
            'date' => $date,
            'channelCode' => $channelCode,
            'channelid' => SHTV_H5_CHANNEL_ID,
            'devid' => SHTV_H5_DEVICE_ID,
        ])],
        JSON_UNESCAPED_SLASHES
    );

    if ($body === false) {
        errorResponse(500, 'Failed to encode BesTV H5 play request');
    }

    $responseBody = httpPostJson(
        SHTV_API_BASE_URL . $path,
        $body,
        buildShtvH5Headers($path)
    );
    $response = decryptShtvH5Response($responseBody);

    if (($response['code'] ?? null) !== 0 || empty($response['ss'])) {
        return [];
    }

    $playList = $response['dt']['liveChannelPlayList'] ?? [];
    return is_array($playList) ? $playList : [];
}

function selectShtvH5Quality($qualities): ?array
{
    if (!is_array($qualities) || $qualities === []) {
        return null;
    }

    foreach ($qualities as $quality) {
        if (is_array($quality) && (string) ($quality['type'] ?? '') === '1') {
            return $quality;
        }
    }

    return is_array($qualities[0] ?? null) ? $qualities[0] : null;
}

function encryptShtvH5Params(array $params): string
{
    $params['time'] = date('YmdHis');
    ksort($params, SORT_STRING);

    $queryParts = [];
    foreach ($params as $key => $value) {
        $queryParts[] = $key . '=' . rawurlencode((string) $value);
    }

    $params['sign'] = md5(rawurldecode(implode('&', $queryParts)) . SHTV_H5_PARAM_SIGN_SECRET);
    $json = json_encode($params, JSON_UNESCAPED_SLASHES);
    if ($json === false) {
        errorResponse(500, 'Failed to encode BesTV H5 encrypted params');
    }

    $encrypted = openssl_encrypt(
        $json,
        'AES-128-ECB',
        SHTV_H5_PARAM_AES_KEY,
        OPENSSL_RAW_DATA
    );
    if ($encrypted === false) {
        errorResponse(500, 'Failed to encrypt BesTV H5 params');
    }

    return base64_encode($encrypted);
}

function decryptShtvH5Response(string $body): array
{
    $body = trim($body);
    if ($body === '') {
        errorResponse(502, 'BesTV H5 API returned an empty response');
    }

    if ($body[0] === '{') {
        $decoded = json_decode($body, true);
    } else {
        $decrypted = openssl_decrypt(
            $body,
            'AES-128-ECB',
            SHTV_H5_PARAM_AES_KEY,
            0
        );
        if ($decrypted === false) {
            errorResponse(502, 'Failed to decrypt BesTV H5 response');
        }
        $decoded = json_decode($decrypted, true);
    }

    if (!is_array($decoded)) {
        errorResponse(502, 'Failed to parse BesTV H5 response');
    }

    return $decoded;
}

function buildShtvH5Headers(string $path): array
{
    $time = h5SignedTimeMsForKey0();
    $parts = [
        'userId=0',
        'channelId=' . SHTV_H5_CHANNEL_ID,
        'time=' . $time,
        'path=' . $path,
        'secret=' . SHTV_H5_HEADER_SECRET_KEY0,
    ];
    sort($parts, SORT_STRING);

    return [
        'Content-Type: application/json;charset=UTF-8',
        'Accept: application/json, text/plain, */*',
        'Origin: https://weixinpay.bestv.cn',
        'Referer: https://weixinpay.bestv.cn/pay/smg_gongzhonghao_h5/index.html',
        'User-Agent: Mozilla/5.0 (iPhone; CPU iPhone OS 17_0 like Mac OS X) AppleWebKit/605.1.15 (KHTML, like Gecko) Mobile/15E148 MicroMessenger/8.0.49',
        'time: ' . $time,
        'sign: ' . md5(implode('&', $parts)),
        'channelId: ' . SHTV_H5_CHANNEL_ID,
        'userId: 0',
    ];
}

function buildShtvRemoteAuthParams(): array
{
    $time = h5SignedTimeMsForKey0();
    $parts = [
        'userId=0',
        'channelId=' . SHTV_H5_CHANNEL_ID,
        'time=' . $time,
        'path=/content/remote/auth',
        'secret=' . SHTV_H5_HEADER_SECRET_KEY0,
    ];
    sort($parts, SORT_STRING);

    return [
        'time' => (string) $time,
        'sign' => md5(implode('&', $parts)),
        'channelIdNew' => SHTV_H5_CHANNEL_ID,
        'userId' => '0',
        'platform' => 'H5',
        'firstId' => '352315',
        'playType' => '30',
        'action' => 'TP',
        'deviceId' => 'f8580e26e7b09b03',
    ];
}

function buildShtvRemoteAuthHeaderLines(): array
{
    $headers = [];
    foreach (buildShtvRemoteAuthParams() as $key => $value) {
        $headers[] = $key . ': ' . $value;
    }

    return $headers;
}

function h5SignedTimeMsForKey0(): int
{
    $time = (int) floor(microtime(true) * 1000);
    $delta = (100 - (($time + 77) % 100)) % 100;

    return $time + $delta;
}

function appendQueryParams(string $url, array $params): string
{
    $query = http_build_query($params, '', '&', PHP_QUERY_RFC3986);
    if ($query === '') {
        return $url;
    }

    return $url . (strpos($url, '?') === false ? '?' : '&') . $query;
}

function rewritePlaylist(string $playlist, string $playlistUrl, string $selfMediaPrefix): string
{
    $lines = preg_split('/\r\n|\n|\r/', $playlist);
    $output = [];

    foreach ($lines as $line) {
        $trimmed = trim($line);

        if ($trimmed !== '' && $trimmed[0] !== '#') {
            $output[] = proxiedMediaUrl($trimmed, $playlistUrl, $selfMediaPrefix);
            continue;
        }

        if (stripos($line, 'URI="') !== false) {
            $line = preg_replace_callback(
                '/URI="([^"]+)"/i',
                function (array $matches) use ($playlistUrl, $selfMediaPrefix): string {
                    return 'URI="' . proxiedMediaUrl($matches[1], $playlistUrl, $selfMediaPrefix) . '"';
                },
                $line
            );
        }

        $output[] = $line;
    }

    return implode(PHP_EOL, $output) . PHP_EOL;
}

function proxiedMediaUrl(string $url, string $playlistUrl, string $selfMediaPrefix): string
{
    $mediaUrl = normalizeBestvUrl(absoluteUrl($url, $playlistUrl));
    if (!isAllowedBestvUrl($mediaUrl)) {
        return $url;
    }

    return $selfMediaPrefix . rawurlencode($mediaUrl);
}

function absoluteUrl(string $url, string $baseUrl): string
{
    if (preg_match('#^https?://#i', $url)) {
        return $url;
    }

    $base = parse_url($baseUrl);
    if (!$base || empty($base['scheme']) || empty($base['host']) || empty($base['path'])) {
        return $url;
    }

    if (startsWith($url, '//')) {
        return $base['scheme'] . ':' . $url;
    }

    if (startsWith($url, '/')) {
        return $base['scheme'] . '://' . $base['host'] . $url;
    }

    $dir = rtrim(dirname($base['path']), '/');
    return $base['scheme'] . '://' . $base['host'] . $dir . '/' . $url;
}

function buildBestvHeaders(): array
{
    return array_merge([
        'User-Agent: Mozilla/5.0 (iPhone; CPU iPhone OS 17_0 like Mac OS X) AppleWebKit/605.1.15 (KHTML, like Gecko) Mobile/15E148 MicroMessenger/8.0.49',
        'Accept: */*',
        'Origin: https://weixinpay.bestv.cn',
        'Referer: https://weixinpay.bestv.cn/pay/smg_gongzhonghao_h5/index.html',
    ], buildShtvRemoteAuthHeaderLines());
}

function normalizeBestvUrl(string $url): string
{
    $parts = parse_url($url);
    if (!$parts || empty($parts['scheme']) || empty($parts['host']) || empty($parts['path'])) {
        return $url;
    }

    $host = strtolower($parts['host']);
    if (!in_array($host, ['bp-resource.bestv.cn', 'bp-resource.bestv.com.cn'], true)) {
        return $url;
    }

    $normalized = $parts['scheme'] . '://' . BESTV_RESOURCE_HOST . $parts['path'];
    if (!empty($parts['query'])) {
        $normalized .= '?' . $parts['query'];
    }
    if (!empty($parts['fragment'])) {
        $normalized .= '#' . $parts['fragment'];
    }

    return $normalized;
}

function mediaContentType(string $path): string
{
    if (stripos($path, '.ts') !== false) {
        return 'video/MP2T';
    }

    if (stripos($path, '.m4s') !== false) {
        return 'video/iso.segment';
    }

    if (stripos($path, '.mp4') !== false) {
        return 'video/mp4';
    }

    if (stripos($path, '.aac') !== false) {
        return 'audio/aac';
    }

    return 'application/octet-stream';
}

function isAllowedBestvUrl(string $url): bool
{
    $parts = parse_url($url);
    if (!$parts || empty($parts['scheme']) || empty($parts['host']) || empty($parts['path'])) {
        return false;
    }

    if (!in_array(strtolower($parts['scheme']), ['http', 'https'], true)) {
        return false;
    }

    $host = strtolower($parts['host']);

    // v5.1.588：BesTV 的 CDN 主机名会轮换（bp-live4kkeyyc / bp-livetvkeytx /
    // bp-livewxtytx / tv-cdn-tx …），逐个枚举必然漏。改为按域后缀放行，
    // 漏放行会导致分片行不被改写 → 播放器以本脚本为基准解析 → 404。
    if ($host === 'bestv.cn' || substr($host, -9) === '.bestv.cn'
        || $host === 'bestv.com.cn' || substr($host, -13) === '.bestv.com.cn') {
        return true;
    }

    return $host === '218.1.208.13';
}

function startsWith(string $value, string $prefix): bool
{
    return substr($value, 0, strlen($prefix)) === $prefix;
}

function currentScriptUrl(): string
{
    $https = (!empty($_SERVER['HTTPS']) && $_SERVER['HTTPS'] !== 'off')
        || (($_SERVER['HTTP_X_FORWARDED_PROTO'] ?? '') === 'https');
    $scheme = $https ? 'https' : 'http';
    $host = $_SERVER['HTTP_HOST'] ?? '127.0.0.1';
    $path = strtok($_SERVER['REQUEST_URI'] ?? '/shtv/shtv.php', '?');

    return $scheme . '://' . $host . $path;
}

function httpRequest(string $url, array $headers = [], int $timeout = 8): string
{
    $curl = curl_init();
    curl_setopt_array($curl, [
        CURLOPT_URL => $url,
        CURLOPT_HTTPHEADER => $headers,
        CURLOPT_FOLLOWLOCATION => true,
        CURLOPT_TIMEOUT => $timeout,
        CURLOPT_CONNECTTIMEOUT => $timeout,
        CURLOPT_SSL_VERIFYPEER => false,
        CURLOPT_SSL_VERIFYHOST => false,
        CURLOPT_RETURNTRANSFER => true,
        CURLOPT_ENCODING => '',
    ]);

    $body = curl_exec($curl);
    $error = curl_error($curl);
    $status = (int) curl_getinfo($curl, CURLINFO_HTTP_CODE);

    if ($body === false || $status >= 400) {
        // 记录最后一次失败原因，供上层 502 时一并输出，方便定位是哪一跳挂的
        $GLOBALS['nbtvLastHttpError'] = 'HTTP ' . $status . ($error !== '' ? ' ' . $error : '')
            . ' @ ' . (parse_url($url, PHP_URL_HOST) ?: '?');
        return ''; // 返回空以便触发上层自动重试机制
    }

    return $body;
}

function httpPostJson(string $url, string $body, array $headers = [], int $timeout = 8): string
{
    $curl = curl_init();
    curl_setopt_array($curl, [
        CURLOPT_URL => $url,
        CURLOPT_POST => true,
        CURLOPT_POSTFIELDS => $body,
        CURLOPT_HTTPHEADER => $headers,
        CURLOPT_FOLLOWLOCATION => true,
        CURLOPT_TIMEOUT => $timeout,
        CURLOPT_CONNECTTIMEOUT => $timeout,
        CURLOPT_SSL_VERIFYPEER => false,
        CURLOPT_SSL_VERIFYHOST => false,
        CURLOPT_RETURNTRANSFER => true,
        CURLOPT_ENCODING => '',
    ]);

    $response = curl_exec($curl);
    $error = curl_error($curl);
    $status = (int) curl_getinfo($curl, CURLINFO_HTTP_CODE);

    if ($response === false || $status >= 400) {
        errorResponse(502, 'Upstream POST request failed: ' . ($error ?: 'HTTP ' . $status));
    }

    return $response;
}

function errorResponse(int $status, string $message): void
{
    http_response_code($status);
    header('Content-Type: text/plain; charset=utf-8');
    exit($message);
}

/**
 * 部署自检：访问 shtv.php?diag=1
 * 逐项 flush 输出，即使后面超时/被杀，前面的结果也已经到达浏览器。
 */
function runDiag(): void
{
    @ini_set('output_buffering', 'off');
    @ini_set('implicit_flush', '1');
    while (ob_get_level() > 0) {
        @ob_end_flush();
    }
    header('Content-Type: text/plain; charset=utf-8');
    header('Cache-Control: no-cache');
    header('X-Accel-Buffering: no');
    http_response_code(200);

    $w = function (string $s): void {
        echo $s . "\n";
        @flush();
    };

    global $cacheDir;

    $w('=== shtv.php 自检 v5.1.588 ===');
    $w('服务器时间: ' . date('Y-m-d H:i:s') . '  TZ=' . date_default_timezone_get());
    $w('PHP ' . PHP_VERSION . '  ' . PHP_SAPI
        . '  curl=' . (extension_loaded('curl') ? 'ON' : 'OFF')
        . '  openssl=' . (extension_loaded('openssl') ? 'ON' : 'OFF')
        . '  max_execution_time=' . ini_get('max_execution_time') . 's');
    $w('缓存目录: ' . $cacheDir . '  可写=' . (is_dir($cacheDir) && is_writable($cacheDir) ? 'YES' : 'NO'));

    if (!extension_loaded('openssl') || !extension_loaded('curl')) {
        $w('');
        $w('【结论】PHP 缺少 curl 或 openssl 扩展 → 任何解析都可能 502。');
        $w('【处理】安装 php-curl / php-openssl 后重启 php-fpm（宝塔：软件商店 → PHP → 安装扩展）。');
        return;
    }

    $ip = @gethostbyname('bp-api.bestv.cn');
    $w('');
    $w('[1/3] DNS bp-api.bestv.cn → ' . $ip);
    if ($ip === 'bp-api.bestv.cn') {
        $w('【结论】本机解析不出该域名 → 检查服务器 DNS。');
        return;
    }

    $w('[2/3] 请求 BesTV 频道接口…');
    $channels = fetchShtvH5Channels();   // 失败会直接输出 502 原因
    $w('      成功，返回 ' . count($channels) . ' 个频道');

    $w('[3/3] 逐台解析并验证 m3u8');
    $ok = 0;
    $bad = 0;
    foreach (BESTV_CHANNELS as $cid => $info) {
        $t0 = microtime(true);
        $target = null;
        foreach ($channels as $c) {
            if ((string) ($c['id'] ?? '') === (string) $info['h5_id']) {
                $target = $c;
                break;
            }
        }
        if ($target === null) {
            $bad++;
            $w(sprintf('  %-7s %-18s FAIL 不在 BesTV 频道列表', $cid, $info['name']));
            continue;
        }
        $playList = fetchShtvH5PlayList($target);
        $url = '';
        foreach ($playList as $item) {
            $quality = selectShtvH5Quality($item['qualitys'] ?? []);
            if (!empty($item['liveNow']) && $quality !== null && !empty($quality['qualityUrl'])) {
                $url = (string) $quality['qualityUrl'];
                break;
            }
        }
        if ($url === '') {
            foreach ($playList as $item) {
                $quality = selectShtvH5Quality($item['qualitys'] ?? []);
                if ($quality !== null && !empty($quality['qualityUrl'])) {
                    $url = (string) $quality['qualityUrl'];
                    break;
                }
            }
        }
        if ($url === '') {
            $bad++;
            $w(sprintf('  %-7s %-18s FAIL 无播放地址', $cid, $info['name']));
            continue;
        }
        $m3u8 = @httpRequest($url, buildBestvHeaders());
        $ms = (int) round((microtime(true) - $t0) * 1000);
        $isOk = strpos($m3u8, '#EXTM3U') !== false;
        $isOk ? $ok++ : $bad++;
        $w(sprintf('  %-7s %-18s %s %5dms  host=%s%s', $cid, $info['name'], $isOk ? 'OK  ' : 'FAIL', $ms,
            parse_url($url, PHP_URL_HOST) ?: '?',
            $isOk ? '' : '  (' . (isset($GLOBALS['nbtvLastHttpError']) ? $GLOBALS['nbtvLastHttpError'] : '') . ')'));
    }

    $w('');
    $w($bad === 0
        ? "【结论】{$ok} 个频道全部解析成功且 m3u8 返回 200 —— 脚本在这台服务器上工作正常。"
        : "【结论】{$ok} 个正常 / {$bad} 个失败，失败原因见上。");
}
