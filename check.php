<?php
/**
 * 攒钱计划 · 部署自检页
 * 上传到站点根目录后访问 https://你的域名/check.php，看完结果可以删掉。
 * 只做只读检查 + 一次临时文件写入测试，不改动任何数据。
 */

declare(strict_types=1);

ini_set('display_errors', '1');
error_reporting(E_ALL);

$checks = array();
function add(string $name, bool $ok, string $detail = '', string $fix = '', bool $warn = false): void
{
    global $checks;
    $checks[] = array('name' => $name, 'ok' => $ok, 'detail' => $detail, 'fix' => $fix,
        'warn' => $ok ? false : $warn);
}

$root = __DIR__;
$dir  = rtrim(str_replace('\\', '/', dirname($_SERVER['SCRIPT_NAME'] ?? '/')), '/');

// ---------- 1. 运行环境 ----------
$phpOk = version_compare(PHP_VERSION, '7.4.0', '>=');
add('PHP 版本', $phpOk, PHP_VERSION,
    '版本过低。宝塔 → 网站 → 站点设置 → PHP 版本，改成 8.0 / 8.1 / 8.2。');

$sapi = PHP_SAPI;
add('PHP 已启用（不是纯静态站点）', preg_match('/fpm|cgi|apache|cli-server|litespeed/i', $sapi) === 1,
    'SAPI: ' . $sapi,
    '说明站点被当成纯静态处理了。宝塔 → 网站 → 站点设置 → PHP 版本，选一个 PHP 版本（不能是「纯静态」）。');

$hasJson = function_exists('json_encode') && function_exists('json_decode');
add('JSON 扩展', $hasJson, $hasJson ? '可用' : '缺失',
    '在宝塔 → 软件商店 → PHP 设置里安装 / 启用 json 扩展。');

$hasRand = function_exists('random_bytes');
add('random_bytes 可用', $hasRand, $hasRand ? '可用' : '缺失',
    'PHP 7 以上才支持，升级 PHP 版本。');

// ---------- 2. 文件是否就位 ----------
foreach (array('index.html', 'api.php', 'config.php') as $f) {
    $p = $root . '/' . $f;
    add('文件 ' . $f, is_file($p), is_file($p) ? '存在' : '缺失',
        '解压时多半多套了一层文件夹。' . $f . ' 必须和本页在同一层（站点根目录）。');
}

// ---------- 3. 数据目录 ----------
$dataDir = $root . '/data';
$cfgFile = $root . '/config.php';
$cfg = array();
if (is_file($cfgFile)) {
    $tmp = @include $cfgFile;
    if (is_array($tmp)) {
        $cfg = $tmp;
    }
}
if (!empty($cfg['data_dir'])) {
    $dataDir = (string) $cfg['data_dir'];
}
$dirShown = $dataDir;
$exists = is_dir($dataDir);
if (!$exists) {
    @mkdir($dataDir, 0755, true);
    $exists = is_dir($dataDir);
}
add('数据目录存在', $exists, $dirShown,
    '手动在站点根目录新建 data 文件夹，权限 755、所有者 www。');

$writable = false;
if ($exists) {
    $probe = $dataDir . '/.check_' . bin2hex(random_bytes(4));
    $writable = @file_put_contents($probe, 'ok') !== false;
    if ($writable) {
        @unlink($probe);
    }
}
add('数据目录可写', $writable, $writable ? '可以写入' : '不可写',
    '宝塔 → 文件 → 右键 data 目录 → 权限：755，所有者 www；或整站执行 chown -R www:www。');

// ---------- 4. 整站口令（网页端已移除这一栏，建议留空） ----------
$needCode = !empty($cfg['access_code']);
if ($needCode) {
    add('整站口令 access_code', false, '已设置 —— 网页端不再提供输入框，会导致同步失败',
        '打开 config.php，把 access_code 改回 \'\' 保存。账本安全靠「账本密码」，不需要这一项。', true);
} else {
    add('整站口令 access_code', true, '未设置（推荐，网页端已取消这一栏）',
        '保持留空即可；想给账本上锁请用页面里的「账本密码」。');
}

// ---------- 5. 自己请求一次接口 ----------
$host = $_SERVER['HTTP_HOST'] ?? '';
$https = (!empty($_SERVER['HTTPS']) && strtolower((string) $_SERVER['HTTPS']) !== 'off')
    || (($_SERVER['HTTP_X_FORWARDED_PROTO'] ?? '') === 'https');
$selfUrl = ($https ? 'https' : 'http') . '://' . $host . $dir . '/api.php?action=ping';

