<?php
/**
 * Student certificate download.
 */
require_once __DIR__ . '/../includes/db.php';
require_once __DIR__ . '/../includes/auth.php';
require_once __DIR__ . '/../includes/functions.php';

require_role('student', '/lms/login.php');

$uid = current_user_id();
$course_id = (int)($_GET['course'] ?? 0);

if (!$course_id || !is_enrolled($conn, $uid, $course_id)) {
    set_flash('error', 'Certificate is not available for this course.');
    header('Location: /lms/student/courses.php');
    exit;
}

$completion = complete_course_if_eligible($conn, $uid, $course_id);
if (!$completion) {
    set_flash('warning', 'Complete every lesson before downloading your certificate.');
    header("Location: /lms/student/learn.php?course=$course_id");
    exit;
}

$record = db_fetch_one($conn,
    "SELECT u.name AS student_name, c.title AS course_name, e.completed_at, e.certificate_id
     FROM enrollments e
     JOIN users u ON u.id = e.user_id
     JOIN courses c ON c.id = e.course_id
     WHERE e.user_id=? AND e.course_id=?",
    "ii", [$uid, $course_id]
);

if (!$record) {
    set_flash('error', 'Certificate could not be generated.');
    header('Location: /lms/student/courses.php');
    exit;
}

function pdf_text(string $text): string
{
    $text = html_entity_decode($text, ENT_QUOTES | ENT_SUBSTITUTE, 'UTF-8');
    $text = iconv('UTF-8', 'ASCII//TRANSLIT//IGNORE', $text);
    $text = preg_replace('/[^\x20-\x7E]/', '', $text);
    return str_replace(['\\', '(', ')'], ['\\\\', '\\(', '\\)'], $text);
}

function pdf_center(string $text, int $size, int $y, string $font = 'F1'): string
{
    $plain = str_replace(['\\(', '\\)', '\\\\'], ['(', ')', '\\'], pdf_text($text));
    $x = max(50, (int)((842 - (strlen($plain) * $size * 0.48)) / 2));
    return "BT /$font $size Tf $x $y Td (" . pdf_text($text) . ") Tj ET\n";
}

function pdf_image_draw(string $name, int $x, int $y, int $width, int $height): string
{
    return "q\n$width 0 0 $height $x $y cm\n/$name Do\nQ\n";
}

function pdf_jpeg_object(string $path, int $object_number): ?array
{
    if (!is_file($path)) {
        return null;
    }

    $size = getimagesize($path);
    if (!$size || ($size['mime'] ?? '') !== 'image/jpeg') {
        return null;
    }

    $data = file_get_contents($path);
    if ($data === false) {
        return null;
    }

    $name = 'I' . $object_number;
    $object = $object_number . " 0 obj\n"
        . "<< /Type /XObject /Subtype /Image /Width {$size[0]} /Height {$size[1]} "
        . "/ColorSpace /DeviceRGB /BitsPerComponent 8 /Filter /DCTDecode /Length " . strlen($data) . " >>\n"
        . "stream\n" . $data . "\nendstream\nendobj\n";

    return [
        'name' => $name,
        'object' => $object,
        'resource' => "/$name $object_number 0 R",
    ];
}

