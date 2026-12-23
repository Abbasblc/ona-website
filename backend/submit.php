<?php
/**
 * عطاءك — simple submission handler.
 * Accepts: company_name*, whatsapp*, details*, file(s) (optional) via multipart/form-data POST.
 * Saves uploaded files + a CSV log row under ./submissions/ (protected by .htaccess),
 * and tries to email a notification. Returns JSON.
 */

header('Content-Type: application/json; charset=utf-8');

function fail($code, $msg_ar, $msg_en) {
    http_response_code($code);
    echo json_encode(['success' => false, 'error_ar' => $msg_ar, 'error_en' => $msg_en], JSON_UNESCAPED_UNICODE);
    exit;
}

if ($_SERVER['REQUEST_METHOD'] !== 'POST') {
    fail(405, 'طريقة غير مسموحة', 'Method not allowed');
}

// Honeypot: a hidden field real users never fill in.
if (!empty($_POST['website'])) {
    // Silently pretend success to the bot, do nothing.
    echo json_encode(['success' => true], JSON_UNESCAPED_UNICODE);
    exit;
}

$company = trim($_POST['company_name'] ?? '');
$details = trim($_POST['details'] ?? '');

if ($company === '' || mb_strlen($company) > 200) {
    fail(422, 'يرجى كتابة اسم الشركة', 'Please enter the company name');
}
if ($details === '' || mb_strlen($details) > 5000) {
    fail(422, 'يرجى وصف ما تحتاجونه', 'Please describe what you need');
}

// --- WhatsApp (required) --- same rules as subscribe.php
$waDigits = preg_replace('/\D+/', '', trim($_POST['whatsapp'] ?? ''));
if (strpos($waDigits, '00') === 0) {
    $waDigits = substr($waDigits, 2);
}
if (strlen($waDigits) === 9 && $waDigits[0] === '0') {
    $waDigits = substr($waDigits, 1);
}
if (strlen($waDigits) === 8) {
    $waDigits = '968' . $waDigits; // local Omani number without country code
}
if (strpos($waDigits, '968') === 0 && strlen($waDigits) !== 11) {
    fail(422, 'يرجى كتابة رقم واتساب عماني صحيح (8 أرقام)', 'Please enter a valid Omani WhatsApp number (8 digits)');
}
if ($waDigits === '' || $waDigits[0] === '0' || strlen($waDigits) < 10 || strlen($waDigits) > 15) {
    fail(422, 'يرجى كتابة رقم واتساب صحيح', 'Please enter a valid WhatsApp number');
}

$uploadDir = __DIR__ . '/submissions';
if (!is_dir($uploadDir)) {
    mkdir($uploadDir, 0755, true);
}

$allowedExt = ['pdf', 'doc', 'docx', 'jpg', 'jpeg', 'png', 'zip', 'xls', 'xlsx'];
$maxSize = 15 * 1024 * 1024; // 15MB per file

$savedFiles = [];

if (!empty($_FILES['documents'])) {
    $files = $_FILES['documents'];
    $count = is_array($files['name']) ? count($files['name']) : 0;

    for ($i = 0; $i < $count; $i++) {
        if ($files['error'][$i] === UPLOAD_ERR_NO_FILE) continue;
        if ($files['error'][$i] !== UPLOAD_ERR_OK) {
            fail(422, 'حدث خطأ أثناء رفع الملف', 'There was an error uploading the file');
        }
        if ($files['size'][$i] > $maxSize) {
            fail(422, 'حجم الملف كبير جدًا (الحد الأقصى 15 ميجابايت)', 'File is too large (15MB max)');
        }
        $origName = $files['name'][$i];
        $ext = strtolower(pathinfo($origName, PATHINFO_EXTENSION));
        if (!in_array($ext, $allowedExt, true)) {
            fail(422, 'نوع الملف غير مدعوم', 'File type not supported');
        }
        $safeBase = preg_replace('/[^A-Za-z0-9_\-]/', '_', pathinfo($origName, PATHINFO_FILENAME));
        $safeBase = mb_substr($safeBase, 0, 60);
        $stamp = date('Ymd-His');
        $finalName = $stamp . '_' . substr(md5(uniqid('', true)), 0, 6) . '_' . $safeBase . '.' . $ext;
        $dest = $uploadDir . '/' . $finalName;

        if (!move_uploaded_file($files['tmp_name'][$i], $dest)) {
            fail(500, 'تعذّر حفظ الملف', 'Could not save the file');
        }
        $savedFiles[] = $finalName;
    }
}

// Log the submission. WhatsApp goes last so rows still line up with older log files.
$logFile = $uploadDir . '/log.csv';
$isNewLog = !file_exists($logFile);
$fh = fopen($logFile, 'a');
if ($fh) {
    if ($isNewLog) {
        fputcsv($fh, ['timestamp', 'company_name', 'details', 'files', 'whatsapp']);
    }
    fputcsv($fh, [
        date('Y-m-d H:i:s'),
        $company,
        $details,
        implode(' | ', $savedFiles),
        $waDigits,
    ]);
    fclose($fh);
}

// Best-effort email notification (failure here does not fail the request).
$to = 'contact@ataak-oman.com';
$subject = '=?UTF-8?B?' . base64_encode('طلب جديد على عطاءك') . '?=';
$body = "شركة: $company\n"
      . "واتساب: +$waDigits\n"
      . "https://wa.me/$waDigits\n\n"
      . "التفاصيل:\n$details\n\n"
      . "الملفات:\n" . (empty($savedFiles) ? '—' : implode("\n", $savedFiles)) . "\n";
$headers = "Content-Type: text/plain; charset=UTF-8\r\n"
         . "From: Ataak Website <noreply@srv780.main-hosting.eu>\r\n";
// The host ignores "-f" and always uses this server address as envelope sender. A From on
// ataak-oman.com therefore fails DMARC and lands in Spam (tested 2026-12-23). To send from
// our own domain, switch to authenticated SMTP. If the site moves server, update this address.
@mail($to, $subject, $body, $headers);

echo json_encode(['success' => true], JSON_UNESCAPED_UNICODE);
