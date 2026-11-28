<?php
/**
 * 攒钱计划 · 同步接口（零配置版）
 *
 * 特点：上传即用，不需要改 Nginx / Apache 任何配置。
 *   数据文件是 data/store_xxxx.php，文件第一行是 <?php exit; ?>，
 *   即使有人直接在浏览器里猜到了文件名，也只会被 PHP 执行成空白页，拿不到内容。
 *
 * 接口（POST，action 也可用 GET）：
 *   action=ping  探活
 *   action=load  读取：{ok, rev, updatedAt, data}
 *   action=save  保存：data=<JSON>&baseRev=<版本号>；版本号不符返回 409
 */

declare(strict_types=1);

ini_set('display_errors', '0');
ini_set('log_errors', '1');
error_reporting(E_ALL);

header('Content-Type: application/json; charset=utf-8');
header('Cache-Control: no-store, no-cache, must-revalidate');
header('X-Content-Type-Options: nosniff');

define('GUARD', "<?php exit; ?>\n");

$CFG = array();
if (is_file(__DIR__ . '/config.php')) {
    $loaded = require __DIR__ . '/config.php';
    if (is_array($loaded)) {
        $CFG = $loaded;
    }
}

$ACCESS_CODE = (string) ($CFG['access_code'] ?? '');
$DATA_DIR    = (string) ($CFG['data_dir'] ?? (__DIR__ . '/data'));
$MAX_BYTES   = (int) ($CFG['max_bytes'] ?? 4194304);
$KEEP_BACKUP = (int) ($CFG['keep_backups'] ?? 20);

function respond(array $payload, int $status = 200): void
{
    http_response_code($status);
    echo json_encode($payload, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES);
    exit;
}

function fail(string $error, int $status = 400, array $extra = array()): void
{
    respond(array_merge(array('ok' => false, 'error' => $error), $extra), $status);
}

register_shutdown_function(function (): void {
    $e = error_get_last();
    if ($e !== null && in_array($e['type'], array(E_ERROR, E_PARSE, E_CORE_ERROR, E_COMPILE_ERROR), true)) {
        if (!headers_sent()) {
            http_response_code(500);
            header('Content-Type: application/json; charset=utf-8');
        }
        echo json_encode(array('ok' => false, 'error' => 'server_error'), JSON_UNESCAPED_UNICODE);
    }
});

function param(string $name, string $default = ''): string
{
    if (isset($_POST[$name]) && is_string($_POST[$name])) {
        return $_POST[$name];
    }
    if (isset($_GET[$name]) && is_string($_GET[$name])) {
        return $_GET[$name];
    }
    return $default;
}

function header_code(): string
{
    foreach (array('HTTP_X_ACCESS_CODE', 'REDIRECT_HTTP_X_ACCESS_CODE') as $k) {
        if (isset($_SERVER[$k])) {
            return (string) $_SERVER[$k];
        }
    }
    return '';
}

function ensure_dir(string $dir): bool
{
    if (!is_dir($dir)) {
        @mkdir($dir, 0755, true);
    }
    return is_dir($dir) && is_writable($dir);
}

/** 去掉文件开头的 <?php exit; ?> 保护头 */
function strip_guard(string $raw): string
{
    if (strncmp($raw, '<?php', 5) === 0) {
        $p = strpos($raw, "\n");
        return $p === false ? '' : substr($raw, $p + 1);
    }
    return $raw;
}

function salt_for(string $dir): string
{
    $file   = $dir . '/.salt.php';
    $legacy = $dir . '/.salt';

    if (is_file($file)) {
        $s = trim(strip_guard((string) @file_get_contents($file)));
        if (strlen($s) >= 16) {
            return $s;
        }
    }
    // 兼容上一版留下的明文 .salt，读出来后立刻搬进带保护头的新文件
    if (is_file($legacy)) {
        $s = trim((string) @file_get_contents($legacy));
        if (strlen($s) >= 16) {
            @file_put_contents($file, GUARD . $s, LOCK_EX);
            @chmod($file, 0644);
            @unlink($legacy);
            return $s;
        }
    }

    $s = bin2hex(random_bytes(16));
    @file_put_contents($file, GUARD . $s, LOCK_EX);
    @chmod($file, 0644);
    return $s;
}

/** 同步码 → 文件路径（盐派生，无法从文件名反推同步码） */
function store_path(string $dir, string $code): string
{
    $salt = salt_for($dir);
    return $dir . '/store_' . substr(hash('sha256', $salt . '|' . $code), 0, 20) . '.php';
}

function legacy_path(string $phpFile): string
{
    return substr($phpFile, 0, -4) . '.json';
}

