# Bộ agent Claude Code cho dự án Laravel

## Cấu trúc trong repo

```
<repo>\
├─ CLAUDE.md                  ← dán nội dung file CLAUDE.md đi kèm vào đây
└─ .claude\
   ├─ settings.json           ← bật Agent Teams (file settings/settings.json đi kèm)
   └─ agents\
      ├─ business-analyst.md
      ├─ project-manager.md
      ├─ database-developer.md
      ├─ laravel-backend.md
      ├─ frontend-developer.md
      ├─ qa-tester.md
      ├─ security-reviewer.md
      └─ seo-writer.md
   └─ monitor\                ← bảng điều khiển (thư mục monitor đi kèm)
      ├─ start.bat            ← bấm đúp để mở
      ├─ server.php, runner.php, log-event.php, index.html, assets (Bootstrap 5 đi kèm)
      └─ .gitignore
```

## Cài đặt
1. Chép 8 file agent vào `<repo>\.claude\agents\`.
2. Chép `settings/settings.json` thành `<repo>\.claude\settings.json`. Nếu file này đã có, chỉ thêm dòng `"CLAUDE_CODE_EXPERIMENTAL_AGENT_TEAMS": "1"` vào mục `"env"`.
3. Dán nội dung `CLAUDE.md` vào cuối file `CLAUDE.md` ở thư mục gốc repo.
4. Cập nhật Claude Code lên bản mới nhất (`claude update`), mở lại Claude Code trong repo, gõ `/agents` để kiểm tra.
5. Commit `.claude/` và `CLAUDE.md` vào git.

Lưu ý: lưu file dạng UTF-8 **không BOM**.

## Hai cách cho các agent làm việc cùng nhau

### Cách 1: Agent Teams (các agent nhắn tin trực tiếp cho nhau)
Tính năng thử nghiệm của Claude Code. Mỗi teammate là một phiên Claude riêng, có công cụ `SendMessage` để nhắn nhau theo tên và dùng chung một danh sách task.

Câu lệnh mẫu:
> Làm theo team: thêm chức năng quản lý đơn hàng (CRUD + API + trang danh sách). Spawn project-manager lập kế hoạch trước, sau đó spawn các teammate cần thiết theo agent type cùng tên.

Luồng nhắn tin:
- `project-manager` → lead: kế hoạch, task kèm phụ thuộc.
- `database-developer` → `laravel-backend`: bảng, cột, kiểu dữ liệu.
- `laravel-backend` → `frontend-developer`: API contract.
- `qa-tester` / `security-reviewer` → người cần sửa: lỗi, bước tái hiện. Người sửa nhắn lại để kiểm tra lại.

Cách xem và nhắn cho từng teammate: dùng phím mũi tên trong bảng agent, Enter để nhắn. Trên Windows teammate chạy chung một cửa sổ (in-process); chế độ chia ô cửa sổ cần tmux hoặc iTerm2.

Hạn chế cần biết:
- Chỉ chạy ở chế độ tương tác, không chạy với `claude -p`.
- `/resume` không khôi phục teammate. Nếu phiên bị gián đoạn, cần spawn lại.
- Mỗi phiên chỉ có một team; teammate không tạo được team con.
- Tốn token hơn nhiều, vì mỗi teammate là một phiên riêng. Chỉ dùng cho tính năng lớn, cần nhiều vai trò.
- Yêu cầu cấp quyền của teammate hiện ở phiên chính.

### Cách 2: Subagent thông thường (mặc định)
Không cần bật gì thêm. Subagent không nhắn được cho nhau; phiên chính gọi từng agent và chuyển báo cáo của agent trước sang agent sau, theo quy trình trong `CLAUDE.md`. Rẻ và ổn định hơn, phù hợp việc nhỏ.

Mỗi agent tự nhận biết mình đang ở chế độ nào (có `SendMessage` hay không) và làm theo mục "Giao tiếp với agent khác" trong file của nó.

## Danh sách agent

| Agent | Vai trò | Model | Quyền tools | Tự động gọi |
|---|---|---|---|---|
| `business-analyst` | Làm rõ yêu cầu nghiệp vụ: user story, tiêu chí chấp nhận, quy tắc nghiệp vụ, câu hỏi còn mở. Chỉ ghi Markdown trong `docs/requirements/`. | sonnet | Read, Grep, Glob, Write, Edit | Không |
| `project-manager` | Phân tích yêu cầu, lập kế hoạch, tạo task, theo dõi tiến độ. Không sửa file. | sonnet | Read, Grep, Glob | Không |
| `database-developer` | Schema, migration, index, tối ưu query. | sonnet | Đầy đủ | Không |
| `laravel-backend` | Route, controller, service, model, API, auth. | sonnet | Đầy đủ | Không |
| `frontend-developer` | Blade, CSS/JS, component. Chỉ sửa `resources/`, `public/`. | sonnet | Đầy đủ (giới hạn bằng hướng dẫn) | Không |
| `qa-tester` | Viết và chạy test, báo lỗi. Chỉ ghi trong `tests/`. | sonnet | Read, Grep, Glob, Bash, Write, Edit | Có |
| `security-reviewer` | Rà soát bảo mật, chỉ đọc. | opus | Read, Grep, Glob | Có |
| `seo-writer` | Viết và cải thiện bài SEO. Chỉ ghi Markdown trong `content/`. | sonnet | Read, Grep, Glob, Write, Edit, WebSearch, WebFetch | Không |

Khi chạy làm teammate, Claude Code vẫn áp dụng `tools` và `model` trong file agent, và ở chế độ chạy chung cửa sổ (mặc định trên Windows) sẽ tự cấp thêm `SendMessage` và công cụ task, nên cả agent chỉ đọc vẫn nhắn tin được.

## Bảng điều khiển agent (giao diện local)

Một trang web chạy trên máy anh (chỉ `127.0.0.1`, không ai khác truy cập được), dùng PHP có sẵn của dự án Laravel, không cần cài thêm gì.

**Mở:** bấm đúp `.claude\monitor\start.bat`. Trình duyệt tự mở `http://127.0.0.1:8765`. Đóng cửa sổ đen để tắt. (macOS/Linux: `.claude/monitor/start.sh`.)

