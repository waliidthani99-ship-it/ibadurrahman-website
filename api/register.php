<?php
header("Content-Type: application/json; charset=utf-8");
require_once __DIR__ . "/../includes/init.php";

function v($k){ return trim($_POST[$k] ?? ""); }

$errors = [];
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

try {
  $pdo = getDbConnection();

  /**
   * Read the real columns from the live database, then add any of the newer
   * columns that are still missing. This keeps registration from failing after
   * a deployment against an older students table.
   */
  function student_columns(PDO $pdo) {
    $stmt = $pdo->prepare("SELECT COLUMN_NAME FROM information_schema.COLUMNS
                            WHERE TABLE_SCHEMA = DATABASE() AND TABLE_NAME = 'students'");
    $stmt->execute();
    $columns = [];
    foreach ($stmt->fetchAll(PDO::FETCH_COLUMN) as $name) {
      $columns[$name] = true;
    }
    return $columns;
  }

  function add_student_column(PDO $pdo, array &$columns, $name, $definition) {
    if (isset($columns[$name])) return;
    try {
      $pdo->exec("ALTER TABLE students ADD COLUMN $name $definition");
      $columns[$name] = true;
    } catch (Throwable $e) {
      // Column stays missing; the insert below will simply skip it.
      error_log("Could not add students.$name: " . $e->getMessage());
    }
  }

  $columns = student_columns($pdo);
  add_student_column($pdo, $columns, 'registration_number', "VARCHAR(50) NULL");
  add_student_column($pdo, $columns, 'student_type', "ENUM('legacy','new') NOT NULL DEFAULT 'new'");
  add_student_column($pdo, $columns, 'current_class', "VARCHAR(100) NULL");
  add_student_column($pdo, $columns, 'admission_year', "SMALLINT NULL");
  add_student_column($pdo, $columns, 'registered_at', "DATETIME NULL");
  add_student_column($pdo, $columns, 'payment_status', "ENUM('pending','paid') NOT NULL DEFAULT 'pending'");
  $columns = student_columns($pdo);

  // Application reference IBD-YYYY-XXXXXX, unique against existing records.
  function application_reference(PDO $pdo, array $columns) {
    $year = date('Y');
    do {
      $ref = 'IBD-' . $year . '-' . strtoupper(bin2hex(random_bytes(3)));
      $exists = false;
      if (isset($columns['registration_id'])) {
        $stmt = $pdo->prepare("SELECT COUNT(*) FROM students WHERE registration_id = ?");
        $stmt->execute([$ref]);
        $exists = (int)$stmt->fetchColumn() > 0;
      }
    } while ($exists);
    return $ref;
  }

  $regId = application_reference($pdo, $columns);

  $notesParts = [];
  if ($healthIssues !== "") $notesParts[] = "Health issues/allergies: " . $healthIssues;
  if ($additionalInfo !== "") $notesParts[] = "Additional information: " . $additionalInfo;
  if (!isset($columns['payment_status'])) $notesParts[] = "Payment status: pending / Haijalipiwa";
  $notes = !empty($notesParts) ? implode("\n\n", $notesParts) : null;

  $data = [
    'registration_id' => $regId,
    'student_type'    => 'new',
    'full_name'       => $studentName,
    'date_of_birth'   => $dob,
    'current_class'   => $schoolClass,
    'parent_name'     => $parentName,
    'parent_phone'    => $phone,
    'parent_email'    => $email !== "" ? $email : null,
    'address'         => $address,
    'school'          => $schoolName,
    'status'          => 'Pending',
    'payment_status'  => 'pending',
    'notes'           => $notes,
    'registered_at'   => date('Y-m-d H:i:s'),
  ];

  // Only insert columns that actually exist, so an older schema cannot break us.
  $insert = [];
  foreach ($data as $name => $value) {
    if (isset($columns[$name])) $insert[$name] = $value;
  }
  if (!isset($insert['registration_id'])) {
    throw new RuntimeException('Required column students.registration_id is missing');
  }

  $sql = "INSERT INTO students (" . implode(', ', array_keys($insert)) . ")
          VALUES (" . implode(', ', array_fill(0, count($insert), '?')) . ")";
  $stmt = $pdo->prepare($sql);
  $stmt->execute(array_values($insert));

  echo json_encode([
    "success" => true,
    "application_reference" => $regId,
    "registration_id" => $regId,
    "payment_status" => "pending"
  ]);

} catch (Throwable $e) {
  // Temporary diagnostics: log server-side and return the real message so the
  // exact cause is visible while debugging the live deployment.
  error_log('Registration failed: ' . $e->getMessage());
  http_response_code(500);
  echo json_encode([
    "success" => false,
    "error" => "registration_failed",
    "message" => $e->getMessage()
  ]);
}
