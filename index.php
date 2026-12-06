<?php
/**
 * Sub2API QQ 绑定码生成页（单文件，可部署在宝塔 PHP 站点）
 *
 * 用途：与 AstrBot 插件 astrbot_plugin_sub2api_checkin 配套。
 * 与 Sub2API 控制台同域部署，页面视觉与站点一致（加载站点 /logo.svg，
 * 自动跟随明暗模式）；已登录用户从控制台侧边栏「QQ 绑定」进入，
 * 登录态自动识别邮箱 → 生成 8 位一次性密钥（10 分钟有效），
 * 然后到 QQ 群发送 /api link 密钥 完成平台账号绑定。
 * 未识别到登录态时可展开手动填写邮箱作为兜底。
 *
 * 机器人验码接口（本文件同时提供）：
 *   GET index.php?api=verify&code=<绑定码>&sign=<HMAC_SHA256(SHARED_SECRET, "verify:" . code)>
 *   GET index.php?api=consume&code=<绑定码>&sign=<HMAC_SHA256(SHARED_SECRET, "consume:" . code)>
 *   返回 {"ok":true,"email":"...","qq":"...","mode":"bind|rebind"} 或 {"ok":false,"error":"..."}
 *   mode=rebind 表示通过页面「QQ 号换绑」生成，机器人绑定新 QQ 后会解绑旧 QQ。
 *   verify 只查询不核销；consume 核销绑定码（一次性语义生效点）。
 *
 * 部署：
 *   1. 放在 Sub2API 反代站点根目录下 bind/ 子目录，PHP 7.4+，无需数据库；
 *   2. 修改下方 SHARED_SECRET（与机器人插件配置 bind_api_secret 保持一致）；
 *   3. 保证 bind_data 目录对 php-fpm 用户（www）可写；
 *   4. 建议仅走 HTTPS。
 *
 * Copyright (C) 2026 xynidc <https://github.com/xynidc>
 * AGPL-3.0
 */

// ==================== 配置 ====================
const SHARED_SECRET = '请修改为一串随机长密钥';   // 与机器人插件 bind_api_secret 一致
const CODE_TTL      = 600;       // 绑定码有效期（秒）
const MAX_PER_IP    = 10;        // 每 IP 每天最多生成的绑定码数量
const SITE_NAME     = 'Sub2API'; // 页面展示的站点名
const COMMAND_PREFIX = 'api';    // 与机器人插件配置的「指令前缀」保持一致
const DATA_DIR      = __DIR__ . '/bind_data';
const DATA_FILE     = DATA_DIR . '/bindings.json';
// 绑定码字符集（去掉易混淆的 0/O/1/I/L）
const CODE_ALPHABET = '23456789ABCDEFGHJKMNPQRSTUVWXYZ';
// 绑定黑名单：与本文件同目录的 blacklist.txt，每行「邮箱：原因」（支持全角/半角
// 冒号），# 开头为注释。名单由站点管理员定期手动编辑，每次生成绑定码实时读取，
// 保存即生效；命中名单的邮箱拒绝生成绑定码并展示原因。
const BLACKLIST_FILE = __DIR__ . '/blacklist.txt';