**5 tab:**
- **Hoạt động:** văn phòng, mỗi agent là một nhân viên ngồi ở bàn riêng (đang làm / gặp lỗi / đang chờ / xong việc / nghỉ) với bong bóng ghi việc đang làm; bấm vào nhân viên để lọc dòng thời gian, bấm "Giao việc" để chạy lệnh với agent đó. Bên dưới là chi tiết từng phiên, dòng thời gian mọi thao tác có lọc theo agent và loại, tin nhắn giữa các agent, task. Tự cập nhật mỗi 1,5 giây.
- **Chạy lệnh:** chọn agent, quyền (chỉ lập kế hoạch / cho phép sửa file), model, gõ yêu cầu rồi bấm Chạy. Xem kết quả trực tiếp, có nút Dừng và lịch sử các lần chạy. Chạy bằng `claude -p` nên không tạo Agent Teams.
  Xong một lượt, bấm **Tiếp tục phiên này** để trả lời câu hỏi của Claude, hoặc **Duyệt kế hoạch** để làm luôn (agent chỉ đọc như `project-manager` sẽ giao lại cho phiên chính). Bấm Chạy bình thường luôn tạo phiên mới, không nhớ lượt trước.
  Mục Model có thêm nhóm **Local (Ollama)**: hỏi thẳng model trên máy, không tốn token Claude, nhưng không dùng agent và không đọc/sửa file. Cần Ollama đang chạy. Các lượt này không tính vào tab Token.
- **Token:** số token đã dùng (input, ghi cache, đọc cache, output) theo agent, model, ngày và phiên; lọc hôm nay / 7 ngày / 30 ngày / tất cả. Lấy từ transcript Claude Code lưu trên máy cho repo này, không cần bật theo dõi.
- **Agent:** xem và sửa các file agent, tạo agent mới. Mỗi lần lưu có kiểm tra `name`/`description` và sao lưu bản cũ vào `.claude/monitor/backups/`.
- **Cài đặt:** bật/tắt **Theo dõi hoạt động** (thêm hook vào `.claude/settings.local.json`, chỉ máy này) và **Agent Teams** (ghi vào `.claude/settings.json`), kiểm tra lệnh `claude`, xóa nhật ký.

**Lần đầu dùng:** mở bảng điều khiển → tab Cài đặt → bật "Theo dõi hoạt động" → **mở lại Claude Code**. Từ đó mọi thao tác của phiên chính, subagent và teammate được ghi vào `.claude/monitor/events.jsonl`.

**An toàn:**
- Chỉ nghe ở `127.0.0.1`, kiểm tra Host và cần token ngẫu nhiên cho mọi thao tác, nên trang web lạ không gọi vào được.
- Nhật ký chỉ ghi tóm tắt: đường dẫn file, lệnh đã cắt ngắn. Không ghi nội dung file hay kết quả tool. Mật khẩu, token, API key, `APP_KEY` được che thành `***`. Đọc `.env` được đánh dấu ⚠.
- Không đọc hay sửa `.env`. Trình sửa chỉ làm việc với `.claude/agents/`.
- `events.jsonl`, `runs/`, `backups/`, `.token` đã nằm trong `.gitignore` của thư mục monitor.

**Yêu cầu:** PHP 8 có trong PATH (Laragon/XAMPP: thêm thư mục chứa `php.exe` vào PATH), Claude Code bản mới (`claude update`, hook dùng trường `args`), lệnh `claude` chạy được trong terminal.

**Sự cố thường gặp:**
- Tab Hoạt động trống sau khi bật theo dõi: chưa mở lại Claude Code, hoặc Claude Code quá cũ.
- Chạy lệnh báo lỗi không tìm thấy `claude`: bấm "Kiểm tra lệnh claude" ở tab Cài đặt; mở lại `start.bat` sau khi cài Claude Code.
- Cổng 8765 bị chiếm: sửa `set PORT=` trong `start.bat`.

## Tài liệu
- Agent Teams: https://code.claude.com/docs/en/agent-teams
- Subagents: https://code.claude.com/docs/en/agents
- Hooks: https://code.claude.com/docs/en/hooks
