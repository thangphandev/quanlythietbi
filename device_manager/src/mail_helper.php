<?php
require_once __DIR__ . '/config.php';
require_once __DIR__ . '/libs/PHPMailer/Exception.php';
require_once __DIR__ . '/libs/PHPMailer/PHPMailer.php';
require_once __DIR__ . '/libs/PHPMailer/SMTP.php';

use PHPMailer\PHPMailer\PHPMailer;
use PHPMailer\PHPMailer\SMTP;

function isDeviceDamageCondition(string $condition): bool {
    return preg_match('/hư\s*hỏng|hỏng|lỗi/iu', $condition) === 1;
}

function deviceAlertSystemUrl(): string {
    // OAuth dùng URL công khai của hệ thống; không lấy Host từ request gửi phiếu.
    $parts = parse_url(GOOGLE_REDIRECT_URI);
    if (!is_array($parts) || empty($parts['host']) || !in_array(strtolower((string)($parts['scheme'] ?? '')), ['http', 'https'], true)) {
        return 'http://localhost:8082/devices.php';
    }
    $port = isset($parts['port']) ? ':' . $parts['port'] : '';
    return strtolower($parts['scheme']) . '://' . $parts['host'] . $port . '/devices.php';
}

/** Gửi cảnh báo cho giảng viên quản lý. Không làm thất bại thao tác lưu dữ liệu. */
function sendDeviceDamageAlert($managerEmail, $managerName, $deviceInfo, $damageDetail, $reporterName, $condition = 'Hư hỏng'): bool {
    if (!filter_var($managerEmail, FILTER_VALIDATE_EMAIL)) {
        error_log('[device_damage_mail] Địa chỉ email giảng viên quản lý không hợp lệ.');
        return false;
    }
    if (SMTP_USER === '' || SMTP_PASS === '') {
        error_log('[device_damage_mail] Thiếu SMTP_USER hoặc SMTP_PASS.');
        return false;
    }

    $mail = new PHPMailer(true);
    $smtpAuthFailure = '';
    try {
        // Giữ lại mã lỗi xác thực của server; PHPMailer có thể ghi đè lỗi này khi QUIT.
        $mail->SMTPDebug = SMTP::DEBUG_SERVER;
        $mail->Debugoutput = static function ($line, $level) use (&$smtpAuthFailure): void {
            if (preg_match('/SERVER -> CLIENT:\s*(53[045])(?:[- ]([0-9.]+))?/i', $line, $matches)) {
                $smtpAuthFailure = $matches[1] . (isset($matches[2]) ? ' ' . $matches[2] : '');
            }
        };
        $mail->isSMTP();
        $mail->Host = SMTP_HOST;
        $mail->SMTPAuth = true;
        $mail->Username = SMTP_USER;
        $mail->Password = SMTP_PASS;
        $mail->SMTPSecure = SMTP_PORT === 465 ? PHPMailer::ENCRYPTION_SMTPS : PHPMailer::ENCRYPTION_STARTTLS;
        $mail->Port = SMTP_PORT;
        $mail->Timeout = 15;
        $mail->CharSet = 'UTF-8';

        $mail->setFrom(SMTP_USER, SMTP_NAME);
        $mail->addAddress($managerEmail, $managerName);

        $escape = static fn($value) => htmlspecialchars((string)$value, ENT_QUOTES | ENT_SUBSTITUTE, 'UTF-8');
        $name = $escape($managerName);
        $code = $escape($deviceInfo['ma_thiet_bi'] ?? '');
        $deviceName = $escape($deviceInfo['ten_thiet_bi'] ?? '');
        $location = $escape($deviceInfo['vi_tri'] ?? '');
        $status = $escape($condition);
        $plainDetail = trim((string)$damageDetail) !== '' ? (string)$damageDetail : 'Chưa có mô tả chi tiết.';
        $detail = nl2br($escape($plainDetail));
        $reporter = $escape($reporterName);
        $reportedAt = date('d/m/Y H:i:s');
        $systemUrl = deviceAlertSystemUrl();
        $systemUrlHtml = $escape($systemUrl);

        $mail->isHTML(true);
        $mail->Subject = "⚠️ [CẢNH BÁO] Thiết bị {$deviceInfo['ten_thiet_bi']} được báo cáo {$condition}";
        $mail->Body = <<<HTML
        <div style="font-family:Arial,sans-serif;line-height:1.6;color:#333">
            <h2 style="color:#d9534f">Cảnh báo tình trạng thiết bị</h2>
            <p>Kính gửi thầy/cô <strong>{$name}</strong>,</p>
            <p>Hệ thống vừa ghi nhận tình trạng cần kiểm tra đối với thiết bị do thầy/cô quản lý:</p>
            <ul>
                <li><strong>Mã thiết bị:</strong> {$code}</li>
                <li><strong>Tên thiết bị:</strong> {$deviceName}</li>
                <li><strong>Vị trí:</strong> {$location}</li>
                <li><strong>Tình trạng:</strong> {$status}</li>
                <li><strong>Người báo cáo:</strong> {$reporter}</li>
                <li><strong>Thời gian:</strong> {$reportedAt}</li>
            </ul>
            <div style="background:#fff1f2;border:2px solid #e11d48;border-radius:12px;padding:18px 20px;margin:22px 0">
                <div style="color:#9f1239;font-size:13px;font-weight:700;letter-spacing:0.5px;margin-bottom:8px">CHI TIẾT HƯ HỎNG / SỰ CỐ</div>
                <div style="color:#881337;font-size:20px;font-weight:700;line-height:1.5">{$detail}</div>
            </div>
            <p>Vui lòng đăng nhập hệ thống để kiểm tra và xử lý.</p>
            <p style="margin:24px 0 10px"><a href="{$systemUrlHtml}" style="display:inline-block;background:#1d4ed8;color:#ffffff;text-decoration:none;font-size:15px;font-weight:700;padding:13px 20px;border-radius:8px">Mở hệ thống quản lý thiết bị</a></p>
            <p style="color:#64748b;font-size:12px;word-break:break-all">Đường dẫn truy cập: <a href="{$systemUrlHtml}" style="color:#1d4ed8">{$systemUrlHtml}</a></p>
        </div>
        HTML;
        $mail->AltBody = "Thiết bị {$deviceInfo['ma_thiet_bi']} - {$deviceInfo['ten_thiet_bi']}: {$condition}.\n\nCHI TIẾT HƯ HỎNG / SỰ CỐ: {$plainDetail}\n\nNgười báo cáo: {$reporterName}. Thời gian: {$reportedAt}.\nTruy cập hệ thống: {$systemUrl}";

        $mail->send();
        return true;
    } catch (\Throwable $e) {
        $diagnostic = $smtpAuthFailure !== '' ? ' [SMTP ' . $smtpAuthFailure . ']' : '';
        error_log('[device_damage_mail] Gửi email thất bại' . $diagnostic . ': ' . ($mail->ErrorInfo ?: $e->getMessage()));
        return false;
    }
}

