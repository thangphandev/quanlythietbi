<?php
/**
 * config.php
 * ==========
 * Cấu hình kết nối cơ sở dữ liệu PostgreSQL và cấu hình Google OAuth.
 */

// Thiết lập múi giờ Việt Nam mặc định cho PHP toàn hệ thống
date_default_timezone_set('Asia/Ho_Chi_Minh');

// --- Cấu hình tối ưu phiên đăng nhập bền vững (Remember Me) ---
$session_lifetime = 30 * 24 * 60 * 60; // 30 ngày (tính bằng giây)

// 1. Giữ Cookie phiên đăng nhập trên trình duyệt không bị xoá khi đóng/tắt trình duyệt
ini_set('session.cookie_lifetime', $session_lifetime);

// 2. Bảo máy chủ giữ tệp tin Session trong 30 ngày trước khi dọn dẹp (Garbage Collection)
ini_set('session.gc_maxlifetime', $session_lifetime);

// 3. Sử dụng thư mục lưu trữ Session riêng trong dự án
// Tránh bị hệ điều hành dọn dẹp định kỳ nếu lưu ở thư mục tạm mặc định (/tmp trên Linux)
$session_save_dir = __DIR__ . '/sessions';
if (!file_exists($session_save_dir)) {
    mkdir($session_save_dir, 0700, true);
}
session_save_path($session_save_dir);

// 4. Các cấu hình bảo mật nâng cao cho Session Cookie
ini_set('session.cookie_httponly', 1); // Ngăn chặn JS truy cập Cookie (phòng ngừa XSS)
ini_set('session.cookie_samesite', 'Lax'); // Phòng ngừa CSRF khi chuyển hướng
if (isset($_SERVER['HTTPS']) && ($_SERVER['HTTPS'] === 'on' || $_SERVER['SERVER_PORT'] == 443)) {
    ini_set('session.cookie_secure', 1); // Chỉ truyền qua HTTPS nếu môi trường hỗ trợ
}

// Bắt đầu Session nếu chưa được bật
if (session_status() == PHP_SESSION_NONE) {
    session_start();
}

// Hàm nạp tệp tin .env thủ công (đọc trực tiếp từ thư mục cha /app_crawler/.env)
function load_env_file($path) {
    if (file_exists($path)) {
        $lines = file($path, FILE_IGNORE_NEW_LINES | FILE_SKIP_EMPTY_LINES);
        foreach ($lines as $line) {
            $line = trim($line);
            if (empty($line) || str_starts_with($line, '#')) continue;
            if (strpos($line, '=') !== false) {
                list($name, $value) = explode('=', $line, 2);
                $name = trim($name);
                $value = trim($value);
                // Loại bỏ dấu nháy kép hoặc nháy đơn nếu có
                $value = trim($value, "\"'");
                // Với SMTP, ưu tiên biến đã truyền từ Docker Compose; .env gốc chỉ là dự phòng.
                // Nhờ vậy mật khẩu mới trong device_manager/.env không bị .env gốc ghi đè.
                if (str_starts_with($name, 'SMTP_') && getenv($name) !== false && getenv($name) !== '') {
                    continue;
                }
                // Đưa vào môi trường
                putenv("$name=$value");
                $_ENV[$name] = $value;
                $_SERVER[$name] = $value;
            }
        }
    }
}
load_env_file('/app_crawler/.env');
load_env_file(__DIR__ . '/../.env');

// 1. Đọc các tham số cấu hình từ biến môi trường (Docker)
$db_host = getenv('DB_HOST') ?: 'localhost';

// Tự động chuyển hướng 'localhost' sang dịch vụ container 'db' nếu đang chạy bên trong môi trường Docker
if (file_exists('/.dockerenv') && ($db_host === 'localhost' || $db_host === '127.0.0.1')) {
    $db_host = 'db';
}

define('DB_HOST', $db_host);

$db_port = getenv('DB_PORT') ?: '5432';
if (file_exists('/.dockerenv')) {
    $db_port = '5432'; // Bắt buộc dùng cổng nội bộ 5432 khi chạy bên trong Docker
}
define('DB_PORT', $db_port);
define('DB_NAME', getenv('DB_NAME') ?: 'htql');
define('DB_USER', getenv('DB_USER') ?: 'postgres');
define('DB_PASSWORD', getenv('DB_PASSWORD') ?: '12345');

define('GOOGLE_CLIENT_ID', getenv('GOOGLE_CLIENT_ID') ?: '');
define('GOOGLE_CLIENT_SECRET', getenv('GOOGLE_CLIENT_SECRET') ?: '');
define('GOOGLE_REDIRECT_URI', getenv('GOOGLE_REDIRECT_URI') ?: 'http://localhost:8080/callback.php');
define('ADMIN_PIN', getenv('ADMIN_PIN') ?: '123456');

