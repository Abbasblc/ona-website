<?php
/**
 * عطاءك — simple submission handler.
 * Accepts: company_name, details, file(s) via multipart/form-data POST.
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

if (empty($savedFiles)) {
    fail(422, 'يرجى إرفاق ملف واحد على الأقل', 'Please attach at least one file');
}

// Log the submission.
$logFile = $uploadDir . '/log.csv';
$isNewLog = !file_exists($logFile);
$fh = fopen($logFile, 'a');
if ($fh) {
    if ($isNewLog) {
        fputcsv($fh, ['timestamp', 'company_name', 'details', 'files']);
    }
    fputcsv($fh, [
        date('Y-m-d H:i:s'),
        $company,
        $details,
        implode(' | ', $savedFiles),
    ]);
    fclose($fh);
}

// Best-effort email notification (failure here does not fail the request).
$to = 'ataak@mrresearcher.com';
$subject = '=?UTF-8?B?' . base64_encode('طلب جديد على عطاءك') . '?=';
$body = "شركة: $company\n\nالتفاصيل:\n$details\n\nالملفات:\n" . implode("\n", $savedFiles);
$headers = "Content-Type: text/plain; charset=UTF-8\r\nFrom: no-reply@mrresearcher.com\r\n";
@mail($to, $subject, $body, $headers);

echo json_encode(['success' => true], JSON_UNESCAPED_UNICODE);