/* ---------- 账本密码 ----------
 * 同步码只是「账本名字」，谁都能自己起一个。密码哈希单独存一个文件，
 * 没有密码（或密码不对）就读写不了这本账，避免两个人撞码后互相看到数据。
 */
function lock_path(string $dir, string $code): string
{
    $salt = salt_for($dir);
    return $dir . '/key_' . substr(hash('sha256', $salt . '|lock|' . $code), 0, 20) . '.php';
}

function read_lock_hash(string $file): string
{
    if (!is_file($file)) {
        return '';
    }
    $o = json_decode(strip_guard((string) @file_get_contents($file)), true);
    return is_array($o) && isset($o['h']) ? (string) $o['h'] : '';
}

function hash_lock(string $pwd): string
{
    return hash_pbkdf2('sha256', $pwd, 'saving-plan-lock-v1', 12000, 32, true);
}

function check_lock(string $dir, string $code, string $given): string
{
    $stored = read_lock_hash(lock_path($dir, $code));
    if ($stored === '') {
        return '';
    }
    if ($given === '' || !hash_equals($stored, base64_encode(hash_lock($given)))) {
        return 'locked';
    }
    return '';
}

/** 第一次给这本账上锁；已有锁时必须先解锁 */
function set_lock(string $dir, string $code, string $pwd): string
{
    $file   = lock_path($dir, $code);
    $stored = read_lock_hash($file);
    if ($stored !== '') {
        return hash_equals($stored, base64_encode(hash_lock($pwd))) ? '' : 'locked';
    }
    $payload = json_encode(array('h' => base64_encode(hash_lock($pwd)), 't' => time()));
    return write_atomic($file, (string) $payload) ? '' : 'write_failed';
}

function write_atomic(string $file, string $json): bool
{
    $tmp = dirname($file) . '/.tmp_' . bin2hex(random_bytes(6)) . '.php';
    if (@file_put_contents($tmp, GUARD . $json, LOCK_EX) === false) {
        @unlink($tmp);
        return false;
    }
    @chmod($tmp, 0644);
    if (!@rename($tmp, $file)) {
        @unlink($tmp);
        return false;
    }
    return true;
}

function read_store(string $file): array
{
    $empty = array('rev' => 0, 'updatedAt' => 0, 'data' => null);
    $obj = null;

    if (is_file($file)) {
        $obj = json_decode(strip_guard((string) @file_get_contents($file)), true);
    } else {
        // 兼容旧版 .json：读出来之后立刻迁移成 .php 并删掉明文文件
        $legacy = legacy_path($file);
        if (is_file($legacy)) {
            $obj = json_decode(strip_guard((string) @file_get_contents($legacy)), true);
            if (is_array($obj) && write_atomic($file, json_encode($obj, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES))) {
                @unlink($legacy);
            }
        }
    }

    if (!is_array($obj)) {
        return $empty;
    }
    return array(
        'rev'       => (int) ($obj['rev'] ?? 0),
        'updatedAt' => (int) ($obj['updatedAt'] ?? 0),
        'data'      => $obj['data'] ?? null,
    );
}

function prune_backups(string $dir, string $base, int $keep): void
{
    if ($keep <= 0) {
        return;
    }
    $files = glob($dir . '/backups/' . $base . '_*.php');
    if (!is_array($files) || count($files) <= $keep) {
        return;
    }
    sort($files);
    foreach (array_slice($files, 0, count($files) - $keep) as $f) {
        @unlink($f);
    }
}

function clean_code(string $code): string
{
    $code = substr((string) preg_replace('/[^A-Za-z0-9_\-]/', '', $code), 0, 40);
    return $code === '' ? 'default' : $code;
}

$action = param('action', 'ping');

if ($ACCESS_CODE !== '') {
    $given = header_code() !== '' ? header_code() : param('pass');
    if (!hash_equals($ACCESS_CODE, $given)) {
        fail('bad_code', 401);
    }
}

if (!ensure_dir($DATA_DIR)) {
    fail('data_dir_not_writable', 500);
}

/* ---------- 探活 ---------- */
if ($action === 'ping' || $action === '') {
    $probe    = $DATA_DIR . '/.probe.php';
    $writable = @file_put_contents($probe, GUARD . 'ok', LOCK_EX) !== false;
    if ($writable) {
        @unlink($probe);
    }
    $pingCode   = clean_code(param('code', ''));
    $pingLocked = ($pingCode !== '' && read_lock_hash(lock_path($DATA_DIR, $pingCode)) !== '');
    respond(array(
        'ok'        => true,
        'action'    => 'ping',
        'php'       => PHP_VERSION,
        'writable'  => $writable,
        'need_code' => $ACCESS_CODE !== '',
        'locked'    => $pingLocked ? 1 : 0,
        'guard'     => 'php',
        'auto'      => 1,
        'time'      => time(),
    ));
}

