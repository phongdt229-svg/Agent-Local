<?php
/**
 * Bảng điều khiển agent - server local.
 * Chạy: php -S 127.0.0.1:8765 .claude/monitor/server.php   (hoặc start.bat)
 * Chỉ nhận kết nối từ localhost. Mọi thao tác ghi cần token của phiên.
 */
error_reporting(E_ALL & ~E_DEPRECATED & ~E_NOTICE & ~E_WARNING);

$MON   = __DIR__;                       // <repo>/.claude/monitor
$CLA   = dirname(__DIR__);              // <repo>/.claude
$ROOT  = dirname(__DIR__, 2);           // <repo>
$AGDIR = $CLA . '/agents';
$EVENTS = $MON . '/events.jsonl';
$RUNS  = $MON . '/runs';
$IS_WIN = strncasecmp(PHP_OS, 'WIN', 3) === 0;

// ---------- Bảo vệ ----------
// Chỉ chạy bằng `php -S 127.0.0.1` (start.bat), không chạy qua Apache/Nginx
if (PHP_SAPI !== 'cli-server' || !in_array($_SERVER['REMOTE_ADDR'] ?? '', ['127.0.0.1', '::1'], true)) {
    http_response_code(403); exit('Mở bảng điều khiển bằng start.bat.');
}
$host = strtolower($_SERVER['HTTP_HOST'] ?? '');
if (!preg_match('/^(127\.0\.0\.1|localhost|\[::1\])(:\d+)?$/', $host)) {
    http_response_code(403); exit('Chỉ truy cập qua localhost.');
}
$tokFile = $MON . '/.token';
if (!is_file($tokFile)) file_put_contents($tokFile, bin2hex(random_bytes(16)));
$TOKEN = trim(file_get_contents($tokFile));

$path   = parse_url($_SERVER['REQUEST_URI'], PHP_URL_PATH);
$method = $_SERVER['REQUEST_METHOD'];

function out($data, $code = 200) {
    http_response_code($code);
    header('Content-Type: application/json; charset=utf-8');
    header('Cache-Control: no-store');
    echo json_encode($data, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES);
    exit;
}
function body() { return json_decode(file_get_contents('php://input') ?: '{}', true) ?: []; }
function readJson($f) { return is_file($f) ? (json_decode(file_get_contents($f), true) ?: []) : []; }
function writeJson($f, $d) {
    if (!is_dir(dirname($f))) mkdir(dirname($f), 0777, true);
    $j = json_encode($d ?: new stdClass, JSON_PRETTY_PRINT | JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES);
    file_put_contents($f, $j . "\n");
}

// Thư mục project người dùng chọn cho một lượt chạy. Trả về đường dẫn chuẩn (dấu /) hoặc chuỗi lỗi bắt đầu bằng "!".
// Thư mục chưa có thì tạo, miễn thư mục cha đã tồn tại.
function projectDir($dir) {
    $dir = rtrim(str_replace('\\', '/', trim((string)$dir)), '/');
    if ($dir === '') return '';
    if (strlen($dir) > 260 || preg_match('/[\x00-\x1F"*?<>|]/', $dir) || strpos($dir, '/../') !== false || substr($dir, -3) === '/..')
        return '!Đường dẫn thư mục không hợp lệ.';
    if (!preg_match('#^([A-Za-z]:/|/)#', $dir)) return '!Cần đường dẫn đầy đủ, ví dụ C:/projects/ten-du-an.';
    // Không cấp quyền cho cả ổ đĩa hay thư mục hệ thống
    if (preg_match('#^([A-Za-z]:)?(/[^/]+)?$#', $dir) || preg_match('#^[A-Za-z]:/(Windows|Program Files( \(x86\))?|ProgramData)(/|$)#i', $dir)
        || preg_match('#^/(bin|boot|dev|etc|lib|proc|sbin|sys|usr|var)(/|$)#', $dir))
        return '!Chọn một thư mục cụ thể hơn, không dùng ổ đĩa gốc hay thư mục hệ thống.';
    if (!is_dir($dir)) {
        if (!is_dir(dirname($dir))) return '!Thư mục cha không tồn tại: ' . dirname($dir);
        if (!@mkdir($dir, 0777)) return '!Không tạo được thư mục ' . $dir;
    }
    return str_replace('\\', '/', realpath($dir) ?: $dir);
}

if (strpos($path, '/api/') === 0) {
    // Mọi API đều cần token (chặn trang web lạ gọi vào localhost)
    if (($_SERVER['HTTP_X_TOKEN'] ?? '') !== $TOKEN) out(['error' => 'Sai token. Tải lại trang.'], 403);
}

// ---------- Trang giao diện ----------
if ($path === '/' || $path === '/index.html') {
    header('Content-Type: text/html; charset=utf-8');
    header('Cache-Control: no-store');
    header("Content-Security-Policy: default-src 'self'; style-src 'self' 'unsafe-inline'; script-src 'self' 'unsafe-inline'; connect-src 'self'; img-src 'self' data:");
    $html = file_get_contents($MON . '/index.html');
    echo str_replace('__TOKEN__', $TOKEN, $html);
    exit;
}

