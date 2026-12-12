<?php
// LFスタイルマップの回答を受け取り、同じ階層の json/<YYYY-MM-DD>/<id>.json に1回答1ファイルで保存する。
// 日付は受け取った時点の日本時間。json/ 直下の古い形式のファイルには触れない。
// PHP 7.4 以上。外部ライブラリは使わない。

ini_set('display_errors', '0');

const MAX_BODY = 8192;   // 本文の上限（バイト）
const MAX_FILES = 1000;  // 日付フォルダごとに溜める回答の上限（件）
const DATE_DIR_GLOB = '[0-9][0-9][0-9][0-9]-[0-9][0-9]-[0-9][0-9]'; // 日付フォルダの名前の形

function respond($status, $error = null)
{
    http_response_code($status);
    header('Content-Type: application/json; charset=utf-8');
    header('Cache-Control: no-store');
    echo $error === null ? '{"ok":true}' : json_encode(['ok' => false, 'error' => $error]);
    exit;
}

if (($_SERVER['REQUEST_METHOD'] ?? '') !== 'POST') {
    header('Allow: POST');
    respond(405, 'method not allowed');
}

// 別のホストのページからの送信は受け付けない（CORS ヘッダは返さない）
$origin = $_SERVER['HTTP_ORIGIN'] ?? null;
if ($origin !== null) {
    $o = parse_url($origin);
    $originHost = isset($o['host']) ? strtolower($o['host'] . (isset($o['port']) ? ':' . $o['port'] : '')) : '';
    $host = strtolower($_SERVER['HTTP_HOST'] ?? '');
    if ($originHost === '' || $originHost !== $host) {
        respond(403, 'forbidden origin');
    }
}

if ((int)($_SERVER['CONTENT_LENGTH'] ?? 0) > MAX_BODY) {
    respond(413, 'body too large');
}
$in = fopen('php://input', 'rb');
$raw = $in ? stream_get_contents($in, MAX_BODY + 1) : false;
if ($raw === false) {
    respond(400, 'unreadable body');
}
if (strlen($raw) > MAX_BODY) {
    respond(413, 'body too large');
}

$data = json_decode($raw, true);
if (!is_array($data)) {
    respond(400, 'invalid json');
}

// ---- 形の確認 ----
const HEX32 = '/^[0-9a-f]{32}$/';
const TYPE_CODE = '/^[A-D][1-4]$/';
const RESULT_CODE = '/^[0-9A-HJKMNP-TV-Z]{4}-[0-5A-F]{4}(-[1-9A-F])?$/';
const LENS_KEYS = ['t', 's', 'w', 'n'];

function has_exact_keys($v, array $keys)
{
    if (!is_array($v) || count($v) !== count($keys)) {
        return false;
    }
    foreach ($keys as $k) {
        if (!array_key_exists($k, $v)) {
            return false;
        }
    }
    return true;
}

function matches($v, $pattern)
{
    return is_string($v) && preg_match($pattern, $v) === 1;
}

function valid_lens_map($v, callable $ok)
{
    if (!has_exact_keys($v, LENS_KEYS)) {
        return false;
    }
    foreach (LENS_KEYS as $k) {
        if (!$ok($v[$k])) {
            return false;
        }
    }
    return true;
}

function question_keys()
{
    $keys = [];
    foreach (LENS_KEYS as $k) {
        for ($i = 1; $i <= 5; $i++) {
            $keys[] = $k . $i; // t1〜t5, s1〜s5, w1〜w5, n1〜n5
        }
    }
    return $keys;
}

