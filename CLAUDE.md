<!-- Dán phần dưới đây vào cuối file CLAUDE.md ở thư mục gốc repo Laravel (tạo mới nếu chưa có). -->

## Làm việc theo nhóm agent

Dự án có 8 agent trong `.claude/agents/`: `business-analyst`, `project-manager`, `database-developer`, `laravel-backend`, `frontend-developer`, `qa-tester`, `security-reviewer`, `seo-writer`.

`business-analyst` (BA) làm rõ yêu cầu nghiệp vụ trước khi `project-manager` lập kế hoạch: user story, tiêu chí chấp nhận, quy tắc nghiệp vụ, câu hỏi còn mở. Ghi tài liệu vào `docs/requirements/`, không sửa code. Gọi BA trước PM khi yêu cầu mơ hồ, nhiều nghiệp vụ hoặc là tính năng mới lớn; bỏ qua với việc nhỏ, rõ ràng (sửa lỗi, chỉnh giao diện). Chuyển tài liệu của BA vào prompt của `project-manager`, và tiêu chí chấp nhận cho `qa-tester`.

`seo-writer` viết nội dung SEO trong `content/`, làm độc lập với quy trình code. Chỉ gọi khi yêu cầu có phần nội dung bài viết.

### Khi người dùng yêu cầu "làm theo team" (Agent Teams)
Phiên chính là **team lead**, chỉ điều phối, không tự viết code nghiệp vụ.

1. **Lập kế hoạch:** nếu yêu cầu mơ hồ hoặc nặng nghiệp vụ, spawn teammate `business-analyst` trước để làm rõ yêu cầu. Sau đó spawn teammate tên `project-manager` dùng agent type `project-manager`. Chờ kế hoạch, đưa các điểm cần phê duyệt cho người dùng trước khi tiếp tục.
2. **Tạo task** trong danh sách task chung theo kế hoạch, có phụ thuộc: Database → Backend → Frontend → QA/Security.
3. **Spawn teammate cần thiết**, mỗi teammate dùng agent type cùng tên và **đặt tên teammate đúng bằng tên agent** (ví dụ teammate `laravel-backend` dùng agent type `laravel-backend`) để các teammate nhắn nhau được bằng tên. Chỉ spawn vai trò mà kế hoạch cần.
4. **Spawn prompt** phải có: mục tiêu tính năng, tiêu chí hoàn thành, phần việc của teammate đó, file liên quan, và danh sách teammate đang có trong team.
5. **Theo dõi:** để các teammate tự nhắn nhau (Database ↔ Backend về schema, Backend ↔ Frontend về API, QA/Security → người sửa lỗi). Team lead chỉ can thiệp khi có tranh chấp, bị chặn, hoặc cần người dùng quyết định.
6. **Kết thúc:** khi mọi task xong và QA/Security không còn lỗi Critical/High, tổng hợp cho người dùng: file đã đổi, kết quả test, rủi ro còn lại. Yêu cầu các teammate shut down rồi dọn team.

### Khi không dùng team (subagent thông thường)
Phiên chính gọi lần lượt từng subagent theo kế hoạch của `project-manager`, và **chuyển phần "Báo cáo" của agent trước vào prompt của agent sau** (ví dụ schema của `database-developer` → `laravel-backend`, API contract của `laravel-backend` → `frontend-developer`, lỗi của `qa-tester` → agent cần sửa).

### Quy tắc chung
- Không commit/push, không chạy migration trên production, không sửa `.env` khi chưa được người dùng đồng ý.
- Hai teammate không sửa cùng một file cùng lúc. Nếu cần, team lead phân lại.