// Cấu hình cho phép đăng nhập Chế độ Demo (true để bật khi kiểm thử, false để tắt khi chạy thực tế)
$allow_demo_val = getenv('ALLOW_DEMO') !== false ? getenv('ALLOW_DEMO') : 'false';
define('ALLOW_DEMO', in_array(strtolower($allow_demo_val), ['true', '1', 'yes', 'on'], true));

// Cấu hình gửi cảnh báo thiết bị từ Docker Compose hoặc /app_crawler/.env.
define('SMTP_HOST', getenv('SMTP_HOST') ?: 'smtp.gmail.com');
define('SMTP_PORT', (int)(getenv('SMTP_PORT') ?: 587));
define('SMTP_USER', getenv('SMTP_USER') ?: '');
$smtpPass = getenv('SMTP_PASS') ?: '';
// Google hiển thị App Password thành 4 nhóm 4 ký tự. SMTP cần 16 ký tự liên tục.
// Chỉ bỏ dấu cách khi đúng mẫu này và đang dùng smtp.gmail.com.
if (strcasecmp(SMTP_HOST, 'smtp.gmail.com') === 0
    && preg_match('/^[A-Za-z0-9]{4}(?: [A-Za-z0-9]{4}){3}$/D', $smtpPass)) {
    $smtpPass = str_replace(' ', '', $smtpPass);
}
define('SMTP_PASS', $smtpPass);
define('SMTP_NAME', getenv('SMTP_NAME') ?: 'Hệ thống Quản lý Thiết bị');

// 2. Kết nối Cơ sở dữ liệu với chế độ Retry (phòng trường hợp DB khởi động chậm trong Docker)
$db = null;
$max_retries = 3;
$retry_count = 0;

while ($retry_count < $max_retries) {
    try {
        $dsn = "pgsql:host=" . DB_HOST . ";port=" . DB_PORT . ";dbname=" . DB_NAME;
        $db = new PDO($dsn, DB_USER, DB_PASSWORD, [
            PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION,
            PDO::ATTR_DEFAULT_FETCH_MODE => PDO::FETCH_ASSOC,
            PDO::ATTR_EMULATE_PREPARES => false,
        ]);
        // Đồng bộ múi giờ PostgreSQL session sang GMT+7 Việt Nam
        $db->exec("SET TIME ZONE 'Asia/Ho_Chi_Minh'");
        break; // Kết nối thành công, thoát vòng lặp
    } catch (PDOException $e) {
        $retry_count++;
        if ($retry_count >= $max_retries) {
            die("❌ Không thể kết nối đến cơ sở dữ liệu sau $max_retries lần thử. Lỗi: " . $e->getMessage());
        }
        sleep(2); // Đợi 2 giây trước khi thử lại
    }
}