// Bootstrap đi kèm, không tải từ mạng. Chỉ phục vụ đúng các file này.
$ASSETS = ['bootstrap.min.css' => 'text/css', 'bootstrap-icons.min.css' => 'text/css',
           'bootstrap.bundle.min.js' => 'text/javascript', 'fonts/bootstrap-icons.woff2' => 'font/woff2'];
if (strpos($path, '/assets/') === 0 && isset($ASSETS[substr($path, 8)])) {
    $name = substr($path, 8);
    header('Content-Type: ' . $ASSETS[$name] . ($ASSETS[$name] === 'font/woff2' ? '' : '; charset=utf-8'));
    header('Cache-Control: max-age=86400');
    readfile($MON . '/assets/' . $name);
    exit;
}

// ---------- Sự kiện ----------
if ($path === '/api/events' && $method === 'GET') {
    $since = max(0, (int)($_GET['since'] ?? 0));
    if (!is_file($EVENTS)) out(['lines' => [], 'next' => 0, 'reset' => $since > 0]);
    clearstatcache();
    $size = filesize($EVENTS);
    $reset = false;
    if ($since > $size) { $since = 0; $reset = true; }
    // Lần đầu: chỉ lấy ~2 MB cuối
    if ($since === 0 && $size > 2 * 1024 * 1024) $since = $size - 2 * 1024 * 1024;
    $fh = fopen($EVENTS, 'r'); fseek($fh, $since);
    $chunk = stream_get_contents($fh, 1024 * 1024); fclose($fh);
    $lastNl = strrpos($chunk, "\n");
    if ($lastNl === false) out(['lines' => [], 'next' => $since, 'reset' => $reset]);
    $chunk = substr($chunk, 0, $lastNl + 1);
    $lines = [];
    foreach (explode("\n", $chunk) as $l) { if ($l !== '' && ($j = json_decode($l, true))) $lines[] = $j; }
    out(['lines' => $lines, 'next' => $since + strlen($chunk), 'reset' => $reset]);
}
if ($path === '/api/events/clear' && $method === 'POST') {
    if (is_file($EVENTS)) rename($EVENTS, $MON . '/events-' . date('Ymd-His') . '.jsonl');
    out(['ok' => true]);
}

// ---------- Agent ----------
function agentFile($name) {
    global $AGDIR;
    if (!preg_match('/^[a-z0-9][a-z0-9-]{0,60}$/', (string)$name)) out(['error' => 'Tên agent không hợp lệ (chỉ a-z, 0-9, dấu -).'], 400);
    return $AGDIR . '/' . $name . '.md';
}
function frontmatter($text) {
    $text = preg_replace('/^\xEF\xBB\xBF/', '', $text);
    if (!preg_match('/^---\r?\n(.*?)\r?\n---/s', $text, $m)) return null;
    $fm = [];
    foreach (preg_split('/\r?\n/', $m[1]) as $line)
        if (preg_match('/^([A-Za-z_-]+):\s*(.*)$/', $line, $mm)) $fm[$mm[1]] = trim($mm[2]);
    return $fm;
}
if ($path === '/api/agents' && $method === 'GET') {
    $list = [];
    foreach (glob($AGDIR . '/*.md') ?: [] as $f) {
        $fm = frontmatter(file_get_contents($f)) ?: [];
        $list[] = ['name' => basename($f, '.md'), 'model' => $fm['model'] ?? 'inherit',
                   'tools' => $fm['tools'] ?? 'tất cả', 'description' => $fm['description'] ?? '',
                   'valid' => isset($fm['name'], $fm['description'])];
    }
    out(['agents' => $list, 'dir' => '.claude/agents']);
}
if ($path === '/api/agent' && $method === 'GET') {
    $f = agentFile($_GET['name'] ?? '');
    if (!is_file($f)) out(['error' => 'Không tìm thấy agent.'], 404);
    out(['name' => $_GET['name'], 'content' => file_get_contents($f)]);
}
if ($path === '/api/agent' && $method === 'POST') {
    $b = body();
    $f = agentFile($b['name'] ?? '');
    $content = str_replace("\r\n", "\n", (string)($b['content'] ?? ''));
    $content = preg_replace('/^\xEF\xBB\xBF/', '', $content);
    $fm = frontmatter($content);
    if (!$fm || empty($fm['name']) || empty($fm['description']))
        out(['error' => 'File phải bắt đầu bằng khối --- có name và description.'], 400);
    if ($fm['name'] !== $b['name']) out(['error' => "name trong file ({$fm['name']}) phải trùng tên file ({$b['name']})."], 400);
    if (is_file($f)) {
        @mkdir($MON . '/backups', 0777, true);
        copy($f, $MON . '/backups/' . $b['name'] . '-' . date('Ymd-His') . '.md');
    } elseif (empty($b['create'])) out(['error' => 'Không tìm thấy agent.'], 404);
    @mkdir($AGDIR, 0777, true);
    file_put_contents($f, $content);
    out(['ok' => true]);
}

