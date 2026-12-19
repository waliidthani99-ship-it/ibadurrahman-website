<?php
header("Content-Type: application/json; charset=utf-8");
require_once __DIR__ . "/../includes/init.php";
$errors = [];
function v($k){ return trim($_POST[$k] ?? ""); }

$studentName    = strtoupper(v("studentName"));
$dob            = v("dob");
$schoolName     = strtoupper(v("schoolName"));
$schoolClass    = strtoupper(v("schoolClass"));
$healthIssues   = v("healthIssues");
$parentName     = strtoupper(v("parentName"));
$phone          = v("phone");
$email          = strtolower(v("email"));
$address        = strtoupper(v("address"));
$additionalInfo = v("additionalInfo");
$declaration    = strtolower(v("declaration"));

if (empty($studentName)) $errors[] = "studentName";
if (empty($dob) || !preg_match('/^\d{4}-\d{2}-\d{2}$/', $dob)) $errors[] = "dob";
if (empty($schoolName)) $errors[] = "schoolName";
if (empty($schoolClass)) $errors[] = "schoolClass";
if (empty($parentName)) $errors[] = "parentName";
if (empty($phone)) $errors[] = "phone";
if (empty($address)) $errors[] = "address";
if ($declaration !== "1" && $declaration !== "on" && $declaration !== "true") $errors[] = "declaration";
if ($email && !filter_var($email, FILTER_VALIDATE_EMAIL)) $errors[] = "email";

if (!empty($errors)) {
  echo json_encode(["success" => false, "errors" => $errors]);
  exit;
}

$pdo = getDbConnection();

/**
 * Application reference: IBD-YYYY-XXXXXX, unique and never reused.
 * Stored in the existing unique registration_id column, so no extra table is needed.
 */
function generate_application_reference(PDO $pdo) {
  $year = date('Y');
  do {
    $ref = 'IBD-' . $year . '-' . strtoupper(bin2hex(random_bytes(3)));
    $stmt = $pdo->prepare("SELECT COUNT(*) FROM students WHERE registration_id = ?");
    $stmt->execute([$ref]);
    $exists = (int)$stmt->fetchColumn() > 0;
  } while ($exists);
  return $ref;
}

// Payment status column is added when missing (idempotent). If the DB user cannot
// alter the table, the status is still recorded in notes and registration still works.
$hasPaymentStatus = true;
try {
  $check = $pdo->prepare("SELECT COUNT(*) FROM information_schema.COLUMNS
                          WHERE TABLE_SCHEMA = DATABASE() AND TABLE_NAME = 'students'
                            AND COLUMN_NAME = 'payment_status'");
  $check->execute();
  if ((int)$check->fetchColumn() === 0) {
    $pdo->exec("ALTER TABLE students ADD COLUMN payment_status ENUM('pending','paid') NOT NULL DEFAULT 'pending' AFTER status");
  }
} catch (Exception $e) {
  $hasPaymentStatus = false;
}

$regId = generate_application_reference($pdo);

// Keep both optional text fields without needing new database columns.
$notesParts = [];
if ($healthIssues !== "") $notesParts[] = "Health issues/allergies: " . $healthIssues;
if ($additionalInfo !== "") $notesParts[] = "Additional information: " . $additionalInfo;
if (!$hasPaymentStatus) $notesParts[] = "Payment status: pending / Haijalipiwa";
$notes = !empty($notesParts) ? implode("\n\n", $notesParts) : null;

if ($hasPaymentStatus) {
  $stmt = $pdo->prepare("INSERT INTO students
      (registration_id, student_type, full_name, date_of_birth, current_class,
       parent_name, parent_phone, parent_email, address, school, status, payment_status, notes,
       registered_at, created_at, updated_at)
      VALUES (?,?,?,?,?,?,?,?,?,?,?,?,?,NOW(),NOW(),NOW())");
  $stmt->execute([
      $regId,
      "new",
      $studentName,
      $dob,
      $schoolClass,
      $parentName,
      $phone,
      $email !== "" ? $email : null,
      $address,
      $schoolName,
      "Pending",
      "pending",
      $notes
  ]);
} else {
  $stmt = $pdo->prepare("INSERT INTO students
      (registration_id, student_type, full_name, date_of_birth, current_class,
       parent_name, parent_phone, parent_email, address, school, status, notes,
       registered_at, created_at, updated_at)
      VALUES (?,?,?,?,?,?,?,?,?,?,?,?,NOW(),NOW(),NOW())");
  $stmt->execute([
      $regId,
      "new",
      $studentName,
      $dob,
      $schoolClass,
      $parentName,
      $phone,
      $email !== "" ? $email : null,
      $address,
      $schoolName,
      "Pending",
      $notes
  ]);
}

echo json_encode([
  "success" => true,
  "application_reference" => $regId,
  "registration_id" => $regId,
  "payment_status" => "pending"
]);
