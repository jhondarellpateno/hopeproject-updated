<?php
session_start();
include "mental-health-db.php";

$roleKey = strtolower(str_replace([' ', '-', '_'], '', (string)($_SESSION['user_type'] ?? '')));
$return_to = $_GET['return_to'] ?? 'users.php';
$allowed_return_pages = ['users.php', 'guidance-counsellors.php', 'students.php', 'teachers.php'];
if (!in_array($return_to, $allowed_return_pages, true)) {
    $return_to = 'users.php';
}

if (!isset($_SESSION['user_id'])) {
    header("Location: ../index.php");
    exit();
}

if (!in_array($roleKey, ['manager', 'admin'], true)) {
    header("Location: " . ($return_to === 'students.php' ? 'students.php' : 'students.php'));
    exit();
}

$user_id8 = isset($_GET['user_id']) ? (int)$_GET['user_id'] : 0;
$loggedInUserId = (int) $_SESSION['user_id'];
if ($user_id8 < 1) {
    http_response_code(400);
    exit('Invalid user identifier.');
}

$deleteStatement = $conn->prepare("DELETE FROM users WHERE user_id = ? AND user_id <> ? AND LOWER(REPLACE(REPLACE(REPLACE(user_type, ' ', ''), '-', ''), '_', '')) NOT IN ('manager', 'superadmin')");
if ($deleteStatement === false) {
    die('Unable to prepare the user deletion.');
}
$deleteStatement->bind_param('ii', $user_id8, $loggedInUserId);
if (!$deleteStatement->execute()) {
    die('Unable to delete the selected user.');
}
if ($deleteStatement->affected_rows !== 1) {
    http_response_code(403);
    exit('This account cannot be deleted.');
}
$deleteStatement->close();
header("Location: $return_to");
exit();
?>
