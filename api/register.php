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

  $columns = student_columns($pdo);

  function registration_ref(PDO $pdo, array $columns) {
    $year = date('Y');
    do {
      $ref = 'REG-' . $year . '-' . strtoupper(bin2hex(random_bytes(3)));
      $exists = false;
      if (isset($columns['registration_id'])) {
        $stmt = $pdo->prepare("SELECT COUNT(*) FROM students WHERE registration_id = ?");
        $stmt->execute([$ref]);
        $exists = (int)$stmt->fetchColumn() > 0;
      }
    } while ($exists);
    return $ref;
  }

  $regId = registration_ref($pdo, $columns);

  $notesParts = [];
  if ($healthIssues !== "") $notesParts[] = "Health issues/allergies: " . $healthIssues;
  if ($additionalInfo !== "") $notesParts[] = "Additional information: " . $additionalInfo;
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
    'notes'           => $notes,
    'registered_at'   => date('Y-m-d H:i:s'),
  ];

  $insert = [];
  foreach ($data as $name => $value) {
    if (isset($columns[$name])) $insert[$name] = $value;
  }
  if (empty($insert)) {
    throw new RuntimeException('No valid student columns found for insert');
  }

  $sql = "INSERT INTO students (" . implode(', ', array_keys($insert)) . ")
          VALUES (" . implode(', ', array_fill(0, count($insert), '?')) . ")";
  $stmt = $pdo->prepare($sql);
  $stmt->execute(array_values($insert));

  echo json_encode([
    "success" => true,
    "registration_id" => $regId
  ]);

} catch (Throwable $e) {
  error_log('Registration failed: ' . $e->getMessage());
  http_response_code(500);
  echo json_encode([
    "success" => false,
    "error" => "registration_failed",
    "message" => $e->getMessage()
  ]);
}
