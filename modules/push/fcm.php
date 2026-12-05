<?php
/**
 * Instant alerts for the Android app through Firebase Cloud Messaging (Part 135).
 * Needs a Firebase service-account key: config/fcm.local.php (made by the deploy workflow from the GitHub secret
 * EXPENSEFLOW_FCM_SERVICE_ACCOUNT) or the same JSON in that environment variable. Without it everything here is a quiet no-op
 * and the app keeps using its 15-minute check. EXPENSEFLOW_FCM_SINK=<file> writes the request there instead of calling Google (tests).
 */

/** The service account (project_id, client_email, private_key) or null when FCM is not set up. */
function fcm_account(): ?array
{
    static $acct = false;
    if ($acct !== false) {
        return $acct;
    }
    $acct = null;
    $a = null;
    $file = __DIR__ . '/../../config/fcm.local.php';
    if (is_file($file)) {
        $a = require $file;
    } elseif (($env = getenv('EXPENSEFLOW_FCM_SERVICE_ACCOUNT')) !== false && $env !== '') {
        $a = json_decode($env, true);
    }
    if (is_array($a) && !empty($a['project_id']) && !empty($a['client_email']) && !empty($a['private_key'])) {
        $acct = ['project_id' => (string) $a['project_id'], 'client_email' => (string) $a['client_email'], 'private_key' => (string) $a['private_key']];
    }
    return $acct;
}

function fcm_ready(): bool
{
    return fcm_account() !== null;
}

function fcm_b64u(string $s): string
{
    return rtrim(strtr(base64_encode($s), '+/', '-_'), '=');
}

/** Signed JWT (RS256) that Google exchanges for a short-lived access token. */
function fcm_jwt(array $acct, int $now): string
{
    $h = fcm_b64u(json_encode(['alg' => 'RS256', 'typ' => 'JWT']));
    $c = fcm_b64u(json_encode(['iss' => $acct['client_email'], 'scope' => 'https://www.googleapis.com/auth/firebase.messaging', 'aud' => 'https://oauth2.googleapis.com/token', 'iat' => $now, 'exp' => $now + 3600]));
    $sig = '';
    if (!openssl_sign("$h.$c", $sig, $acct['private_key'], OPENSSL_ALGO_SHA256)) {
        throw new RuntimeException('Could not sign the Firebase token request.');
    }
    return "$h.$c." . fcm_b64u($sig);
}

/** Access token, cached in storage/ until shortly before it expires. */
function fcm_access_token(array $acct): ?string
{
    $cache = __DIR__ . '/../../storage/fcm_token.json';
    $c = is_file($cache) ? json_decode((string) @file_get_contents($cache), true) : null;
    if (is_array($c) && ($c['exp'] ?? 0) > time() + 120 && !empty($c['token']) && ($c['project'] ?? '') === $acct['project_id']) {
        return (string) $c['token'];
    }
    $ch = curl_init('https://oauth2.googleapis.com/token');
    curl_setopt_array($ch, [CURLOPT_POST => true, CURLOPT_RETURNTRANSFER => true, CURLOPT_CONNECTTIMEOUT => 3, CURLOPT_TIMEOUT => 6, CURLOPT_PROTOCOLS => CURLPROTO_HTTPS,
        CURLOPT_POSTFIELDS => http_build_query(['grant_type' => 'urn:ietf:params:oauth:grant-type:jwt-bearer', 'assertion' => fcm_jwt($acct, time())])]);
    $res = curl_exec($ch);
    $code = (int) curl_getinfo($ch, CURLINFO_HTTP_CODE);
    if ($res === false || $code !== 200) {
        $GLOBALS['__fcm_err'] = 'token ' . $code . ' ' . substr((string) curl_error($ch), 0, 80);
        curl_close($ch);
        return null;
    }
    curl_close($ch);
    $j = json_decode((string) $res, true);
    if (!is_array($j) || empty($j['access_token'])) {
        return null;
    }
    @file_put_contents($cache, json_encode(['token' => $j['access_token'], 'exp' => time() + (int) ($j['expires_in'] ?? 3600), 'project' => $acct['project_id']]), LOCK_EX);
    return (string) $j['access_token'];
}

