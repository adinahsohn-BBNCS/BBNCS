<?php
/**
 * Resolve a ScreenConnect invitation code and send the helper as a download
 * so the client stays on bbncs.com and opens the file from Downloads.
 */
declare(strict_types=1);

$guestBase = 'https://cmd-bbncs.screenconnect.com/';
$launchHost = 'instance-gmnfee-relay.screenconnect.com';
$launchPort = '443';
$launchKey = 'BgIAAACkAABSU0ExAAgAAAEAAQBp37gZeHca7uIjquHqxICx/zgmyrzPWO08eKU6vusR2Sbx2w+eUkIzc2fE5wYW2wMacG6FEg3KebkzJAPao7Rd0g1puJAtbY0Xa55a5dwgCh2+7hTrPlT1d25qzqH66EkjksnxOtJ9vg5wMbcXunyrxS/AakX3kt5h/Zxo4A7tDAARVEsTxYSLXvYFtduzXsF550IECUHGE7pNtXZDKCGyhAOnIYdhG5xL7eyETTW3gmRXuHNbKwg8+em7JyGdcD8qa8naiJ9rOxKsripexrQSYkLk1bR2Pxc5+x4rEmbnJbBfcTArljqDQXnWvQrInecAAGmMfffyvI7SS+aHcce3';

function redirect_to(string $url): void
{
    header('Cache-Control: no-store');
    header('Location: ' . $url, true, 302);
    exit;
}

function helper_file(string $guestBase, string $sessionId): array
{
    global $launchHost, $launchPort, $launchKey;
    $ua = $_SERVER['HTTP_USER_AGENT'] ?? '';
    $isMac = stripos($ua, 'Macintosh') !== false || stripos($ua, 'Mac OS') !== false;
    $bin = $isMac ? 'ScreenConnect.Client.zip' : 'ScreenConnect.ClientSetup.exe';
    $name = $bin;
    $query = http_build_query([
        'h' => $launchHost,
        'p' => $launchPort,
        'k' => $launchKey,
        's' => $sessionId,
        'i' => 'Support',
        'e' => 'Support',
        'y' => 'Guest',
    ], '', '&', PHP_QUERY_RFC3986);

    return [
        'url' => $guestBase . 'Bin/' . $bin . '?' . $query,
        'name' => $name,
    ];
}

function send_helper(string $guestBase, string $sessionId): void
{
    $helper = helper_file($guestBase, $sessionId);
    if (!function_exists('curl_init')) {
        redirect_to($helper['url']);
    }

    ignore_user_abort(true);
    set_time_limit(120);

    $started = false;
    $ch = curl_init($helper['url']);
    curl_setopt_array($ch, [
        CURLOPT_FOLLOWLOCATION => true,
        CURLOPT_CONNECTTIMEOUT => 10,
        CURLOPT_TIMEOUT => 120,
        CURLOPT_WRITEFUNCTION => static function ($ch, $data) use (&$started, $helper) {
            if (!$started) {
                $code = (int) curl_getinfo($ch, CURLINFO_HTTP_CODE);
                if ($code !== 200) {
                    return 0;
                }
                header('Content-Type: application/octet-stream');
                header('Content-Disposition: attachment; filename="' . $helper['name'] . '"');
                header('Cache-Control: no-store');
                header('X-Content-Type-Options: nosniff');
                $started = true;
            }
            echo $data;
            return strlen($data);
        },
    ]);
    $ok = curl_exec($ch);
    curl_close($ch);

    if ($started) {
        exit;
    }

    redirect_to('/remote/?error=notfound');
}

function lookup_session(string $guestBase, string $code): ?string
{
    $payload = json_encode([
        [
            'GuestSessionInfo' => [
                'sessionCodes' => [$code],
                'sessionIDs' => [],
            ],
        ],
        0,
    ], JSON_UNESCAPED_SLASHES);

    $url = $guestBase . 'Services/PageService.ashx/GetLiveData';
    $body = false;

    if (function_exists('curl_init')) {
        $ch = curl_init($url);
        curl_setopt_array($ch, [
            CURLOPT_POST => true,
            CURLOPT_HTTPHEADER => ['Content-Type: application/json'],
            CURLOPT_POSTFIELDS => $payload,
            CURLOPT_RETURNTRANSFER => true,
            CURLOPT_CONNECTTIMEOUT => 6,
            CURLOPT_TIMEOUT => 8,
        ]);
        $body = curl_exec($ch);
        curl_close($ch);
    } else {
        $context = stream_context_create([
            'http' => [
                'method' => 'POST',
                'header' => "Content-Type: application/json\r\n",
                'content' => $payload,
                'timeout' => 8,
                'ignore_errors' => true,
            ],
        ]);
        $body = @file_get_contents($url, false, $context);
    }

    $data = json_decode(is_string($body) ? $body : '', true);
    $sessions = $data['ResponseInfoMap']['GuestSessionInfo']['Sessions'] ?? [];
    foreach ($sessions as $session) {
        $sessionCode = (string) ($session['Code'] ?? $session['code'] ?? '');
        $id = $session['SessionID'] ?? $session['sessionID'] ?? null;
        if ($id && $sessionCode !== '' && strcasecmp($sessionCode, $code) === 0) {
            return (string) $id;
        }
    }
    if (count($sessions) === 1) {
        $only = $sessions[0];
        if (isset($only['SessionID'])) {
            return (string) $only['SessionID'];
        }
        if (isset($only['sessionID'])) {
            return (string) $only['sessionID'];
        }
    }
    return null;
}

$raw = trim((string) ($_POST['Code'] ?? $_GET['Code'] ?? ''));
if ($raw === '') {
    redirect_to('/remote/?error=missing');
}

if (preg_match('/^[0-9a-f]{8}-[0-9a-f]{4}-[0-9a-f]{4}-[0-9a-f]{4}-[0-9a-f]{12}$/i', $raw)) {
    send_helper($guestBase, $raw);
}

if (!preg_match('/^[A-Za-z0-9]{3,32}$/', $raw)) {
    redirect_to('/remote/?error=invalid');
}

$sessionId = lookup_session($guestBase, $raw);
if ($sessionId) {
    send_helper($guestBase, $sessionId);
}

redirect_to('/remote/?error=notfound');