// ==================== 验码 / 消费 API ====================
// verify:  只查询不消费（机器人校验 QQ 等前置条件时调用）
// consume: 校验通过后正式核销绑定码（一次性语义在此生效）
// blacklist: 下发当前黑名单（机器人签到前核查用）
// 签名算法统一：HMAC_SHA256(SHARED_SECRET, "<action>:" . code)，blacklist 的 code 为空串
if (isset($_GET['api']) && in_array($_GET['api'], ['verify', 'consume', 'blacklist'], true)) {
    header('Content-Type: application/json; charset=utf-8');
    $action = (string)$_GET['api'];
    $code  = strtoupper(trim($_GET['code'] ?? ''));
    $sign  = (string)($_GET['sign'] ?? '');
    $expect = hash_hmac('sha256', $action . ':' . $code, SHARED_SECRET);
    if (!hash_equals($expect, $sign) || ($action !== 'blacklist' && $code === '')) {
        echo json_encode(['ok' => false, 'error' => '签名无效或绑定码为空']);
        exit;
    }
    if ($action === 'blacklist') {
        $items = [];
        foreach (load_blacklist() as $bl_email => $bl_reason) {
            $items[] = ['email' => $bl_email, 'reason' => $bl_reason];
        }
        echo json_encode(['ok' => true, 'items' => $items]);
        exit;
    }
    $db = db_load();
    if (!isset($db['codes'][$code])) {
        echo json_encode(['ok' => false, 'error' => '绑定码不存在']);
        exit;
    }
    $item = $db['codes'][$code];
    if (!empty($item['used'])) {
        echo json_encode(['ok' => false, 'error' => '绑定码已被使用']);
        exit;
    }
    if (time() - (int)$item['created_at'] > CODE_TTL) {
        echo json_encode(['ok' => false, 'error' => '绑定码已过期，请重新生成']);
        exit;
    }
    if ($action === 'consume') {
        $db['codes'][$code]['used'] = true;
        $db['codes'][$code]['used_at'] = time();
        db_save($db);
    }
    echo json_encode([
        'ok'    => true,
        'email' => (string)$item['email'],
        'qq'    => '',
        'mode'  => (string)($item['mode'] ?? 'bind'),
    ]);
    exit;
}

// ==================== 生成绑定码 ====================
$notice = '';
$code_shown = '';
$code_mode = 'bind';
$auto_email = strtolower(trim((string)($_POST['auto_email'] ?? '')));
$manual_email = strtolower(trim((string)($_POST['manual_email'] ?? '')));
$email = $manual_email !== '' ? $manual_email : $auto_email;
$req_mode = (($_POST['action'] ?? '') === 'rebind') ? 'rebind' : 'bind';

if ($_SERVER['REQUEST_METHOD'] === 'POST') {
    if (!filter_var($email, FILTER_VALIDATE_EMAIL)) {
        $notice = '未能识别你的账户邮箱，请先登录本站控制台后刷新本页';
    } elseif (isset(load_blacklist()[$email])) {
        $reason = load_blacklist()[$email];
        $notice = '该邮箱已被限制使用 QQ 签到绑定' . ($reason !== '' ? '：' . $reason : '');
    } else {
        $db = db_load();
        $ip = $_SERVER['REMOTE_ADDR'] ?? '0.0.0.0';
        $today = date('Ymd');
        $ip_count = $db['ip'][$today][$ip] ?? 0;
        if ($ip_count >= MAX_PER_IP) {
            $notice = '今日生成次数已达上限，请明天再试';
        } else {
            // 清理过期/已用记录
            foreach ($db['codes'] as $c => $it) {
                if (!empty($it['used']) || time() - (int)$it['created_at'] > CODE_TTL) {
                    unset($db['codes'][$c]);
                }
            }
            $code = new_code($db);
            $db['codes'][$code] = [
                'email'      => $email,
                'created_at' => time(),
                'used'       => false,
                'mode'       => $req_mode,
            ];
            $db['ip'][$today][$ip] = $ip_count + 1;
            if (count($db['ip']) > 7) { // 只保留近 7 天的 IP 计数
                ksort($db['ip']);
                while (count($db['ip']) > 7) array_shift($db['ip']);
            }
            db_save($db);
            $code_shown = $code;
            $code_mode = $req_mode;
        }
    }
}

/** 读取绑定黑名单：返回 [小写邮箱 => 原因] */
function load_blacklist(): array {
    static $cache = null;
    if ($cache !== null) return $cache;
    $cache = [];
    $raw = @file_get_contents(BLACKLIST_FILE);
    if ($raw === false) return $cache;
    foreach (preg_split('/\r?\n/', $raw) as $line) {
        $line = trim($line);
        if ($line === '' || $line[0] === '#') continue;
        $pos = mb_strpos($line, '：');              // 全角冒号
        if ($pos === false) $pos = strpos($line, ':'); // 半角冒号
        if ($pos === false) {
            $email = $line;
            $reason = '';
        } else {
            $email = mb_substr($line, 0, $pos);
            $reason = trim((string)mb_substr($line, $pos + 1));
        }
        $email = strtolower(trim($email));
        if (filter_var($email, FILTER_VALIDATE_EMAIL)) {
            $cache[$email] = $reason;
        }
    }
    return $cache;
}

