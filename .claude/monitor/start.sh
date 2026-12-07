#!/usr/bin/env bash
# Bảng điều khiển agent (macOS/Linux/Git Bash)
cd "$(dirname "$0")/../.." || exit 1
PORT=${PORT:-8765}
echo "Mở http://127.0.0.1:$PORT  (Ctrl+C để tắt)"
php -S 127.0.0.1:$PORT .claude/monitor/server.php