function build_certificate_pdf(array $record): string
{
    $student = $record['student_name'] ?: 'Student';
    $course = $record['course_name'] ?: 'Course';
    $date = date('F j, Y', strtotime($record['completed_at']));
    $certificate_id = $record['certificate_id'] ?: 'LH-CERTIFICATE';
    $next_object_number = 7;
    $logo = pdf_jpeg_object(__DIR__ . '/../assets/images/learnhub-logo-certificate.jpg', $next_object_number);
    if ($logo) {
        $next_object_number++;
    }
    $signature = pdf_jpeg_object(__DIR__ . '/../assets/images/learnhub-director-signature-certificate.jpg', $next_object_number);

    $content = "q\n";
    $content .= "1 1 1 rg 0 0 842 595 re f\n";
    $content .= "0.47 0.10 0.67 RG 12 w 34 34 774 527 re S\n";
    $content .= "0.47 0.10 0.67 RG 4 w 52 52 738 491 re S\n";
    $content .= "0.47 0.10 0.67 rg 52 505 738 8 re f\n";
    if ($logo) {
        $content .= pdf_image_draw($logo['name'], 321, 468, 200, 70);
    } else {
        $content .= "0.47 0.10 0.67 rg " . pdf_center('LearnHub', 24, 488, 'F2');
    }
    $content .= "0.47 0.10 0.67 rg " . pdf_center('Certificate of Completion', 34, 425, 'F2');
    $content .= "0.30 0.36 0.42 rg " . pdf_center('This certificate is proudly presented to', 15, 395);
    $content .= "0.14 0.13 0.16 rg " . pdf_center($student, 30, 345, 'F2');
    $content .= "0.30 0.36 0.42 rg " . pdf_center('for successfully completing', 15, 305);
    $content .= "0.14 0.13 0.16 rg " . pdf_center($course, 24, 260, 'F2');
    $content .= "0.47 0.10 0.67 rg 281 226 280 3 re f\n";
    $content .= "0.22 0.26 0.31 rg " . pdf_center('Completion Date: ' . $date, 14, 185);
    $content .= "0.22 0.26 0.31 rg " . pdf_center('Certificate ID: ' . $certificate_id, 13, 158);
    $content .= "0.47 0.10 0.67 rg " . pdf_center('Platform: LearnHub', 12, 118, 'F2');
    if ($signature) {
        $content .= pdf_image_draw($signature['name'], 600, 92, 150, 72);
    }
    $content .= "0.47 0.10 0.67 RG 2 w 596 88 160 1 re S\n";
    $content .= "0.14 0.13 0.16 rg BT /F2 11 Tf 615 72 Td (Director of LearnHub) Tj ET\n";
    $content .= "Q\n";

    $xobjects = array_filter([$logo, $signature]);
    $xobject_resources = '';
    if ($xobjects) {
        $xobject_resources = ' /XObject << ' . implode(' ', array_column($xobjects, 'resource')) . ' >>';
    }

    $objects = [
        "1 0 obj\n<< /Type /Catalog /Pages 2 0 R >>\nendobj\n",
        "2 0 obj\n<< /Type /Pages /Kids [3 0 R] /Count 1 >>\nendobj\n",
        "3 0 obj\n<< /Type /Page /Parent 2 0 R /MediaBox [0 0 842 595] /Resources << /Font << /F1 4 0 R /F2 5 0 R >>$xobject_resources >> /Contents 6 0 R >>\nendobj\n",
        "4 0 obj\n<< /Type /Font /Subtype /Type1 /BaseFont /Helvetica >>\nendobj\n",
        "5 0 obj\n<< /Type /Font /Subtype /Type1 /BaseFont /Helvetica-Bold >>\nendobj\n",
        "6 0 obj\n<< /Length " . strlen($content) . " >>\nstream\n$content\nendstream\nendobj\n",
    ];
    foreach ($xobjects as $xobject) {
        $objects[] = $xobject['object'];
    }

    $pdf = "%PDF-1.4\n";
    $offsets = [0];
    foreach ($objects as $object) {
        $offsets[] = strlen($pdf);
        $pdf .= $object;
    }

    $xref = strlen($pdf);
    $pdf .= "xref\n0 " . (count($objects) + 1) . "\n";
    $pdf .= "0000000000 65535 f \n";
    for ($i = 1; $i <= count($objects); $i++) {
        $pdf .= sprintf("%010d 00000 n \n", $offsets[$i]);
    }
    $pdf .= "trailer\n<< /Size " . (count($objects) + 1) . " /Root 1 0 R >>\n";
    $pdf .= "startxref\n$xref\n%%EOF";

    return $pdf;
}

$pdf = build_certificate_pdf($record);
$filename = 'certificate-' . strtolower($record['certificate_id']) . '.pdf';

header('Content-Type: application/pdf');
header('Content-Disposition: attachment; filename="' . $filename . '"');
header('Content-Length: ' . strlen($pdf));
echo $pdf;
exit;