/* ---------- 读取 ---------- */
if ($action === 'load') {
    $code  = clean_code(param('code', 'default'));
    $lockE = check_lock($DATA_DIR, $code, (string) param('lock', ''));
    if ($lockE === 'locked') {
        fail('locked', 423);
    }
    $store = read_store(store_path($DATA_DIR, $code));
    respond(array(
        'ok'        => true,
        'action'    => 'load',
        'code'      => $code,
        'locked'    => read_lock_hash(lock_path($DATA_DIR, $code)) !== '' ? 1 : 0,
        'rev'       => (int) $store['rev'],
        'updatedAt' => (int) $store['updatedAt'],
        'data'      => $store['data'],
    ));
}

/* ---------- 上锁（第一次设置账本密码） ---------- */
if ($action === 'setlock') {
    if (($_SERVER['REQUEST_METHOD'] ?? 'GET') !== 'POST') {
        fail('method_not_allowed', 405);
    }
    $code = clean_code(param('code', 'default'));
    $pwd  = (string) param('lock', '');
    if ($pwd === '' || strlen($pwd) < 4) {
        fail('bad_lock');
    }
    $err = set_lock($DATA_DIR, $code, $pwd);
    if ($err === 'locked') {
        fail('locked', 423);
    }
    if ($err !== '') {
        fail($err, 500);
    }
    respond(array('ok' => true, 'action' => 'setlock', 'code' => $code, 'locked' => 1));
}

/* ---------- 解锁（清空账本密码） ---------- */
if ($action === 'unlock') {
    if (($_SERVER['REQUEST_METHOD'] ?? 'GET') !== 'POST') {
        fail('method_not_allowed', 405);
    }
    $code   = clean_code(param('code', 'default'));
    $file   = lock_path($DATA_DIR, $code);
    $stored = read_lock_hash($file);
    $given  = (string) param('lock', '');
    if ($stored !== '' && !hash_equals($stored, base64_encode(hash_lock($given)))) {
        fail('locked', 423);
    }
    if (is_file($file)) {
        @unlink($file);
    }
    respond(array('ok' => true, 'action' => 'unlock', 'code' => $code));
}

/* ---------- 保存 ---------- */
if ($action === 'save') {
    if (($_SERVER['REQUEST_METHOD'] ?? 'GET') !== 'POST') {
        fail('method_not_allowed', 405);
    }

    $code = clean_code(param('code', 'default'));
    $raw  = param('data');
    if ($raw === '') {
        fail('empty_data');
    }
    if (strlen($raw) > $MAX_BYTES) {
        fail('too_large', 413);
    }
    $data = json_decode($raw, true);
    if (!is_array($data)) {
        fail('bad_json');
    }
    if (!isset($data['expense']) || !isset($data['income'])) {
        fail('bad_schema');
    }

    /* 已有密码的账本，必须带对密码才能写入 */
    $lockErr = check_lock($DATA_DIR, $code, (string) param('lock', ''));
    if ($lockErr === 'locked') {
        fail('locked', 423);
    }

    $file   = store_path($DATA_DIR, $code);
    $base   = basename($file, '.php');
    $lockFp = @fopen($DATA_DIR . '/.lock', 'c');
    if ($lockFp === false) {
        fail('lock_failed', 500);
    }
    if (!flock($lockFp, LOCK_EX)) {
        fclose($lockFp);
        fail('lock_failed', 500);
    }

    $current = read_store($file);
    $baseRev = param('baseRev', '-1');
    if ($baseRev !== '' && (int) $baseRev !== (int) $current['rev']) {
        flock($lockFp, LOCK_UN);
        fclose($lockFp);
        respond(array(
            'ok'        => false,
            'error'     => 'conflict',
            'rev'       => (int) $current['rev'],
            'updatedAt' => (int) $current['updatedAt'],
        ), 409);
    }

    if (is_file($file)) {
        $bakDir = $DATA_DIR . '/backups';
        if (ensure_dir($bakDir)) {
            @copy($file, $bakDir . '/' . $base . '_' . $current['rev'] . '_' . time() . '.php');
            prune_backups($DATA_DIR, $base, $KEEP_BACKUP);
        }
    }

    $newRev = (int) $current['rev'] + 1;
    $now    = time();
    $json   = json_encode(
        array('rev' => $newRev, 'updatedAt' => $now, 'data' => $data),
        JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES
    );
    $ok = write_atomic($file, $json);

    flock($lockFp, LOCK_UN);
    fclose($lockFp);

    if (!$ok) {
        fail('write_failed', 500);
    }

    respond(array(
        'ok'        => true,
        'action'    => 'save',
        'rev'       => $newRev,
        'updatedAt' => $now,
        'size'      => strlen($json),
    ));
}

fail('unknown_action', 400);
