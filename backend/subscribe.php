<?php
/**
 * عطاءك — tender newsletter sign-up handler.
 * Accepts (POST): whatsapp*, email*, company_name, sectors[], notes, consent*.
 * Appends a row to ./submissions/subscribers.csv (folder protected by .htaccess)
 * and emails a notification to the Ataak inbox. Returns JSON.
 */

header('Content-Type: application/json; charset=utf-8');

function fail($code, $msg_ar, $msg_en) {
    http_response_code($code);
    echo json_encode(['success' => false, 'error_ar' => $msg_ar, 'error_en' => $msg_en], JSON_UNESCAPED_UNICODE);
    exit;
}

// Neutralise values that spreadsheet apps would treat as formulas.
function csv_safe($v) {
    $v = (string)$v;
    if ($v !== '' && strpos('=+-@', $v[0]) !== false) {
        $v = "'" . $v;
    }
    return $v;
}

if ($_SERVER['REQUEST_METHOD'] !== 'POST') {
    fail(405, 'طريقة غير مسموحة', 'Method not allowed');
}

// Honeypot: hidden field real users never fill in.
if (!empty($_POST['website'])) {
    echo json_encode(['success' => true], JSON_UNESCAPED_UNICODE);
    exit;
}

// --- WhatsApp (required) ---
$waRaw = trim($_POST['whatsapp'] ?? '');
$waDigits = preg_replace('/\D+/', '', $waRaw);
// Normalise: drop an international "00" prefix, then a local leading "0".
if (strpos($waDigits, '00') === 0) {
    $waDigits = substr($waDigits, 2);
}
if (strlen($waDigits) === 9 && $waDigits[0] === '0') {
    $waDigits = substr($waDigits, 1);
}
if (strlen($waDigits) === 8) {
    $waDigits = '968' . $waDigits; // local Omani number without country code
}
// An Omani number must be 968 + 8 digits; other countries 10-15 digits.
if (strpos($waDigits, '968') === 0 && strlen($waDigits) !== 11) {
    fail(422, 'يرجى كتابة رقم واتساب عماني صحيح (8 أرقام)', 'Please enter a valid Omani WhatsApp number (8 digits)');
}
if ($waDigits === '' || $waDigits[0] === '0' || strlen($waDigits) < 10 || strlen($waDigits) > 15) {
    fail(422, 'يرجى كتابة رقم واتساب صحيح', 'Please enter a valid WhatsApp number');
}

// --- Email (required) ---
$email = trim($_POST['email'] ?? '');
if ($email === '' || mb_strlen($email) > 254 || !filter_var($email, FILTER_VALIDATE_EMAIL)) {
    fail(422, 'يرجى كتابة بريد إلكتروني صحيح', 'Please enter a valid email address');
}

// --- Consent (required) ---
if (empty($_POST['consent'])) {
    fail(422, 'يرجى الموافقة على استلام النشرة', 'Please agree to receive the newsletter');
}

// --- Optional fields ---
$company = trim($_POST['company_name'] ?? '');
if (mb_strlen($company) > 200) {
    fail(422, 'اسم الشركة طويل جدًا', 'Company name is too long');
}
$notes = trim($_POST['notes'] ?? '');
if (mb_strlen($notes) > 2000) {
    fail(422, 'الملاحظات طويلة جدًا', 'Notes are too long');
}

$allowedSectors = [
    'التوريدات',
    'الخدمات',
    'المقاولات العمرانية والصيانة',
    'المكاتب الاستشارية',
    'خدمات تقنية المعلومات',
    'مقاولات الكهروميكانيكية والاتصالات والصيانة',
    'مقاولات الموانئ والطرق والجسور والسكك الحديدية والسدود والصيانة',
    'مقاولات شبكات خطوط الأنابيب وحفر الآبار',
];
$sectors = [];
if (!empty($_POST['sectors']) && is_array($_POST['sectors'])) {
    foreach ($_POST['sectors'] as $s) {
        $s = trim((string)$s);
        if (in_array($s, $allowedSectors, true) && !in_array($s, $sectors, true)) {
            $sectors[] = $s;
        }
    }
}
$sectorText = empty($sectors) ? 'كل القطاعات' : implode(' | ', $sectors);

// --- Store ---
$dir = __DIR__ . '/submissions';
if (!is_dir($dir)) {
    mkdir($dir, 0755, true);
}
$file = $dir . '/subscribers.csv';

$duplicate = false;
if (file_exists($file) && ($rh = fopen($file, 'r'))) {
    while (($row = fgetcsv($rh)) !== false) {
        if (isset($row[2]) && strcasecmp($row[2], $email) === 0) {
            $duplicate = true;
            break;
        }
    }
    fclose($rh);
}

$isNew = !file_exists($file);
$fh = fopen($file, 'a');
if (!$fh) {
    fail(500, 'تعذّر حفظ الاشتراك، يرجى المحاولة لاحقًا', 'Could not save your sign-up, please try again later');
}
flock($fh, LOCK_EX);
if ($isNew) {
    fputcsv($fh, ['timestamp', 'whatsapp', 'email', 'company_name', 'sectors', 'notes', 'consent', 'repeat_signup']);
}
fputcsv($fh, [
    date('Y-m-d H:i:s'),
    csv_safe($waDigits),
    csv_safe($email),
    csv_safe($company),
    csv_safe($sectorText),
    csv_safe($notes),
    'yes',
    $duplicate ? 'yes' : 'no',
]);
flock($fh, LOCK_UN);
fclose($fh);

// --- Notify inbox (best effort) ---
$to = 'contact@ataak-oman.com';
$subject = '=?UTF-8?B?' . base64_encode('مشترك جديد في نشرة المناقصات' . ($duplicate ? ' (تسجيل مكرر)' : '')) . '?=';
$body = "واتساب: +$waDigits\n"
      . "البريد: $email\n"
      . "الشركة: " . ($company !== '' ? $company : '—') . "\n"
      . "القطاعات: $sectorText\n"
      . "ملاحظات: " . ($notes !== '' ? $notes : '—') . "\n"
      . "الوقت: " . date('Y-m-d H:i:s') . "\n";
$headers = "Content-Type: text/plain; charset=UTF-8\r\n"
         . "From: Ataak Website <no-reply@ataak-oman.com>\r\n"
         . "Reply-To: $email\r\n";
// Envelope sender on the site's own domain, so the message passes SPF and is not marked as spam.
@mail($to, $subject, $body, $headers, '-fno-reply@ataak-oman.com');

echo json_encode(['success' => true, 'repeat' => $duplicate], JSON_UNESCAPED_UNICODE);