$respCode = 0;
$respBody = '';
$curlOk = function_exists('curl_init');
if ($host !== '') {
    if ($curlOk) {
        $ch = curl_init($selfUrl);
        curl_setopt_array($ch, array(
            CURLOPT_RETURNTRANSFER => true,
            CURLOPT_TIMEOUT => 6,
            CURLOPT_CONNECTTIMEOUT => 4,
            CURLOPT_SSL_VERIFYPEER => false,
            CURLOPT_SSL_VERIFYHOST => 0,
        ));
        $respBody = (string) curl_exec($ch);
        $respCode = (int) curl_getinfo($ch, CURLINFO_HTTP_CODE);
        curl_close($ch);
    } else {
        $ctx = stream_context_create(array('http' => array('timeout' => 6, 'ignore_errors' => true)));
        $respBody = (string) @file_get_contents($selfUrl, false, $ctx);
        if (isset($http_response_header[0]) && preg_match('/\s(\d{3})\s/', $http_response_header[0], $m)) {
            $respCode = (int) $m[1];
        }
    }
}

if ($host === '') {
    add('接口自测', false, '没有拿到域名信息（CLI 运行？）', '用浏览器访问本页，不要用命令行。', true);
} elseif ($respCode === 0) {
    add('接口自测', false, '服务器自己请求自己没拿到响应（部分环境禁止回环请求）',
        '不一定是问题：直接在浏览器打开 ' . $selfUrl . ' ，能返回 {"ok":true,...} 就说明接口正常，可以忽略本条。', true);
} elseif ($respCode === 403) {
    add('接口自测', false, 'HTTP 403 被拒绝',
        '站点安全配置或防火墙拦截了 api.php，检查宝塔的 Nginx 防火墙 / 安全规则。');
} elseif ($respCode === 404) {
    add('接口自测', false, 'HTTP 404 找不到 api.php',
        'api.php 不在站点根目录，或访问的不是这个站点（没绑域名、用 IP 访问到了默认站点）。');
} elseif ($respCode >= 500) {
    add('接口自测', false, 'HTTP ' . $respCode . ' 服务器错误',
        '看宝塔 → 网站 → 日志，一般是 PHP 版本太低或文件权限不对。');
} else {
    $json = json_decode($respBody, true);
    $ok = is_array($json) && !empty($json['ok']) && ($json['action'] ?? '') === 'ping';
    add('接口自测', $ok, $ok ? 'api.php 正常返回 JSON' : 'HTTP ' . $respCode . '，返回内容不是预期的 JSON',
        '确认 api.php 内容没被改动；返回内容见下方原始输出。');
}

// ---------- 6. 数据文件防下载（零配置核心） ----------
if ($host !== '' && $exists && $writable) {
    $probeName = '.probe_' . bin2hex(random_bytes(4)) . '.php';
    $probeFile = $dataDir . '/' . $probeName;
    @file_put_contents($probeFile, "<?php exit; ?>\nSECRET_CANARY_12345");
    $probeUrl = ($https ? 'https' : 'http') . '://' . $host . $dir . '/data/' . $probeName;
    $pBody = '';
    $pCode = 0;
    if ($curlOk) {
        $ch = curl_init($probeUrl);
        curl_setopt_array($ch, array(
            CURLOPT_RETURNTRANSFER => true,
            CURLOPT_TIMEOUT => 6,
            CURLOPT_CONNECTTIMEOUT => 4,
            CURLOPT_SSL_VERIFYPEER => false,
            CURLOPT_SSL_VERIFYHOST => 0,
        ));
        $pBody = (string) curl_exec($ch);
        $pCode = (int) curl_getinfo($ch, CURLINFO_HTTP_CODE);
        curl_close($ch);
    } else {
        $ctx = stream_context_create(array('http' => array('timeout' => 6, 'ignore_errors' => true)));
        $pBody = (string) @file_get_contents($probeUrl, false, $ctx);
    }
    @unlink($probeFile);
    if ($pBody !== '' && strpos($pBody, 'SECRET_CANARY') !== false) {
        add('数据文件防下载', false, '浏览器可以直接读到数据文件内容',
            '站点的 PHP 没有接管 .php 文件（可能被配成了纯静态）。宝塔 → 站点设置 → PHP 版本，选一个 PHP 版本。');
    } else {
        add('数据文件防下载', true, '直接访问数据文件返回空白（PHP 保护头生效）');
    }
}

$allOk = true;
foreach ($checks as $c) {
    if (!$c['ok'] && empty($c['warn'])) {
        $allOk = false;
    }
}