// ---------- Cài đặt ----------
$SHARED = $CLA . '/settings.json';        // dùng chung, commit vào git
$LOCAL  = $CLA . '/settings.local.json';  // riêng máy này
function hooksOn() {
    global $LOCAL;
    $s = readJson($LOCAL);
    return isset($s['hooks']) && strpos(json_encode($s['hooks']), 'log-event.php') !== false;
}
if ($path === '/api/settings' && $method === 'GET') {
    $s = readJson($SHARED);
    out([
        'teams' => ($s['env']['CLAUDE_CODE_EXPERIMENTAL_AGENT_TEAMS'] ?? '') === '1',
        'hooks' => hooksOn(),
        'php'   => PHP_BINARY, 'os' => PHP_OS, 'root' => $ROOT,
        'events_size' => is_file($EVENTS) ? filesize($EVENTS) : 0,
    ]);
}
if ($path === '/api/settings' && $method === 'POST') {
    $b = body();
    if (array_key_exists('teams', $b)) {
        $s = readJson($SHARED);
        if ($b['teams']) $s['env']['CLAUDE_CODE_EXPERIMENTAL_AGENT_TEAMS'] = '1';
        else { unset($s['env']['CLAUDE_CODE_EXPERIMENTAL_AGENT_TEAMS']); if (empty($s['env'])) unset($s['env']); }
        writeJson($SHARED, $s);
    }
    if (array_key_exists('hooks', $b)) {
        $s = readJson($LOCAL);
        $events = ['SessionStart', 'UserPromptSubmit', 'PreToolUse', 'PostToolUse', 'PostToolUseFailure',
                   'SubagentStart', 'SubagentStop', 'Stop', 'TeammateIdle', 'TaskCreated', 'TaskCompleted',
                   'Notification', 'SessionEnd'];
        $php = str_replace('\\', '/', PHP_BINARY);
        $script = str_replace('\\', '/', $GLOBALS['MON'] . '/log-event.php');
        foreach ($events as $e) {
            // Gỡ các hook theo dõi cũ, giữ nguyên hook khác của anh
            $groups = $s['hooks'][$e] ?? [];
            $groups = array_values(array_filter($groups, fn($g) => strpos(json_encode($g), 'log-event.php') === false));
            if ($b['hooks']) {
                $groups[] = ['hooks' => [[
                    'type' => 'command', 'command' => $php, 'args' => [$script],
                    'async' => true, 'timeout' => 10,
                ]]];
            }
            if ($groups) $s['hooks'][$e] = $groups; else unset($s['hooks'][$e]);
        }
        if (empty($s['hooks'])) unset($s['hooks']);
        writeJson($LOCAL, $s);
    }
    out(['ok' => true]);
}
if ($path === '/api/check' && $method === 'GET') {
    $o = []; $code = 0; exec('claude --version 2>&1', $o, $code);
    out(['ok' => $code === 0, 'output' => implode("\n", $o)]);
}

