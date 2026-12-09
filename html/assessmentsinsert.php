<?php
session_start();
$roleKey = strtolower(str_replace([' ', '-', '_'], '', (string) ($_SESSION['user_type'] ?? '')));
if (!isset($_SESSION['user_id'])) {
    header('Location: mental-health-login.php');
    exit();
}
if (in_array($roleKey, ['guidancecounsellor', 'guidancecounselor'], true)) {
    header('Location: reports.php');
    exit();
}
$homePages = [
    'student' => 'student-homepage.php',
    'teacher' => 'teacher-homepage.php',
    'manager' => 'manager-homepage.php',
    'admin' => 'manager-homepage.php',
    'superadmin' => 'super-admin-dashboard.php'
];
header('Location: ' . ($homePages[$roleKey] ?? '../index.php'));
exit();
?>