$plain = array();
foreach ($checks as $c) {
    $tagTxt = $c['ok'] ? '[通过] ' : (!empty($c['warn']) ? '[待确认] ' : '[失败] ');
    $plain[] = $tagTxt . $c['name'] . '：' . $c['detail'];
}
$plain[] = '服务器：' . ($_SERVER['SERVER_SOFTWARE'] ?? '-') . ' / PHP ' . PHP_VERSION . ' / ' . $sapi;
$plain[] = '页面地址：' . ($https ? 'https' : 'http') . '://' . $host . $dir . '/check.php';
$plainText = implode("\n", $plain);
?>
<!DOCTYPE html>
<html lang="zh-CN">
<head>
<meta charset="UTF-8">
<meta name="viewport" content="width=device-width, initial-scale=1.0">
<title>部署自检 · 攒钱计划</title>
<style>
  :root{--bg:#f4f2ec;--card:#fffdf8;--ink:#26302c;--sub:#6d7c74;--line:#e5e2d7;--green:#2f6b52;--red:#b8453b;--gold:#b4842e}
  *{box-sizing:border-box}
  body{margin:0;background:var(--bg);color:var(--ink);font:14px/1.65 -apple-system,BlinkMacSystemFont,"PingFang SC","Microsoft YaHei",sans-serif}
  .wrap{max-width:820px;margin:0 auto;padding:24px 16px 60px}
  h1{font-size:19px;margin:0 0 4px}
  .sub{color:var(--sub);font-size:13px;margin-bottom:18px}
  .banner{border-radius:12px;padding:14px 16px;margin-bottom:16px;font-size:14px;font-weight:600}
  .banner.ok{background:#e8f1eb;color:var(--green)}
  .banner.bad{background:#fbeae7;color:var(--red)}
  .card{background:var(--card);border:1px solid var(--line);border-radius:14px;padding:6px 16px;margin-bottom:14px}
  .row{display:flex;gap:12px;padding:11px 0;border-bottom:1px dashed var(--line);align-items:flex-start}
  .row:last-child{border-bottom:0}
  .tag{flex:none;font-size:12px;padding:1px 9px;border-radius:20px;margin-top:2px}
  .tag.ok{background:#e8f1eb;color:var(--green)}
  .tag.bad{background:#fbeae7;color:var(--red)}
  .tag.warn{background:#f8efd9;color:#96702a}
  .nm{font-weight:600;font-size:13.5px}
  .dt{color:var(--sub);font-size:12.5px;word-break:break-all}
  .fix{color:#8a6d2f;font-size:12.5px;background:#f8efd9;border-radius:8px;padding:7px 10px;margin-top:6px}
  pre{background:#fff;border:1px solid var(--line);border-radius:10px;padding:12px;font-size:12.5px;overflow:auto;white-space:pre-wrap;word-break:break-all}
  .hint{color:var(--sub);font-size:12.5px;margin:6px 0 10px}
  a{color:var(--green)}
</style>
</head>
<body>
<div class="wrap">
  <h1>部署自检</h1>
  <div class="sub">攒钱计划 · 本页只做检查，不改动任何数据。看完可以直接删掉 check.php。</div>

  <?php if ($allOk): ?>
    <div class="banner ok">环境正常。直接打开首页就会自动同步，不需要任何额外设置。</div>
  <?php else: ?>
    <div class="banner bad">下面标红的地方需要处理，按提示改完刷新本页复检。</div>
  <?php endif; ?>

  <div class="card">
    <?php foreach ($checks as $c): ?>
      <div class="row">
        <?php $st = $c['ok'] ? 'ok' : (!empty($c['warn']) ? 'warn' : 'bad'); ?>
        <span class="tag <?php echo $st; ?>"><?php echo $c['ok'] ? '通过' : (!empty($c['warn']) ? '待确认' : '失败'); ?></span>
        <div style="flex:1;min-width:0">
          <div class="nm"><?php echo htmlspecialchars($c['name'], ENT_QUOTES, 'UTF-8'); ?></div>
          <div class="dt"><?php echo htmlspecialchars($c['detail'], ENT_QUOTES, 'UTF-8'); ?></div>
          <?php if (!$c['ok'] && $c['fix'] !== ''): ?>
            <div class="fix"><?php echo htmlspecialchars($c['fix'], ENT_QUOTES, 'UTF-8'); ?></div>
          <?php endif; ?>
        </div>
      </div>
    <?php endforeach; ?>
  </div>

  <h1 style="font-size:15px;margin:22px 0 6px">复制给技术支持的诊断信息</h1>
  <div class="hint">全选复制这段文本即可（不含任何 Cookie 和账本内容）。</div>
  <pre><?php echo htmlspecialchars($plainText, ENT_QUOTES, 'UTF-8'); ?></pre>

  <?php if ($respBody !== ''): ?>
    <h1 style="font-size:15px;margin:22px 0 6px">接口原始返回</h1>
    <pre><?php echo htmlspecialchars(mb_substr($respBody, 0, 1200), ENT_QUOTES, 'UTF-8'); ?></pre>
  <?php endif; ?>
</div>
</body>
</html>