/** 生成不冲突的 8 位绑定码 */
function new_code(array $db): string {
    $alphabet = CODE_ALPHABET;
    do {
        $code = '';
        for ($i = 0; $i < 8; $i++) {
            $code .= $alphabet[random_int(0, strlen($alphabet) - 1)];
        }
    } while (isset($db['codes'][$code]));
    return $code;
}

function db_load(): array {
    if (!is_dir(DATA_DIR)) @mkdir(DATA_DIR, 0755, true);
    $raw = @file_get_contents(DATA_FILE);
    $db = json_decode((string)$raw, true);
    if (!is_array($db)) $db = [];
    $db['codes'] = is_array($db['codes'] ?? null) ? $db['codes'] : [];
    $db['ip']    = is_array($db['ip'] ?? null) ? $db['ip'] : [];
    return $db;
}

function db_save(array $db): void {
    if (!is_dir(DATA_DIR)) @mkdir(DATA_DIR, 0755, true);
    $fp = fopen(DATA_FILE, 'c+');
    if (!$fp) return;
    flock($fp, LOCK_EX);
    ftruncate($fp, 0);
    fwrite($fp, json_encode($db, JSON_UNESCAPED_UNICODE));
    fflush($fp);
    flock($fp, LOCK_UN);
    fclose($fp);
}

function e(string $s): string { return htmlspecialchars($s, ENT_QUOTES, 'UTF-8'); }