function valid($d)
{
    $top = ['id', 'device', 'version', 'answeredAt', 'answers', 'base', 'baseCode', 'selfAdjusted', 'selfCode', 'aspiration', 'aspirationCode', 'resultCode'];
    // questionsVersion は省いてよい（古い index.html からの送信を受け付けるため）。あれば 1〜9999 の整数
    if (is_array($d) && array_key_exists('questionsVersion', $d)) {
        $qv = $d['questionsVersion'];
        if (!is_int($qv) || $qv < 1 || $qv > 9999) {
            return false;
        }
        $top[] = 'questionsVersion';
    }
    if (!has_exact_keys($d, $top)) {
        return false; // 余分なキー・足りないキーは 400
    }
    if (!matches($d['id'], HEX32)) {
        return false;
    }
    if ($d['device'] !== null && !matches($d['device'], HEX32)) {
        return false;
    }
    if (!is_int($d['version'])) {
        return false;
    }
    $at = $d['answeredAt'];
    if (!is_string($at) || $at === '' || strlen($at) > 40 || strtotime($at) === false) {
        return false;
    }

    $qKeys = question_keys();
    if (!has_exact_keys($d['answers'], $qKeys)) {
        return false;
    }
    foreach ($qKeys as $k) {
        if ($d['answers'][$k] !== 'a' && $d['answers'][$k] !== 'b') {
            return false;
        }
    }

    $isPct = function ($v) {
        return is_int($v) && in_array($v, [0, 20, 40, 60, 80, 100], true);
    };
    if (!valid_lens_map($d['base'], $isPct) || !valid_lens_map($d['aspiration'], $isPct)) {
        return false;
    }
    if (!valid_lens_map($d['selfAdjusted'], 'is_bool')) {
        return false;
    }

    foreach (['baseCode', 'selfCode', 'aspirationCode'] as $k) {
        if (!matches($d[$k], TYPE_CODE)) {
            return false;
        }
    }
    return matches($d['resultCode'], RESULT_CODE);
}

if (!valid($data)) {
    respond(400, 'invalid data');
}

// 確かめた項目だけで組み直す（受け取った本文はそのまま書かない）
$pick = function (array $src, array $keys) {
    $out = [];
    foreach ($keys as $k) {
        $out[$k] = $src[$k];
    }
    return $out;
};
$record = [
    'id' => $data['id'],
    'device' => $data['device'],
    'version' => $data['version'],
    'questionsVersion' => $data['questionsVersion'] ?? null, // 古い index.html からの送信では null
    'answeredAt' => $data['answeredAt'],
    'receivedAt' => null, // 保存の直前に日本時間で入れる
    'answers' => $pick($data['answers'], question_keys()),
    'base' => $pick($data['base'], LENS_KEYS),
    'baseCode' => $data['baseCode'],
    'selfAdjusted' => $pick($data['selfAdjusted'], LENS_KEYS),
    'selfCode' => $data['selfCode'],
    'aspiration' => $pick($data['aspiration'], LENS_KEYS),
    'aspirationCode' => $data['aspirationCode'],
    'resultCode' => $data['resultCode'],
];

// ---- 保存 ----
// サーバの既定のタイムゾーンに頼らず日本時間で決める。フォルダ名と receivedAt は同じ時刻から作る
$now = new DateTimeImmutable('now', new DateTimeZone('Asia/Tokyo'));
$record['receivedAt'] = $now->format('Y-m-d\TH:i:sP');

$dir = __DIR__ . '/json';
if (!is_dir($dir) && !@mkdir($dir, 0755, true) && !is_dir($dir)) {
    respond(500, 'cannot create folder');
}

// 同じ id がどこかの日付フォルダにあれば、それを上書きする
$existing = glob($dir . '/' . DATE_DIR_GLOB . '/' . $record['id'] . '.json');
if ($existing === false) {
    respond(500, 'cannot read folder');
}
if (count($existing) > 0) {
    $path = $existing[0];
    $dayDir = dirname($path);
} else {
    $dayDir = $dir . '/' . $now->format('Y-m-d');
    $path = $dayDir . '/' . $record['id'] . '.json';
    if (is_dir($dayDir)) {
        $files = glob($dayDir . '/*.json');
        if ($files === false || count($files) >= MAX_FILES) {
            respond(507, 'storage full');
        }
    } elseif (!@mkdir($dayDir, 0755) && !is_dir($dayDir)) {
        respond(500, 'cannot create folder');
    }
}

$json = json_encode($record, JSON_PRETTY_PRINT | JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES);
if ($json === false) {
    respond(500, 'cannot encode');
}
try {
    $tmp = $dayDir . '/.' . $record['id'] . '.' . bin2hex(random_bytes(4)) . '.tmp';
} catch (Exception $e) {
    respond(500, 'cannot write');
}
if (@file_put_contents($tmp, $json . "\n", LOCK_EX) === false || !@rename($tmp, $path)) {
    @unlink($tmp);
    respond(500, 'cannot write');
}

respond(200);
