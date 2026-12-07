<?php
/**
 * Claude Code hook: ghi mỗi sự kiện vào .claude/monitor/events.jsonl
 * Không ghi nội dung file, kết quả tool hay secret. Chỉ ghi tóm tắt đã che.
 * Hook này không bao giờ chặn Claude: luôn thoát với mã 0.
 */
error_reporting(0);
$raw = stream_get_contents(STDIN);
$in = json_decode($raw ?: '{}', true);
if (!is_array($in)) exit(0);

// File này nằm ở <repo>/.claude/monitor/ nên thư mục gốc repo là 2 cấp trên
$dir  = __DIR__;
$root = dirname(__DIR__, 2);
if (!is_dir($dir)) @mkdir($dir, 0777, true);
$file = $dir . '/events.jsonl';

// Xoay vòng file khi quá 5 MB
if (is_file($file) && filesize($file) > 5 * 1024 * 1024) {
    @rename($file, $dir . '/events-' . date('Ymd-His') . '.jsonl');
}

function mask($s) {
    $s = (string)$s;
    $patterns = [
        '/(Bearer\s+)[A-Za-z0-9\-\._~\+\/]+=*/i' => '$1***',
        '/((?:password|passwd|pwd|secret|token|api[_-]?key|app_key|access[_-]?key|private[_-]?key|client[_-]?secret)\s*[:=]\s*["\']?)[^\s"\'&,;]+/i' => '$1***',
        '/(--?(?:password|token|key|secret)[= ])\S+/i' => '$1***',
        '/base64:[A-Za-z0-9\+\/=]{20,}/' => 'base64:***',
        '/\b(sk|pk|rk)[-_][A-Za-z0-9_\-]{16,}/' => '$1-***',
        '/\bgh[pousr]_[A-Za-z0-9]{20,}/' => 'gh*_***',
        '/\bAKIA[0-9A-Z]{16}\b/' => 'AKIA***',
        '/(mysql|pgsql|postgres|redis|mongodb):\/\/[^@\s]+@/i' => '$1://***@',
    ];
    return preg_replace(array_keys($patterns), array_values($patterns), $s);
}
function cut($s, $n = 200) {
    $s = mask(preg_replace('/\s+/u', ' ', (string)$s));
    if (function_exists('mb_strlen')) return mb_strlen($s) > $n ? mb_substr($s, 0, $n) . '…' : $s;
    return strlen($s) > $n * 2 ? substr($s, 0, $n * 2) . '…' : $s;
}
function rel($p, $root) {
    $p = str_replace('\\', '/', (string)$p);
    $r = str_replace('\\', '/', rtrim($root, "/\\")) . '/';
    return stripos($p, $r) === 0 ? substr($p, strlen($r)) : $p;
}
function isSensitivePath($p) {
    return (bool)preg_match('/(^|\/)\.env(\.|$)|\.pem$|\.key$|id_rsa|credentials|auth\.json$/i', (string)$p);
}

$ev = $in['hook_event_name'] ?? 'Unknown';
$out = [
    'ts'      => date('c'),
    'ms'      => (int)round(microtime(true) * 1000),
    'event'   => $ev,
    'session' => substr((string)($in['session_id'] ?? ''), 0, 8),
];
if (!empty($in['agent_id']))   $out['agent_id'] = (string)$in['agent_id'];
if (!empty($in['agent_type'])) $out['agent_type'] = (string)$in['agent_type'];

// Giữ lại các trường đơn giản không rõ trước (vd. task_id, teammate_name), đã cắt ngắn và che
$known = ['session_id','transcript_path','cwd','hook_event_name','permission_mode','agent_id','agent_type',
          'tool_name','tool_input','tool_response','tool_use_id','prompt','last_assistant_message','prompt_id',
          'scratchpad_dir','effort','agent_transcript_path','message','error'];