// ---------- Token ----------
// Đọc transcript Claude Code lưu cho repo này (~/.claude/projects/<repo>/). Chỉ lấy số token, model, agent, tiêu đề phiên.
function transcriptDir() {
    global $ROOT;
    $base = getenv('CLAUDE_CONFIG_DIR') ?: (getenv('USERPROFILE') ?: getenv('HOME')) . '/.claude';
    $slug = preg_replace('/[^a-zA-Z0-9]/u', '-', $ROOT);
    $dir = $base . '/projects/' . $slug;
    if (is_dir($dir) || strlen($slug) <= 200) return $dir;
    // Đường dẫn quá dài: Claude Code cắt còn 200 ký tự và thêm mã băm
    return (glob($base . '/projects/' . substr($slug, 0, 200) . '-*', GLOB_ONLYDIR) ?: [$dir])[0];
}
// Giá API Anthropic (USD / 1 triệu token): [input, output, đọc cache]. Ghi cache = 1,25× input (TTL 5 phút) hoặc 2× input (TTL 1 giờ).
// Khớp theo tiền tố tên model, mục cụ thể đứng trước. Fast mode tính gấp đôi.
const PRICES = [
    ['claude-fable-5-2', 8, 40, .20], ['claude-mythos-5-2', 8, 40, .20],
    ['claude-fable-5-1', 10, 50, .25], ['claude-mythos-5-1', 10, 50, .25],
    ['claude-fable-5', 10, 50, 1], ['claude-mythos-5', 10, 50, 1],
    ['claude-opus-5-5', 4, 20, .20], ['claude-opus-5', 5, 25, .5],
    ['claude-opus-4-8', 5, 25, .5], ['claude-opus-4-7', 5, 25, .5], ['claude-opus-4-6', 5, 25, .5], ['claude-opus-4-5', 5, 25, .5],
    ['claude-opus-4', 15, 75, 1.5], ['claude-3-opus', 15, 75, 1.5],
    ['claude-sonnet-5-5', 2, 10, .10], ['claude-sonnet-5', 2, 10, .2],
    ['claude-sonnet-4', 3, 15, .3], ['claude-3-7-sonnet', 3, 15, .3], ['claude-3-5-sonnet', 3, 15, .3],
    ['claude-haiku-5-5', .10, .50, .01], ['claude-haiku-4-5', 1, 5, .1], ['claude-3-5-haiku', .8, 4, .08],
];
function priceOf(string $model): ?array {
    $m = preg_replace('/^(anthropic\.|us\.anthropic\.|global\.anthropic\.)/', '', strtolower($model));
    foreach (PRICES as $p) if (str_starts_with($m, $p[0])) return $p;
    return null;
}
// Chi phí của một lượt gọi, tách theo loại token (USD)
function costOf(array $m): ?array {
    $p = priceOf($m['model']); if (!$p) return null;
    $k = ($m['fast'] ? 2 : 1) / 1e6;
    return ['input' => $m['input'] * $p[1] * $k, 'output' => $m['output'] * $p[2] * $k, 'cache_read' => $m['cache_read'] * $p[3] * $k,
        'cache_write' => (($m['cache_write'] - $m['cw1h']) * 1.25 + $m['cw1h'] * 2) * $p[1] * $k];
}
if ($path === '/api/usage' && $method === 'GET') {
    set_time_limit(120);
    try { $tz = new DateTimeZone((string)($_GET['tz'] ?? 'UTC')); } catch (Exception $e) { $tz = new DateTimeZone('UTC'); }
    $days = max(0, min(3650, (int)($_GET['days'] ?? 7)));   // 0 = tất cả
    $from = $days ? (new DateTime('today', $tz))->modify('-' . ($days - 1) . ' days')->getTimestamp() : 0;
    $dir = transcriptDir();
    $msgs = []; $titles = [];
    if (is_dir($dir)) {
        $it = new RecursiveIteratorIterator(new RecursiveDirectoryIterator($dir, FilesystemIterator::SKIP_DOTS));
        foreach ($it as $file) {
            if ($file->getExtension() !== 'jsonl' || $file->getMTime() < $from) continue;
            $agent = '';
            $metaFile = substr($file->getPathname(), 0, -6) . '.meta.json';   // subagent
            if (is_file($metaFile)) $agent = readJson($metaFile)['agentType'] ?? '';
            $fh = fopen($file->getPathname(), 'r'); if (!$fh) continue;
            while (($l = fgets($fh)) !== false) {
                if (strpos($l, '"usage"') === false && strpos($l, '"agent-setting"') === false && strpos($l, '"ai-title"') === false) continue;
                $j = json_decode($l, true); $type = $j['type'] ?? '';
                if ($type === 'agent-setting') { $agent = $j['agentSetting'] ?? $agent; if ($agent === 'claude') $agent = ''; continue; }
                if ($type === 'ai-title') { $titles[$j['sessionId'] ?? ''] = $j['aiTitle'] ?? ''; continue; }
                $u = $j['message']['usage'] ?? null; $id = $j['message']['id'] ?? '';
                $model = $j['message']['model'] ?? '';
                if ($type !== 'assistant' || !$u || $id === '' || $model === '<synthetic>') continue;
                $ts = strtotime($j['timestamp'] ?? ''); if (!$ts || $ts < $from) continue;
                // Một lượt trả lời được ghi thành nhiều dòng cùng message.id: chỉ tính một lần
                if (isset($msgs[$id]) && $msgs[$id]['output'] >= (int)($u['output_tokens'] ?? 0)) continue;
                $msgs[$id] = [
                    'input' => (int)($u['input_tokens'] ?? 0), 'cache_write' => (int)($u['cache_creation_input_tokens'] ?? 0),
                    'cache_read' => (int)($u['cache_read_input_tokens'] ?? 0), 'output' => (int)($u['output_tokens'] ?? 0),
                    'cw1h' => (int)($u['cache_creation']['ephemeral_1h_input_tokens'] ?? 0), 'fast' => ($u['speed'] ?? '') === 'fast',
                    'ts' => $ts, 'model' => $model, 'session' => $j['sessionId'] ?? '',
                    'agent' => ($j['attributionAgent'] ?? '') ?: ($agent ?: 'Phiên chính'),
                ];
            }
            fclose($fh);
        }
    }
    $fields = ['input', 'cache_write', 'cache_read', 'output'];
    $zero = ['calls' => 0, 'input' => 0, 'cache_write' => 0, 'cache_read' => 0, 'output' => 0, 'total' => 0, 'last' => 0, 'cost' => 0.0];
    $total = $zero + ['cost_by' => array_fill_keys($fields, 0.0)]; $by = ['agent' => [], 'model' => [], 'day' => [], 'session' => []];
    $unpriced = [];
    foreach ($msgs as $m) {
        $m['day'] = (new DateTime('@' . $m['ts']))->setTimezone($tz)->format('Y-m-d');
        $c = costOf($m);
        if ($c === null) $unpriced[$m['model']] = true;
        else foreach ($fields as $f) $total['cost_by'][$f] += $c[$f];
        $m['cost'] = $c ? array_sum($c) : 0.0;
        $add = function (&$r) use ($m, $fields) {
            $r['calls']++; $r['last'] = max($r['last'], $m['ts']); $r['cost'] += $m['cost'];
            foreach ($fields as $f) { $r[$f] += $m[$f]; $r['total'] += $m[$f]; }
        };
        $add($total);
        foreach ($by as $k => $_) {
            $by[$k][$m[$k]] ??= ['name' => $m[$k]] + $zero;
            $add($by[$k][$m[$k]]);
        }
    }
    foreach ($by as $k => $rows) {
        $rows = array_values($rows);
        usort($rows, fn($a, $b) => $k === 'day' ? strcmp($b['name'], $a['name']) : $b['total'] <=> $a['total']);
        $by[$k] = $rows;
    }
    $sessions = count($by['session']);
    $by['session'] = array_slice($by['session'], 0, 50);
    foreach ($by['session'] as &$s) $s['title'] = $titles[$s['name']] ?? '';
    unset($s);
    out(['total' => $total, 'by' => $by, 'sessions' => $sessions, 'dir' => $dir, 'found' => is_dir($dir), 'unpriced' => array_keys($unpriced)]);
}