// Tự động nâng cấp CSDL: Thêm cột hình ảnh vào bảng thiết bị và số điện thoại vào bảng giảng viên
try {
    // Tạo bảng loại nếu chưa tồn tại
    $db->query("CREATE TABLE IF NOT EXISTS loai (
        id_loai SERIAL PRIMARY KEY,
        ten_loai VARCHAR(100) NOT NULL UNIQUE,
        ma_mau VARCHAR(20) DEFAULT '#0284c7'
    )");
    
    // Đảm bảo cột ma_mau tồn tại
    $db->query("ALTER TABLE loai ADD COLUMN IF NOT EXISTS ma_mau VARCHAR(20) DEFAULT '#0284c7'");
    
    // Thêm cột id_loai vào bảng thiet_bi
    $db->query("ALTER TABLE thiet_bi ADD COLUMN IF NOT EXISTS id_loai INT REFERENCES loai(id_loai) ON DELETE SET NULL");
    
    // Nạp các phân loại mặc định nếu bảng loai trống
    $count = $db->query("SELECT COUNT(*) FROM loai")->fetchColumn();
    if ($count == 0) {
        $db->query("INSERT INTO loai (ten_loai, ma_mau) VALUES 
            ('Mô hình dạy học', '#3b82f6'), 
            ('Thiết bị chẩn đoán', '#10b981'), 
            ('Thiết bị đo kiểm', '#f59e0b'), 
            ('Công cụ cầm tay', '#8b5cf6')
        ");
    } else {
        // Cập nhật màu sắc cho các phân loại mặc định nếu chúng chưa có màu đặc trưng (hoặc dùng mặc định cũ)
        $db->query("UPDATE loai SET ma_mau = '#3b82f6' WHERE ten_loai = 'Mô hình dạy học' AND (ma_mau IS NULL OR ma_mau = '#0284c7')");
        $db->query("UPDATE loai SET ma_mau = '#10b981' WHERE ten_loai = 'Thiết bị chẩn đoán' AND (ma_mau IS NULL OR ma_mau = '#0284c7')");
        $db->query("UPDATE loai SET ma_mau = '#f59e0b' WHERE ten_loai = 'Thiết bị đo kiểm' AND (ma_mau IS NULL OR ma_mau = '#0284c7')");
        $db->query("UPDATE loai SET ma_mau = '#8b5cf6' WHERE ten_loai = 'Công cụ cầm tay' AND (ma_mau IS NULL OR ma_mau = '#0284c7')");
    }

    // Tăng giới hạn độ dài mã thiết bị lên 100 ký tự
    $db->query("ALTER TABLE thiet_bi ALTER COLUMN ma_thiet_bi TYPE VARCHAR(100)");

    $db->query("ALTER TABLE thiet_bi ADD COLUMN IF NOT EXISTS hinh_anh VARCHAR(255) DEFAULT NULL");
    $db->query("ALTER TABLE giang_vien ADD COLUMN IF NOT EXISTS so_dien_thoai VARCHAR(50) DEFAULT NULL");
    
    // Cập nhật số điện thoại mẫu
    $db->query("UPDATE giang_vien SET so_dien_thoai = '0834 029 049' WHERE id_giang_vien = 237 AND so_dien_thoai IS NULL");
    $db->query("UPDATE giang_vien SET so_dien_thoai = '0987 654 321' WHERE id_giang_vien = 101 AND so_dien_thoai IS NULL");
    $db->query("UPDATE giang_vien SET so_dien_thoai = '0912 345 678' WHERE id_giang_vien = 102 AND so_dien_thoai IS NULL");
    
    // Bỏ qua cột số lượng thiết bị, điều chỉnh CSDL tự động
    $db->query("ALTER TABLE thiet_bi DROP COLUMN IF EXISTS so_luong_tong");
    $db->query("ALTER TABLE thiet_bi DROP COLUMN IF EXISTS so_luong_kha_dung");
    $db->query("ALTER TABLE thiet_bi ADD COLUMN IF NOT EXISTS tai_lieu_link TEXT DEFAULT ''");
} catch (PDOException $e) {
    // Bỏ qua nếu cột đã tồn tại hoặc có lỗi nhỏ
}

/**
 * Hàm kiểm tra xem người dùng đã đăng nhập chưa
 */
function is_logged_in() {
    global $db;
    if (!isset($_SESSION['id_giang_vien']) || empty($_SESSION['id_giang_vien'])) {
        return false;
    }
    
    // Kiểm tra đuôi email @vlute.edu.vn
    $email = $_SESSION['email'] ?? '';
    if (substr(strtolower($email), -13) !== '@vlute.edu.vn') {
        return false;
    }
    
    // Kiểm tra giảng viên tồn tại trong CSDL
    try {
        $stmt = $db->prepare("SELECT COUNT(*) FROM giang_vien WHERE id_giang_vien = :id");
        $stmt->execute(['id' => $_SESSION['id_giang_vien']]);
        if (intval($stmt->fetchColumn()) === 0) {
            return false;
        }
    } catch (PDOException $e) {
        return false;
    }
    
    return true;
}

/**
 * Hàm yêu cầu đăng nhập (nếu chưa đăng nhập thì redirect về login.php và lưu lại trang đang truy cập)
 */
function require_login() {
    if (!is_logged_in()) {
        if (!empty($_SERVER['REQUEST_URI'])) {
            $_SESSION['redirect_after_login'] = $_SERVER['REQUEST_URI'];
        }
        header("Location: login.php");
        exit;
    }
}

/**
 * Hàm điều hướng người dùng quay lại trang họ đang cố truy cập trước khi đăng nhập
 */
function redirect_after_login() {
    $redirect = 'index.php';
    if (!empty($_SESSION['redirect_after_login'])) {
        $redirect = $_SESSION['redirect_after_login'];
        unset($_SESSION['redirect_after_login']);
    }
    header("Location: " . $redirect);
    exit;
}

/**
 * Kiểm tra xem người dùng đã nhập mã PIN xác thực quyền admin chưa
 */
function is_admin_verified() {
    return isset($_SESSION['admin_verified']) && $_SESSION['admin_verified'] === true;
}

/**
 * Yêu cầu quyền admin (yêu cầu đăng nhập + xác thực mã PIN)
 */
function require_admin() {
    require_login();
    if (!is_admin_verified()) {
        header("Location: admin.php");
        exit;
    }
}