/** Sends one data message to one phone. Returns 'ok', 'gone' (token no longer valid) or 'fail'. */
function fcm_send(string $deviceToken, array $data): string
{
    $acct = fcm_account();
    if (!$acct) {
        return 'fail';
    }
    $body = json_encode(['message' => ['token' => $deviceToken, 'data' => array_map('strval', $data), 'android' => ['priority' => 'HIGH', 'ttl' => '86400s']]], JSON_UNESCAPED_UNICODE);
    if (($sink = getenv('EXPENSEFLOW_FCM_SINK')) !== false && $sink !== '') {
        file_put_contents($sink, $body . "\n", FILE_APPEND);
        return 'ok';
    }
    $tok = fcm_access_token($acct);
    if ($tok === null) {
        return 'fail';
    }
    $ch = curl_init('https://fcm.googleapis.com/v1/projects/' . rawurlencode($acct['project_id']) . '/messages:send');
    curl_setopt_array($ch, [CURLOPT_POST => true, CURLOPT_POSTFIELDS => $body, CURLOPT_RETURNTRANSFER => true, CURLOPT_CONNECTTIMEOUT => 3, CURLOPT_TIMEOUT => 6, CURLOPT_PROTOCOLS => CURLPROTO_HTTPS,
        CURLOPT_HTTPHEADER => ['Authorization: Bearer ' . $tok, 'Content-Type: application/json']]);
    $res = (string) curl_exec($ch);
    $code = (int) curl_getinfo($ch, CURLINFO_HTTP_CODE);
    if ($code === 0) {
        $GLOBALS['__fcm_err'] = 'send ' . substr((string) curl_error($ch), 0, 80);
    }
    curl_close($ch);
    if ($code >= 200 && $code < 300) {
        return 'ok';
    }
    if ($code === 404 || ($code === 400 && stripos($res, 'INVALID_ARGUMENT') !== false) || stripos($res, 'UNREGISTERED') !== false) {
        return 'gone';
    }
    if ($code === 401) {
        @unlink(__DIR__ . '/../../storage/fcm_token.json');
    }
    return 'fail';
}

/** Sends the queued inbox items ([userId, inboxId, title, body, url]) to every phone of those people that has a Firebase token. Never throws. */
function fcm_deliver(PDO $conn, array $items): void
{
    try {
        if (!$items || !fcm_ready()) {
            return;
        }
        $byUser = [];
        foreach ($items as $it) {
            $byUser[(int) $it[0]][] = $it;
        }
        $q = $conn->prepare('SELECT id, fcm_token FROM app_devices WHERE user_id = ? AND fcm_token IS NOT NULL');
        foreach ($byUser as $uid => $list) {
            $q->execute([$uid]);
            foreach ($q->fetchAll(PDO::FETCH_ASSOC) as $d) {
                foreach ($list as $it) {
                    $r = fcm_send((string) $d['fcm_token'], ['id' => $it[1], 'title' => $it[2], 'body' => $it[3], 'url' => $it[4]]);
                    if ($r === 'gone') {
                        $conn->prepare('UPDATE app_devices SET fcm_token = NULL WHERE id = ?')->execute([(int) $d['id']]);
                        break;
                    }
                }
            }
        }
    } catch (Throwable $e) {
        error_log('ExpenseFlow FCM delivery failed: ' . $e->getMessage());
    }
}

/** Remembers a phone's Firebase token (one token belongs to one phone). */
function fcm_save_token(PDO $conn, int $deviceId, string $token): bool
{
    if (!preg_match('/^[A-Za-z0-9_:\-]{20,255}$/', $token)) {
        return false;
    }
    $conn->prepare('UPDATE app_devices SET fcm_token = NULL WHERE fcm_token = ? AND id <> ?')->execute([$token, $deviceId]);
    $conn->prepare('UPDATE app_devices SET fcm_token = ? WHERE id = ?')->execute([$token, $deviceId]);
    return true;
}
