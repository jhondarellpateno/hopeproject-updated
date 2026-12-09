<?php
session_start();
if (!isset($_SESSION['user_id'])) {
    header('Location: ../index.php');
    exit();
}
$roleKey = strtolower(str_replace([' ', '-', '_'], '', (string) ($_SESSION['user_type'] ?? '')));
$homePages = [
    'teacher' => 'teacher-homepage.php',
    'student' => 'student-homepage.php',
    'manager' => 'manager-homepage.php',
    'admin' => 'manager-homepage.php',
    'superadmin' => 'super-admin-dashboard.php',
    'guidancecounsellor' => 'guidance-counsellor-homepage.php',
    'guidancecounselor' => 'guidance-counsellor-homepage.php'
];
if (in_array($roleKey, ['manager', 'admin'], true)) {
    header('Location: appointments.php');
    exit();
}
header('Location: ' . ($homePages[$roleKey] ?? '../index.php'));
exit();
?>