foreach ($in as $k => $v) {
    if (in_array($k, $known, true)) continue;
    if (is_scalar($v) && $v !== '') $out['extra'][$k] = cut($v, 160);
}

$tool = $in['tool_name'] ?? null;
if ($tool) {
    $out['tool'] = $tool;
    if (!empty($in['tool_use_id'])) $out['tool_use_id'] = $in['tool_use_id'];
    $ti = is_array($in['tool_input'] ?? null) ? $in['tool_input'] : [];
    $sum = '';
    switch ($tool) {
        case 'Bash': case 'PowerShell':
            $sum = cut($ti['command'] ?? '', 200); break;
        case 'Read': case 'Write': case 'Edit': case 'MultiEdit': case 'NotebookEdit':
            $p = rel($ti['file_path'] ?? ($ti['notebook_path'] ?? ''), $root);
            $sum = $p . (isSensitivePath($p) ? '  ⚠ file nhạy cảm' : ''); break;
        case 'Grep': case 'Glob':
            $sum = cut(($ti['pattern'] ?? '') . (isset($ti['path']) ? '  @ ' . rel($ti['path'], $root) : ''), 160); break;
        case 'Agent': case 'Task':
            $sum = trim(($ti['subagent_type'] ?? '') . ' ' . (isset($ti['name']) ? '(' . $ti['name'] . ') ' : '') . cut($ti['description'] ?? '', 120));
            if (!empty($ti['subagent_type'])) $out['spawn_type'] = $ti['subagent_type'];
            if (!empty($ti['name'])) $out['spawn_name'] = $ti['name'];
            break;
        case 'SendMessage':
            $to = $ti['to'] ?? ($ti['recipient'] ?? ($ti['target'] ?? ''));
            $out['to'] = is_scalar($to) ? (string)$to : json_encode($to);
            $msg = $ti['message'] ?? ($ti['content'] ?? ($ti['summary'] ?? ''));
            $sum = cut(is_scalar($msg) ? $msg : json_encode($msg, JSON_UNESCAPED_UNICODE), 300); break;
        case 'TaskCreate': case 'TaskUpdate': case 'TaskGet': case 'TaskList': case 'TodoWrite':
            $parts = [];
            foreach (['taskId','id','subject','title','status','owner','activeForm'] as $k)
                if (isset($ti[$k]) && is_scalar($ti[$k])) $parts[] = "$k=" . cut($ti[$k], 80);
            $sum = implode('  ', $parts); break;
        case 'WebFetch': case 'WebSearch':
            $sum = cut($ti['url'] ?? ($ti['query'] ?? ''), 160); break;
        default:
            $keys = array_slice(array_keys($ti), 0, 4);
            $sum = $keys ? 'tham số: ' . implode(', ', $keys) : '';
    }
    $out['summary'] = $sum;
    if ($ev === 'PostToolUse') {
        $r = $in['tool_response'] ?? null;
        if (is_array($r) && (!empty($r['is_error']) || (isset($r['success']) && $r['success'] === false))) $out['status'] = 'error';
        else $out['status'] = 'ok';
    }
    if ($ev === 'PostToolUseFailure') {
        $out['status'] = 'error';
        if (isset($in['error'])) $out['error'] = cut(is_scalar($in['error']) ? $in['error'] : json_encode($in['error']), 200);
    }
}

if ($ev === 'UserPromptSubmit' && isset($in['prompt'])) $out['summary'] = cut($in['prompt'], 200);
if (isset($in['last_assistant_message'])) $out['summary'] = cut($in['last_assistant_message'], 300);
if ($ev === 'Notification' && isset($in['message'])) $out['summary'] = cut($in['message'], 200);

$fh = @fopen($file, 'a');
if ($fh) {
    if (flock($fh, LOCK_EX)) {
        fwrite($fh, json_encode($out, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES) . "\n");
        flock($fh, LOCK_UN);
    }
    fclose($fh);
}
exit(0);