// ==================== 嵌入模式（Sub2API 自定义菜单 iframe） ====================
// Sub2API 控制台「自定义菜单」以 iframe 嵌入本页时会附带：
//   ui_mode=embedded、theme=dark|light、lang、src_host 等参数（buildEmbeddedUrl 生成）。
// 嵌入模式下隐藏品牌头与返回链接、收紧留白，并按 theme 参数强制明暗主题。
$embed = (($_GET['ui_mode'] ?? '') === 'embedded');
$theme_param = (string)($_GET['theme'] ?? '');
$theme_class = $theme_param === 'dark' ? 'dark' : ($theme_param === 'light' ? 'light' : '');
?>
<!DOCTYPE html>
<html lang="zh-CN" class="<?= e($theme_class) ?>">
<head>
<meta charset="utf-8">
<meta name="viewport" content="width=device-width, initial-scale=1">
<title>QQ 绑定 · <?= e(SITE_NAME) ?></title>
<script>
// 无显式主题参数时跟随系统（Sub2API 控制台传 theme 参数时以参数为准）
(function(){var c=document.documentElement.className;
if(!c&&window.matchMedia&&matchMedia('(prefers-color-scheme: dark)').matches){document.documentElement.className='dark'}})();
</script>
<style>
  :root {
    --bg: #f5f7fa; --card: #ffffff; --text: #111827; --muted: #6b7280;
    --border: #e5e7eb; --primary: #4f6ef2; --primary-h: #3f5be0;
    --ok-bg: #ecfdf5; --ok-text: #047857; --ok-code: #059669;
    --warn-bg: #fffbeb; --warn-text: #92400e; --err-bg: #fef2f2; --err-text: #b91c1c;
  }
  @media (prefers-color-scheme: dark) {
    html:not(.light) {
      --bg: #0b1120; --card: #111827; --text: #f3f4f6; --muted: #9ca3af;
      --border: #1f2937; --primary: #6b8afd; --primary-h: #5b7af0;
      --ok-bg: #06281d; --ok-text: #6ee7b7; --ok-code: #34d399;
      --warn-bg: #2c2410; --warn-text: #fbbf24; --err-bg: #2c1212; --err-text: #fca5a5;
    }
  }
  html.dark {
    --bg: #0b1120; --card: #111827; --text: #f3f4f6; --muted: #9ca3af;
    --border: #1f2937; --primary: #6b8afd; --primary-h: #5b7af0;
    --ok-bg: #06281d; --ok-text: #6ee7b7; --ok-code: #34d399;
    --warn-bg: #2c2410; --warn-text: #fbbf24; --err-bg: #2c1212; --err-text: #fca5a5;
  }
  * { box-sizing: border-box; }
  body {
    font-family: ui-sans-serif, system-ui, -apple-system, "Segoe UI", Roboto,
                 "PingFang SC", "Hiragino Sans GB", "Microsoft YaHei", sans-serif;
    background: var(--bg); color: var(--text); margin: 0; padding: 40px 14px;
    -webkit-font-smoothing: antialiased;
  }
  body.embed { padding: 18px 14px; }
  .wrap { max-width: 480px; margin: 0 auto; }
  .brand { display: flex; align-items: center; gap: 10px; margin-bottom: 18px; }
  .brand img { height: 36px; width: 36px; object-fit: contain; }
  .brand .name { font-size: 18px; font-weight: 700; }
  .brand .sub { font-size: 12px; color: var(--muted); margin-top: 2px; }
  .card {
    background: var(--card); border: 1px solid var(--border); border-radius: 16px;
    box-shadow: 0 8px 24px rgba(0,0,0,.06); padding: 24px;
  }
  h1 { font-size: 18px; margin: 0 0 6px; }
  p.desc { color: var(--muted); font-size: 13px; margin: 0 0 18px; line-height: 1.7; }
  label { display: block; font-size: 13px; margin: 14px 0 6px; color: var(--muted); }
  input {
    width: 100%; padding: 11px 12px; border: 1px solid var(--border); border-radius: 10px;
    font-size: 15px; outline: none; background: var(--bg); color: var(--text);
  }
  input:focus { border-color: var(--primary); }
  button {
    width: 100%; margin-top: 20px; padding: 12px; border: 0; border-radius: 10px;
    background: var(--primary); color: #fff; font-size: 15px; font-weight: 600;
    cursor: pointer; transition: background .15s;
  }
  button:hover { background: var(--primary-h); }
  button.secondary {
    background: transparent; color: var(--primary); border: 1px solid var(--border);
    margin-top: 10px;
  }
  button.secondary:hover { background: var(--bg); }
  .notice {
    margin-top: 14px; padding: 10px 12px; border-radius: 10px; font-size: 13px;
    background: var(--warn-bg); color: var(--warn-text); line-height: 1.6;
  }
  .notice.ok { background: var(--ok-bg); color: var(--ok-text); }
  .notice.err { background: var(--err-bg); color: var(--err-text); }
  .result { margin-top: 16px; padding: 16px; border-radius: 12px;
            background: var(--ok-bg); border: 1px solid var(--ok-code); }
  .result .code {
    font-size: 32px; letter-spacing: 5px; font-weight: 800; color: var(--ok-code);
    text-align: center; margin: 10px 0; user-select: all; font-variant-numeric: tabular-nums;
  }
  .result ol { margin: 8px 0 0; padding-left: 20px; font-size: 13px; color: var(--muted); line-height: 1.9; }
  code { background: var(--bg); border: 1px solid var(--border); padding: 1px 6px;
         border-radius: 6px; font-size: 12px; }
  .steps { margin-top: 20px; border-top: 1px dashed var(--border); padding-top: 14px;
           font-size: 12.5px; color: var(--muted); line-height: 1.9; }
  .back { display: inline-block; margin-top: 18px; font-size: 13px; color: var(--muted);
          text-decoration: none; }
  .back:hover { color: var(--primary); }
