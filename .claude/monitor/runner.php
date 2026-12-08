<?php
/**
 * Chạy một lượt `claude -p` ở nền cho bảng điều khiển. Được server.php gọi, không chạy tay.
 * Đầu ra (stream-json) ghi vào runs/<id>/output.jsonl
 */
$id = $argv[1] ?? '';
if (!preg_match('/^[0-9]{8}-[0-9]{6}-[a-f0-9]{4}$/', $id)) exit(1);
$ROOT = dirname(__DIR__, 2);
$d = __DIR__ . '/runs/' . $id;
$meta = json_decode(@file_get_contents("$d/meta.json"), true) ?: [];
$IS_WIN = strncasecmp(PHP_OS, 'WIN', 3) === 0;

function status($d, $data) {
    $cur = json_decode(@file_get_contents("$d/status.json"), true) ?: [];
    if (($cur['state'] ?? '') === 'stopped') return;   // người dùng đã dừng
    file_put_contents("$d/status.json", json_encode($data + $cur, JSON_PRETTY_PRINT));
}

// ---------- Model local (Ollama) ----------
// Hỏi đáp trực tiếp, không qua Claude Code: không đọc/sửa file, không dùng tool, không tốn token Claude.
if (!empty($meta['local'])) {
    set_time_limit(0);
    $t0 = microtime(true); $model = $meta['model'];
    $emit = fn($x) => file_put_contents("$d/output.jsonl", json_encode($x, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES | JSON_INVALID_UTF8_SUBSTITUTE) . "\n", FILE_APPEND);
    $fail = function ($msg) use ($d) { status($d, ['state' => 'error', 'error' => $msg, 'ended' => date('c')]); exit(1); };
    status($d, ['state' => 'running', 'pid' => getmypid(), 'started' => date('c')]);
    $emit(['type' => 'system', 'subtype' => 'init', 'model' => $model, 'permissionMode' => 'chạy trên máy']);
    $req = json_encode(['model' => $model, 'stream' => true, 'think' => false,
        'options' => ['num_ctx' => 12288, 'num_predict' => 2048],
        'messages' => array_merge(
            // Vai trò: hướng dẫn của agent nếu người dùng chọn agent (server.php ghi system.txt), không thì trợ lý chung
            [['role' => 'system', 'content' => @file_get_contents("$d/system.txt") ?: 'Bạn là trợ lý cho lập trình viên. Trả lời ngắn gọn, đúng trọng tâm, bằng tiếng Việt trừ khi được yêu cầu khác. Bạn không đọc được file hay chạy lệnh; chỉ dùng nội dung người dùng gửi.']],
            // Các tin nhắn trước trong cùng cuộc trò chuyện (server.php chuẩn bị)
            json_decode(@file_get_contents("$d/history.json") ?: '[]', true) ?: [],
            [['role' => 'user', 'content' => file_get_contents("$d/prompt.txt")]]
        )], JSON_UNESCAPED_UNICODE | JSON_INVALID_UTF8_SUBSTITUTE);
    $ctx = stream_context_create(['http' => ['method' => 'POST', 'header' => "Content-Type: application/json\r\n",
        'content' => $req, 'timeout' => 1800, 'ignore_errors' => true]]);
    $fh = @fopen('http://127.0.0.1:11434/api/chat', 'r', false, $ctx);
    if (!$fh) $fail('Không kết nối được Ollama. Mở ứng dụng Ollama rồi thử lại.');
    $buf = ''; $last = microtime(true); $end = null;
    while (($l = fgets($fh)) !== false) {
        $j = json_decode($l, true);
        if (isset($j['error'])) $fail('Ollama báo lỗi: ' . (is_string($j['error']) ? $j['error'] : json_encode($j['error'])));
        $buf .= $j['message']['content'] ?? '';
        if (!empty($j['done'])) $end = $j;
        if ($buf !== '' && ($end || microtime(true) - $last > 0.7)) { $emit(['type' => 'local_delta', 'text' => $buf]); $buf = ''; $last = microtime(true); }
        if ($end) break;
    }
    fclose($fh);
    if (!$end) $fail('Ollama ngắt kết nối giữa chừng.');
    if (($end['done_reason'] ?? '') === 'length') $emit(['type' => 'raw', 'text' => '⚠ Câu trả lời bị cắt vì đạt giới hạn độ dài.']);
    $emit(['type' => 'result', 'is_error' => false, 'local' => true, 'duration_ms' => (int)((microtime(true) - $t0) * 1000),
        'modelUsage' => [$model => ['inputTokens' => $end['prompt_eval_count'] ?? 0, 'outputTokens' => $end['eval_count'] ?? 0]]]);
    status($d, ['state' => 'done', 'exit' => 0, 'ended' => date('c')]);
    exit(0);
}

// Mọi giá trị đều đã được server.php kiểm tra theo danh sách cho phép
$cmd = 'claude -p --output-format stream-json --verbose';
$cmd .= ' --permission-mode ' . ($meta['mode'] ?? 'plan');
if (!empty($meta['model'])) $cmd .= ' --model ' . $meta['model'];
if (!empty($meta['agent'])) $cmd .= ' --agent ' . $meta['agent'];
elseif (!empty($meta['handoff'])) $cmd .= ' --agent claude';   // chuyển từ agent cũ về phiên chính
if (!empty($meta['resume'])) $cmd .= ' --resume ' . $meta['resume'];
// Thư mục project người dùng chọn: server.php đã kiểm tra (đường dẫn đầy đủ, đã tồn tại, không có ký tự lạ)
if (!empty($meta['dir']) && is_dir($meta['dir'])) $cmd .= ' --add-dir "' . $meta['dir'] . '"';
// Quyền cấp thêm cho lượt này: server.php đã kiểm tra và ghi vào file, không đưa nội dung lên dòng lệnh
if (is_file("$d/settings.json")) $cmd .= ' --settings "' . str_replace('\\', '/', "$d/settings.json") . '"';

$desc = [
    0 => ['file', "$d/prompt.txt", 'r'],   // yêu cầu đi qua stdin, không qua dòng lệnh
    1 => ['file', "$d/output.jsonl", 'a'],
    2 => ['file', "$d/stderr.txt", 'a'],
];
$env = null; // kế thừa môi trường hiện tại
$p = proc_open($cmd, $desc, $pipes, $ROOT, $env);
if (!is_resource($p)) {
    status($d, ['state' => 'error', 'error' => 'Không chạy được lệnh claude. Kiểm tra claude đã có trong PATH.', 'ended' => date('c')]);
    exit(1);
}
$st = proc_get_status($p);
status($d, ['state' => 'running', 'pid' => $st['pid'], 'cmd' => $cmd, 'started' => date('c')]);
$exit = -1;
while (true) {
    $st = proc_get_status($p);
    if (!$st['running']) { $exit = $st['exitcode']; break; }
    usleep(300000);
}
proc_close($p);
status($d, ['state' => $exit === 0 ? 'done' : 'error', 'exit' => $exit, 'ended' => date('c')]);
