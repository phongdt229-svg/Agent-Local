# PLAN: Site tin tức 2 trang (Home + Chi tiết tin)

App Laravel nằm ở `news-site/`. Điều này đã được xác nhận khi lập kế hoạch: route `/` (home) và `/bai-viet/{post:slug}` (chi tiết) đã có sẵn.

## Quyết định đã chọn
- **Hướng A** (mặc định của PM): giữ codebase hiện có, chỉ xác minh, thêm test và rà soát bảo mật. Không xóa danh mục, tag, tìm kiếm, sitemap, admin.
- DB: SQLite như `.env.example`. Không sửa `.env`.
- Trang chi tiết dùng slug.
- Không dùng seo-writer (dữ liệu mẫu đã có qua Faker).

## Checklist tiến độ
- [x] B0. Chốt phạm vi: hướng A (project-manager)
- [x] B1. Rà soát schema `posts`, index, seed trên DB dev (database-developer) — xong, không cần migration mới, migrate:fresh --seed PASS
- [ ] B2. Rà soát backend Home + Chi tiết, viết feature test (laravel-backend)
- [ ] B3. Rà soát view home, posts/show, layout, SEO, responsive (frontend-developer)
- [ ] B6. Chạy test, kiểm thử thủ công (qa-tester)
- [ ] B7. Rà soát bảo mật (security-reviewer)
- [ ] B8. Đối chiếu DoD và tổng kết (team lead)

## Tiêu chí hoàn thành
1. `GET /` trả 200, liệt kê bài published mới nhất trước, có phân trang, có link tới chi tiết. Không có bài thì hiện "Chưa có bài viết nào." mà không lỗi.
2. `GET /bai-viet/{slug}` trả 200 cho bài published, hiện tiêu đề, ngày đăng, nội dung.
3. Slug sai, bài draft, bài scheduled chưa tới giờ đăng trả 404. Draft và scheduled không xuất hiện ở home.
4. HTML được sanitize, không XSS qua title, excerpt, content.
5. Mỗi trang có title, meta description, canonical, OG, `lang="vi"`.
6. `php artisan test` xanh, có feature test cho 2 trang.
7. Không còn lỗi Critical/High từ qa-tester và security-reviewer.
8. Không commit, không migrate production, không sửa `.env`.

## Phụ thuộc
B1 → B2 → B3 → (B6 ∥ B7) → B8

## Chi tiết từng bước

### B1. database-developer
- Đọc `news-site/database/migrations/`, xác nhận bảng `posts` có: id, title, slug (unique), excerpt, content, thumbnail, status, published_at, created_at, updated_at.
- Xác nhận index `(status, published_at)`.
- Xác nhận PostFactory có state published, draft, scheduled.
- Chạy `php artisan migrate:fresh --seed` trên DB dev local. Không chạy trên production.
- Chỉ viết migration mới nếu thiếu. Không sửa migration cũ.
- **Báo cáo cho laravel-backend:** schema, index, giá trị status hợp lệ, số bản ghi seed theo trạng thái, có migration mới hay không.

### B2. laravel-backend
- Kiểm tra `HomeController`, `PostController@show` theo DoD 1 đến 3.
- Kiểm tra N+1 (eager load category, user, tags).
- Kiểm tra route `home` và `posts.show`, throttle.
- Viết feature test trong `tests/Feature/`.
- **Báo cáo cho frontend-developer:** route, biến view (`$latestPosts`, `$post`, `$relatedPosts`), accessor (`url`, `thumbnail_url`, `seo_description`), danh sách file đã đổi.

### B3. frontend-developer
- Rà soát `resources/views/home.blade.php`, `posts/show.blade.php`, layout, partials.
- Escape đúng: `{{ }}` cho title và excerpt, `{!! !!}` chỉ cho content đã sanitize.
- Kiểm tra SEO tags, responsive, alt và kích thước ảnh, placeholder thiếu thumbnail, trang 404.
- **Báo cáo cho qa-tester:** file đã đổi, URL cần kiểm tra, các trạng thái dữ liệu cần test.

### B6. qa-tester
- `php artisan test`.
- Thử thủ công: DB rỗng, 1 trang, nhiều trang, `?page=` vượt phạm vi, slug sai, draft, scheduled, không thumbnail, tiêu đề dài, ký tự đặc biệt, HTML trong tiêu đề, mobile.
- Lỗi Critical/High gửi lại đúng agent sửa.

### B7. security-reviewer
- XSS trong sanitizer và các chỗ in content, meta, OG.
- Bài draft và scheduled không lộ qua URL.
- Throttle trên route chi tiết.
- `APP_DEBUG=false`, seeder không chạy ở production, `.env` không bị commit.
- Kiểm tra middleware `/admin` và cảnh báo mật khẩu seed chỉ dùng cho dev.

### B8. Tổng kết
- Đối chiếu DoD, liệt kê file đã đổi, kết quả test, rủi ro còn lại, việc chưa xong.

## Rủi ro
1. Admin seed `admin@example.com` / `password`: chỉ an toàn nếu seeder không chạy ở production.
2. Lượt xem tăng ghi DB mỗi lần GET (có cache chống lặp 1 giờ).
3. Session và cache dùng driver `database`: cần bảng `sessions` và `cache` sau khi migrate.
4. Migrations, `tests/` và `posts/show.blade.php` chưa được đọc trực tiếp khi lập kế hoạch. B1 và B3 phải đọc.