// ---------- Chạy Claude ----------
$MODES  = ['plan', 'default', 'acceptEdits'];
$MODELS = ['', 'sonnet', 'opus', 'haiku'];
// Model Ollama có sẵn trên máy. Bỏ model cloud (không chạy trên máy) và model không sinh văn bản.
function localModels() {
    $ctx = stream_context_create(['http' => ['timeout' => 3]]);
    $j = json_decode(@file_get_contents('http://127.0.0.1:11434/api/tags', false, $ctx) ?: '', true);
    if (!is_array($j)) return null;   // Ollama chưa chạy
    $list = [];
    foreach ($j['models'] ?? [] as $m) {
        $name = $m['name'] ?? '';
        if ($name === '' || !empty($m['remote_host']) || preg_match('/[:-]cloud$/', $name)) continue;
        if (isset($m['capabilities']) && !in_array('completion', $m['capabilities'], true)) continue;
        $list[] = $name;
    }
    return $list;
}
if ($path === '/api/local' && $method === 'GET') {
    $m = localModels();
    out(['running' => $m !== null, 'models' => $m ?? []]);
}
function runDir($id) {
    global $RUNS;
    if (!preg_match('/^[0-9]{8}-[0-9]{6}-[a-f0-9]{4}$/', (string)$id)) out(['error' => 'Mã lượt chạy không hợp lệ.'], 400);
    return $RUNS . '/' . $id;
}
// Mã phiên Claude của một lượt chạy, lấy từ các dòng đầu của đầu ra
function canResume($sid) { return $sid !== '' && is_file(transcriptDir() . '/' . $sid . '.jsonl'); }
function runSession($d) {
    $fh = @fopen("$d/output.jsonl", 'r'); if (!$fh) return '';
    $sid = '';
    for ($i = 0; $i < 20 && ($l = fgets($fh)) !== false; $i++)
        if (preg_match('/"session_id":"([0-9a-f]{8}(?:-[0-9a-f]{4}){3}-[0-9a-f]{12})"/', $l, $m)) { $sid = $m[1]; break; }
    fclose($fh);
    return $sid;
}
// ---------- Cuộc trò chuyện ----------
// Mỗi lượt chạy thuộc một cuộc trò chuyện (thread). Lượt cũ chưa có thread thì nối theo phiên Claude được tiếp tục.
function allRuns() {
    global $RUNS;
    $list = [];
    foreach (glob($RUNS . '/*', GLOB_ONLYDIR) ?: [] as $d) {
        $m = readJson("$d/meta.json"); if (empty($m['id'])) continue;
        $list[] = $m + ['status' => readJson("$d/status.json")];
    }
    return $list;   // cũ trước, mới sau (tên thư mục theo thời gian)
}
function threadMap($runs) {
    global $RUNS;
    $bySess = []; $map = [];
    foreach ($runs as $r) {
        $res = $r['resume'] ?? '';
        $t = $r['thread'] ?? ($res !== '' && isset($bySess[$res]) ? $bySess[$res] : $r['id']);
        $map[$r['id']] = $t;
        $s = runSession($RUNS . '/' . $r['id']);
        if ($s !== '') $bySess[$s] = $t;
        if ($res !== '') $bySess[$res] = $t;
    }
    return $map;
}
// Tin nhắn trước đó của một cuộc trò chuyện với model local (Ollama không tự nhớ)
function localHistory($ids) {
    global $RUNS;
    $msgs = [];
    foreach ($ids as $id) {
        $d = $RUNS . '/' . $id; $txt = '';
        foreach (@file("$d/output.jsonl") ?: [] as $l) {
            $j = json_decode($l, true);
            if (($j['type'] ?? '') === 'local_delta') $txt .= $j['text'];
        }
        if ($txt === '') continue;
        $msgs[] = ['role' => 'user', 'content' => (string)@file_get_contents("$d/prompt.txt")];
        $msgs[] = ['role' => 'assistant', 'content' => $txt];
    }
    // Ngữ cảnh model local nhỏ: giữ các lượt gần nhất, tối đa khoảng 6.000 ký tự
    while (count($msgs) > 2 && array_sum(array_map(fn($m) => mb_strlen($m['content']), $msgs)) > 6000) array_splice($msgs, 0, 2);
    return $msgs;
}
if ($path === '/api/threads' && $method === 'GET') {
    $runs = allRuns(); $map = threadMap($runs); $th = [];
    foreach ($runs as $r) {
        $t = $map[$r['id']];
        $th[$t] ??= ['id' => $t, 'title' => $r['ask'] ?? $r['prompt'] ?? '', 'runs' => []];
        $th[$t]['runs'][] = $r['id'];
        $th[$t]['last'] = $r['started'] ?? '';
        $th[$t]['lastRun'] = ['agent' => $r['agent'] ?? '', 'team' => !empty($r['team']), 'mode' => $r['mode'] ?? '',
            'model' => $r['model'] ?? '', 'local' => !empty($r['local']), 'state' => $r['status']['state'] ?? ''];
    }
    $th = array_values($th);
    usort($th, fn($a, $b) => strcmp($b['last'], $a['last']));
    out(['threads' => array_slice($th, 0, 200)]);
}
if ($path === '/api/thread/delete' && $method === 'POST') {
    // Không xóa hẳn: chuyển sang runs-trash/
    $id = (string)(body()['id'] ?? ''); runDir($id);
    $runs = allRuns(); $map = threadMap($runs);
    $trash = $MON . '/runs-trash'; if (!is_dir($trash)) mkdir($trash, 0777, true);
    $n = 0;
    foreach ($runs as $r) {
        if ($map[$r['id']] !== $id) continue;
        if (in_array($r['status']['state'] ?? '', ['starting', 'running'], true)) out(['error' => 'Cuộc trò chuyện đang chạy. Bấm Dừng trước.'], 409);
    }
    foreach ($runs as $r) if ($map[$r['id']] === $id && @rename($RUNS . '/' . $r['id'], $trash . '/' . $r['id'])) $n++;
    out(['ok' => true, 'moved' => $n]);
}