/** Trả về sent, no_recipient hoặc failed để giao diện thông báo đúng kết quả. */
function sendDeviceDamageAlertForDevice(PDO $db, int $deviceId, string $condition, string $detail, string $reporterName): string {
    try {
        $stmt = $db->prepare(
            'SELECT tb.ma_thiet_bi, tb.ten_thiet_bi, tb.vi_tri, gv.email, gv.ho_ten_gv
             FROM thiet_bi tb
             LEFT JOIN giang_vien gv ON gv.id_giang_vien = tb.id_giang_vien_quan_ly
             WHERE tb.id = :id'
        );
        $stmt->execute(['id' => $deviceId]);
        $device = $stmt->fetch(PDO::FETCH_ASSOC);
        if (!$device || empty($device['email'])) {
            error_log('[device_damage_mail] Thiết bị ' . $deviceId . ' chưa có email giảng viên quản lý.');
            return 'no_recipient';
        }
        return sendDeviceDamageAlert(
            $device['email'],
            $device['ho_ten_gv'] ?? '',
            $device,
            $detail,
            $reporterName,
            $condition
        ) ? 'sent' : 'failed';
    } catch (\Throwable $e) {
        error_log('[device_damage_mail] Không đọc được người nhận cho thiết bị ' . $deviceId . ': ' . $e->getMessage());
        return 'failed';
    }
}