</style>
</head>
<body class="<?= $embed ? 'embed' : '' ?>">
<div class="wrap">
  <?php if (!$embed): ?>
  <div class="brand">
    <img src="/logo.svg" alt="logo" onerror="this.style.display='none'">
    <div>
      <div class="name"><?= e(SITE_NAME) ?></div>
      <div class="sub">账户绑定 · QQ 签到</div>
    </div>
  </div>
  <?php endif; ?>

  <div class="card">
    <h1>QQ 绑定密钥</h1>
    <p class="desc">生成一次性密钥，到 QQ 群发送绑定指令后，即可每天在群里签到领取额度。需要更换绑定的 QQ 号时可使用「QQ 号换绑」。</p>

    <div id="autoBox" class="notice" style="display:none;"></div>

    <form method="post" autocomplete="off">
      <input type="hidden" name="auto_email" value="<?= e($auto_email) ?>">
      <div id="manualBox" style="display:none;">
        <label>本站账户邮箱（未识别到登录态时手动填写）</label>
        <input name="manual_email" type="email" placeholder="你注册本站时使用的邮箱"
               value="<?= e($manual_email) ?>">
      </div>
      <button type="submit" name="action" value="bind">生成绑定密钥</button>
      <button type="submit" name="action" value="rebind" class="secondary">QQ 号换绑</button>
    </form>

    <script>
    (function () {
      var auto = document.getElementById('autoBox');
      var box = document.getElementById('manualBox');
      var email = '';
      try {
        var raw = localStorage.getItem('auth_user');
        if (raw) {
          var u = JSON.parse(raw);
          if (u && typeof u.email === 'string' && u.email.indexOf('@') > 0) {
            email = u.email.toLowerCase();
          }
        }
      } catch (e) { /* ignore */ }
      var autoInput = document.querySelector('input[name="auto_email"]');
      if (email) {
        autoInput.value = email;
        var parts = email.split('@');
        var masked = parts[0].slice(0, 2) + '***@' + parts[1];
        auto.style.display = 'block';
        auto.className = 'notice ok';
        auto.textContent = '已识别登录账户：' + masked + '，无需填写邮箱';
      } else {
        box.style.display = 'block';
        auto.style.display = 'block';
        auto.textContent = '未检测到登录状态：登录本站控制台后刷新本页可自动识别，或在下方手动填写邮箱。';
      }
    })();
    </script>

    <?php if ($notice !== ''): ?><div class="notice err"><?= e($notice) ?></div><?php endif; ?>

    <?php if ($code_shown !== ''): ?>
    <div class="result">
      <div style="font-size:13px;color:var(--muted);">
        <?= $code_mode === 'rebind' ? '你的换绑密钥' : '你的绑定密钥' ?>（<?= (int)floor(CODE_TTL / 60) ?> 分钟内有效，仅可使用一次）
      </div>
      <div class="code"><?= e($code_shown) ?></div>
      <?php if ($code_mode === 'rebind'): ?>
      <ol>
        <li>用<b>新的 QQ 号</b>打开 QQ 群，在聊天框发送：</li>
        <li><code>/<?= e(COMMAND_PREFIX) ?> link <?= e($code_shown) ?></code></li>
        <li>若机器人提示尚未绑定 QQ 号，用新 QQ 发送 <code>/<?= e(COMMAND_PREFIX) ?> bind</code> 按提示完成绑定</li>
        <li>新 QQ 绑定成功后，原 QQ 号将自动解除绑定</li>
        <li>之后每天发送 <code>/<?= e(COMMAND_PREFIX) ?> checkin</code> 并回答人机验证即可领取随机额度</li>
      </ol>
      <?php else: ?>
      <ol>
        <li>打开 QQ 群，在聊天框发送：</li>
        <li><code>/<?= e(COMMAND_PREFIX) ?> link <?= e($code_shown) ?></code></li>
        <li>若机器人提示尚未绑定 QQ 号，发送 <code>/<?= e(COMMAND_PREFIX) ?> bind</code> 按提示完成 QQ 号绑定</li>
        <li>之后每天发送 <code>/<?= e(COMMAND_PREFIX) ?> checkin</code> 并回答人机验证即可领取随机额度</li>
      </ol>
      <?php endif; ?>
    </div>
    <?php endif; ?>

    <div class="steps">
      <b>说明</b><br>
      · 绑定密钥 10 分钟内有效，使用一次后立即失效；<br>
      · 账户邮箱自动从登录状态识别，未登录时请先登录控制台；<br>
      · 密钥在群内发送 /<?= e(COMMAND_PREFIX) ?> link 后 10 分钟内需完成 QQ 号绑定，否则需重新生成；<br>
      · 如需换绑 QQ 号，点击「QQ 号换绑」生成换绑密钥，用新 QQ 完成绑定后旧 QQ 自动解绑。
    </div>
  </div>

  <?php if (!$embed): ?>
  <a class="back" href="javascript:history.length>1?history.back():location.replace('/dashboard')">← 返回控制台</a>
  <?php endif; ?>
</div>
</body>
</html>