// Mở hộp thoại chọn thư mục của Windows ngay trên máy này (server chỉ nghe 127.0.0.1)
if ($path === '/api/pickdir' && $method === 'POST') {
    if (!$IS_WIN) out(['error' => 'Hộp thoại chọn thư mục chỉ có trên Windows. Hãy gõ đường dẫn vào ô.'], 400);
    $start = projectDir(body()['start'] ?? '');
    $start = ($start === '' || $start[0] === '!') ? $ROOT : $start;
    $ps = "Add-Type -AssemblyName System.Windows.Forms\n"
        . "[Console]::OutputEncoding = [Text.Encoding]::UTF8\n"
        . "\$owner = New-Object System.Windows.Forms.Form -Property @{ TopMost = \$true; ShowInTaskbar = \$false }\n"
        . "\$d = New-Object System.Windows.Forms.FolderBrowserDialog\n"
        . "\$d.Description = 'Chọn thư mục project (có thể bấm Make New Folder để tạo mới)'\n"
        . "\$d.ShowNewFolderButton = \$true\n"
        . "\$d.SelectedPath = '" . str_replace("'", "''", str_replace('/', '\\', $start)) . "'\n"
        . "if (\$d.ShowDialog(\$owner) -eq 'OK') { \$d.SelectedPath }\n";
    // -EncodedCommand (UTF-16LE base64): không phải lo dấu ngoặc hay tiếng Việt trên dòng lệnh
    $enc = base64_encode(mb_convert_encoding($ps, 'UTF-16LE', 'UTF-8'));
    $res = trim((string)shell_exec('powershell -NoProfile -STA -ExecutionPolicy Bypass -EncodedCommand ' . $enc));
    if ($res === '') out(['dir' => '']);   // người dùng bấm Hủy
    $dir = projectDir($res);
    if ($dir !== '' && $dir[0] === '!') out(['error' => substr($dir, 1)], 400);
    out(['dir' => $dir]);
}

if ($path === '/api/run' && $method === 'POST') {
    $b = body();
    // Thư mục project (tùy chọn): Claude vẫn chạy trong repo này (giữ agent, hook theo dõi), được cấp thêm quyền vào thư mục đó
    $pdir = projectDir($b['dir'] ?? '');
    if ($pdir !== '' && $pdir[0] === '!') out(['error' => substr($pdir, 1)], 400);
    if ($pdir !== '' && strcasecmp($pdir, str_replace('\\', '/', $ROOT)) === 0) $pdir = '';
    $prompt = trim((string)($b['prompt'] ?? ''));
    if ($prompt === '') out(['error' => 'Chưa nhập yêu cầu.'], 400);
    $ask = trim((string)($b['ask'] ?? '')) ?: $prompt;   // nội dung người dùng gõ (prompt có thể đã được bọc thêm hướng dẫn)
    $thread = ''; $hist = [];
    $mode  = $b['mode'] ?? 'plan';  if (!in_array($mode, $MODES, true)) $mode = 'plan';
    $model = (string)($b['model'] ?? '');
    $agent = (string)($b['agent'] ?? '');
    $local = strpos($model, 'ollama:') === 0;
    if ($local) {
        $model = substr($model, 7); $mode = 'local';
        $have = localModels();
        if ($have === null) out(['error' => 'Ollama chưa chạy. Mở ứng dụng Ollama rồi thử lại.'], 400);
        if (!in_array($model, $have, true)) out(['error' => 'Máy này không có model ' . $model . '.'], 400);
        // Ngữ cảnh của lượt chạy local là 8192 token; dài hơn sẽ bị Ollama cắt mất mà không báo
        if (mb_strlen($prompt) > 12000) out(['error' => 'Yêu cầu quá dài cho model local (tối đa 12.000 ký tự).'], 400);
    } elseif (!in_array($model, $MODELS, true)) $model = '';
    if ($agent !== '' && !is_file(agentFile($agent))) out(['error' => 'Không tìm thấy agent.'], 400);
    // Tiếp tục phiên của một lượt chạy trước
    $resume = ''; $handoff = false;
    if (!empty($b['resume'])) {
        $prevDir = runDir($b['resume']); $prev = readJson("$prevDir/meta.json");
        if (empty($prev['id'])) out(['error' => 'Không tìm thấy lượt chạy trước.'], 404);
        $runs = allRuns(); $map = threadMap($runs); $thread = $map[$prev['id']] ?? $prev['id'];
        $ids = array_keys(array_filter($map, fn($t) => $t === $thread));
        foreach ($runs as $r)
            if (in_array($r['id'], $ids, true) && in_array($r['status']['state'] ?? '', ['starting', 'running'], true))
                out(['error' => 'Cuộc trò chuyện này đang chạy. Chờ xong hoặc bấm Dừng trước.'], 409);
        if ($local !== !empty($prev['local']))
            out(['error' => 'Không đổi giữa model local và Claude trong cùng một cuộc trò chuyện. Hãy tạo cuộc trò chuyện mới.'], 400);
    }
    if (!empty($b['resume']) && $local) {
        $hist = localHistory($ids);
    } elseif (!empty($b['resume'])) {
        $resume = runSession($prevDir);
        if (!canResume($resume)) out(['error' => 'Phiên này không còn trên máy hoặc thuộc thư mục khác, không tiếp tục được.'], 400);
        foreach (glob($RUNS . '/*', GLOB_ONLYDIR) ?: [] as $x)
            if (in_array(readJson("$x/status.json")['state'] ?? '', ['starting', 'running'], true)
                && (runSession($x) === $resume || (readJson("$x/meta.json")['resume'] ?? '') === $resume))
                out(['error' => 'Phiên này đang chạy. Chờ xong hoặc bấm Dừng trước.'], 409);
        // Claude Code nhớ agent của phiên cũ; muốn chuyển về phiên chính phải chỉ định rõ
        $handoff = $agent === '' && (!empty($prev['agent']) || !empty($prev['handoff']));
    }
    // Quyền người dùng cấp thêm cho riêng lượt chạy này (sau khi bị từ chối), ví dụ "Bash(npm test)"
    $allow = [];
    if (!$local && is_array($b['allow'] ?? null)) {
        foreach (array_slice($b['allow'], 0, 20) as $rule) {
            if (!is_string($rule) || strlen($rule) > 300 || preg_match('/[\x00-\x1F\x7F]/', $rule)) continue;
            if (!preg_match('/^(Bash|Edit|Write|MultiEdit|NotebookEdit|Read|Glob|Grep|WebFetch|WebSearch|Skill|mcp__[A-Za-z0-9_\-]+)(\(.+\))?$/s', $rule)) continue;
            if (!in_array($rule, $allow, true)) $allow[] = $rule;
        }
    }
    $id = date('Ymd-His') . '-' . bin2hex(random_bytes(2));
    $d = $RUNS . '/' . $id; mkdir($d, 0777, true);
    $shown = $prompt;   // bản không có phần dặn thư mục, để hiển thị
    if ($pdir !== '' && !$local)
        $prompt = "THƯ MỤC PROJECT: $pdir\n"
            . "Người dùng đã chọn thư mục này cho công việc. Tạo và sửa mọi file của project trong thư mục này (dùng đường dẫn đầy đủ), "
            . "chạy lệnh (composer, npm, artisan, git...) với thư mục làm việc là thư mục này. Không tạo project ở thư mục khác.\n\n---\n" . $prompt;
    file_put_contents("$d/prompt.txt", $prompt);
    if ($allow) writeJson("$d/settings.json", ['permissions' => ['allow' => $allow]]);
    if ($hist) writeJson("$d/history.json", $hist);
    // Model local đóng vai agent: dùng hướng dẫn trong file agent làm vai trò, nhưng không có công cụ nào
    if ($local && $agent !== '') {
        $role = trim(preg_replace('/^(\xEF\xBB\xBF)?---.*?\n---\s*/s', '', (string)file_get_contents(agentFile($agent))));
        file_put_contents("$d/system.txt", "Bạn đang đóng vai agent \"$agent\" theo hướng dẫn bên dưới.\n"
            . "Lưu ý: bạn KHÔNG đọc hay sửa được file, KHÔNG chạy được lệnh, KHÔNG gọi được agent khác. Chỉ trả lời bằng văn bản, dựa trên nội dung người dùng gửi. "
            . "Bước nào trong hướng dẫn cần đọc file, chạy lệnh hay ghi file thì thay bằng: đưa nội dung hoàn chỉnh để người dùng tự lưu, hoặc nói rõ người dùng cần gửi thêm gì. "
            . "Trả lời bằng tiếng Việt trừ khi được yêu cầu khác.\n\n===== HƯỚNG DẪN CỦA AGENT =====\n" . $role);
    }
    writeJson("$d/meta.json", ['id' => $id, 'thread' => $thread ?: $id, 'agent' => $agent, 'team' => !empty($b['team']) && !$local,
        'mode' => $mode, 'model' => $model, 'local' => $local, 'resume' => $resume, 'handoff' => $handoff, 'allow' => $allow, 'dir' => $local ? '' : $pdir,
        'prompt' => mb_substr($shown, 0, 200), 'ask' => mb_substr($ask, 0, 4000), 'started' => date('c')]);
    writeJson("$d/status.json", ['state' => 'starting']);
    $runner = $MON . '/runner.php';
    if ($IS_WIN) {
        pclose(popen('start "" /B "' . PHP_BINARY . '" "' . $runner . '" ' . $id, 'r'));
    } else {
        exec(escapeshellarg(PHP_BINARY) . ' ' . escapeshellarg($runner) . ' ' . $id . ' > /dev/null 2>&1 &');
    }
    out(['id' => $id, 'thread' => $thread ?: $id]);
}
if ($path === '/api/runs' && $method === 'GET') {
    $list = [];
    foreach (array_reverse(glob($RUNS . '/*', GLOB_ONLYDIR) ?: []) as $d) {
        $list[] = readJson("$d/meta.json") + ['status' => readJson("$d/status.json")];
        if (count($list) >= 30) break;
    }
    out(['runs' => $list]);
}
if ($path === '/api/run' && $method === 'GET') {
    $d = runDir($_GET['id'] ?? '');
    if (!is_dir($d)) out(['error' => 'Không tìm thấy.'], 404);
    $since = max(0, (int)($_GET['since'] ?? 0));
    $f = "$d/output.jsonl"; $chunk = '';
    if (is_file($f)) {
        $fh = fopen($f, 'r'); fseek($fh, $since); $chunk = stream_get_contents($fh, 512 * 1024); fclose($fh);
        $p = strrpos($chunk, "\n"); $chunk = $p === false ? '' : substr($chunk, 0, $p + 1);
    }
    $lines = [];
    foreach (explode("\n", $chunk) as $l) {
        if ($l === '') continue;
        $j = json_decode($l, true);
        $lines[] = $j ?: ['type' => 'raw', 'text' => $l];
    }
    $err = is_file("$d/stderr.txt") ? mb_substr(file_get_contents("$d/stderr.txt"), -3000) : '';
    $meta = readJson("$d/meta.json");
    if (!isset($meta['ask'])) $meta['ask'] = (string)@file_get_contents("$d/prompt.txt");
    out(['meta' => $meta, 'status' => readJson("$d/status.json"),
         'lines' => $lines, 'next' => $since + strlen($chunk), 'stderr' => $err,
         'can_resume' => empty(readJson("$d/meta.json")['local']) && canResume(runSession($d))]);
}
if ($path === '/api/run/stop' && $method === 'POST') {
    $d = runDir(body()['id'] ?? '');
    $st = readJson("$d/status.json");
    $pid = (int)($st['pid'] ?? 0);
    if ($pid > 0 && ($st['state'] ?? '') === 'running') {
        if ($IS_WIN) exec("taskkill /PID $pid /T /F 2>&1");
        else exec("pkill -TERM -P $pid; kill -TERM $pid 2>&1");
        $st['state'] = 'stopped'; $st['ended'] = date('c');
        writeJson("$d/status.json", $st);
    }
    out(['ok' => true]);
}

if (strpos($path, '/api/') === 0) out(['error' => 'Không có API này.'], 404);
http_response_code(404); echo 'Not found';
