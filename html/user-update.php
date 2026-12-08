<?php
include "mental-health-db.php";
session_start();

if (!isset($_SESSION['user_id'])) {
    header("Location: ../index.php");
    exit();
}

$user_id2 = (int) $_SESSION['user_id'];
$portalRoleKey = strtolower(str_replace([' ', '-', '_'], '', (string)($_SESSION['user_type'] ?? '')));
$portalHomePage = [
    'teacher' => 'teacher-homepage.php',
    'student' => 'student-homepage.php',
    'member' => 'student-homepage.php',
    'superadmin' => 'super-admin-dashboard.php',
    'manager' => 'manager-homepage.php',
    'admin' => 'manager-homepage.php',
    'guidancecounsellor' => 'guidance-counsellor-homepage.php',
    'guidancecounselor' => 'guidance-counsellor-homepage.php'
][$portalRoleKey] ?? '../index.php';
$isManagerViewer = in_array($portalRoleKey, ['manager', 'admin'], true);
$isSuperAdminViewer = $portalRoleKey === 'superadmin';
$isTeacherViewer = $portalRoleKey === 'teacher';
$isStudentViewer = in_array($portalRoleKey, ['student', 'member'], true);
$isCounsellorViewer = in_array($portalRoleKey, ['guidancecounsellor', 'guidancecounselor'], true);
$canManageProfiles = $isManagerViewer || $isSuperAdminViewer;

$targetUserId = $_SERVER['REQUEST_METHOD'] === 'POST' && isset($_POST['user_id'])
    ? (int) $_POST['user_id']
    : (isset($_GET['user_id']) ? (int) $_GET['user_id'] : $user_id2);
$target_user_id = $targetUserId;
$isOwnProfile = (int) $targetUserId === (int) $_SESSION['user_id'];

if (!$canManageProfiles && !$isOwnProfile) {
    header("Location: " . $portalHomePage);
    exit();
}
if ($canManageProfiles && !$isOwnProfile) {
    $targetRoleResult = mysqli_query($conn, "SELECT user_type FROM users WHERE user_id='$targetUserId'");
    if (!$targetRoleResult) {
        die("Unable to load the account role.");
    }
    $targetRoleRow = mysqli_fetch_assoc($targetRoleResult);
    $targetRoleKey = strtolower(str_replace([' ', '-', '_'], '', (string) ($targetRoleRow['user_type'] ?? '')));
    $managerIsBlockedFromTarget = $isManagerViewer && $targetRoleKey === 'superadmin';
    if ($managerIsBlockedFromTarget) {
        header("Location: users.php");
        exit();
    }
    if (!$targetRoleRow) {
        header("Location: " . $portalHomePage);
        exit();
    }
}

$userUpdateCsrfToken = $_SESSION['user_update_csrf_token'] ?? '';
if (!is_string($userUpdateCsrfToken) || $userUpdateCsrfToken === '') {
    $userUpdateCsrfToken = bin2hex(random_bytes(32));
    $_SESSION['user_update_csrf_token'] = $userUpdateCsrfToken;
}

$passwordFeedback = $_SESSION['user_update_password_feedback'] ?? null;
unset($_SESSION['user_update_password_feedback']);
if (!is_array($passwordFeedback) || !isset($passwordFeedback['type'], $passwordFeedback['message'])) {
    $passwordFeedback = null;
}

$profile = "SELECT name, email, profilepic, user_type, user_status FROM users WHERE user_id='$user_id2'";
$profile2 = mysqli_query($conn, $profile);
$user_data = ($profile2 && mysqli_num_rows($profile2) > 0) ? mysqli_fetch_assoc($profile2) : [];
$currentRoleKey = strtolower(str_replace([' ', '-', '_'], '', (string) ($user_data['user_type'] ?? '')));
if (!$user_data || $user_data['user_status'] !== 'Approved' || $currentRoleKey !== $portalRoleKey) {
    session_unset();
    session_destroy();
    header("Location: mental-health-login.php");
    exit();
}

if ($_SERVER['REQUEST_METHOD'] === 'POST' && isset($_POST['delete_user'])) {
    $submittedToken = $_POST['csrf_token'] ?? '';
    $deleteUserId = filter_var($_POST['delete_user_id'] ?? null, FILTER_VALIDATE_INT);
    if (!$canManageProfiles || $isOwnProfile) {
        http_response_code(403);
        exit('You are not allowed to delete this account.');
    }
    if (!is_string($submittedToken) || !hash_equals($userUpdateCsrfToken, $submittedToken)) {
        http_response_code(403);
        exit('Invalid request token.');
    }
    if ($deleteUserId === false || $deleteUserId !== $target_user_id) {
        http_response_code(400);
        exit('Invalid user identifier.');
    }

    $deleteTargetQuery = $conn->prepare('SELECT user_type FROM users WHERE user_id = ? LIMIT 1');
    if ($deleteTargetQuery === false) {
        die('Unable to verify the selected account.');
    }
    $deleteTargetQuery->bind_param('i', $deleteUserId);
    if (!$deleteTargetQuery->execute()) {
        die('Unable to verify the selected account.');
    }
    $deleteTarget = $deleteTargetQuery->get_result()->fetch_assoc();
    $deleteTargetQuery->close();
    $deleteTargetRole = strtolower(str_replace([' ', '-', '_'], '', (string) ($deleteTarget['user_type'] ?? '')));
    if ($deleteUserId === $user_id2 || in_array($deleteTargetRole, ['manager', 'superadmin'], true)) {
        http_response_code(403);
        exit('This account cannot be deleted.');
    }
    if (!$deleteTarget) {
        http_response_code(404);
        exit('The selected user could not be found.');
    }

    $deleteStatement = $conn->prepare("DELETE FROM users WHERE user_id = ? AND user_id <> ? AND LOWER(REPLACE(REPLACE(REPLACE(user_type, ' ', ''), '-', ''), '_', '')) NOT IN ('manager', 'superadmin')");
    if ($deleteStatement === false) {
        die('Unable to prepare the user deletion.');
    }
    $deleteStatement->bind_param('ii', $deleteUserId, $user_id2);
    if (!$deleteStatement->execute()) {
        die('Unable to delete the selected user.');
    }
    if ($deleteStatement->affected_rows !== 1) {
        http_response_code(403);
        exit('This account cannot be deleted.');
    }
    $deleteStatement->close();
    header('Location: users.php');
    exit();
}

$viewer_name = !empty($user_data['name']) ? $user_data['name'] : (!empty($_SESSION['name']) ? $_SESSION['name'] : 'User');
$viewer_role_label = !empty($user_data['user_type']) ? $user_data['user_type'] : (!empty($_SESSION['user_type']) ? $_SESSION['user_type'] : 'User');
if ($isCounsellorViewer) {
    $viewer_role_label = 'GUIDANCE COUNSELLOR';
} elseif ($isTeacherViewer) {
    $viewer_role_label = 'Teacher';
} elseif ($isStudentViewer) {
    $viewer_role_label = 'Student';
} elseif ($isManagerViewer) {
    $viewer_role_label = 'Manager';
} elseif ($isSuperAdminViewer) {
    $viewer_role_label = 'Super Admin';
}

$has_profilepic = false;
$profilepic_src = "";
if (!empty($user_data['profilepic'])) {
    $finfo = finfo_open();
    $mime = @finfo_buffer($finfo, $user_data['profilepic'], FILEINFO_MIME_TYPE);
    if ($mime && strpos($mime, 'image/') === 0) {
        $has_profilepic = true;
        $profilepic_src = 'data: ' . $mime . ';base64,' . base64_encode($user_data['profilepic']);
    }
}

$pending_count = 0;
if ($isManagerViewer) {
    $pending_q = mysqli_query($conn, "SELECT COUNT(*) as cnt FROM users WHERE user_status = 'Pending' OR user_type = 'PENDING'");
    $pending_count = $pending_q ? (int)(mysqli_fetch_assoc($pending_q)['cnt'] ?? 0) : 0;
}

$edit_user_id = $target_user_id;

if (isset($_POST['updatebutton'])) {
    $edit_user_id = $targetUserId;

    $passwordUpdateHash = null;
    if ($isOwnProfile) {
        $newPassword = (string) ($_POST['new_password'] ?? '');
        if ($newPassword !== '') {
            $currentPassword = (string) ($_POST['current_password'] ?? '');
            $confirmNewPassword = (string) ($_POST['confirm_new_password'] ?? '');
            if ($newPassword !== $confirmNewPassword) {
                $_SESSION['user_update_password_feedback'] = [
                    'type' => 'error',
                    'message' => 'The new password and confirmation do not match.'
                ];
                header('Location: user-update.php?user_id=' . $edit_user_id);
                exit();
            }

            $passwordStatement = $conn->prepare('SELECT password FROM users WHERE user_id = ?');
            if ($passwordStatement === false) {
                die('Unable to prepare the password verification.');
            }
            $passwordStatement->bind_param('i', $user_id2);
            if (!$passwordStatement->execute()) {
                die('Unable to verify the current password.');
            }
            $passwordStatement->bind_result($storedPassword);
            if (!$passwordStatement->fetch()) {
                $passwordStatement->close();
                die('Unable to find the current account password.');
            }
            $passwordStatement->close();
            $storedPassword = (string) $storedPassword;
            $storedPasswordInfo = password_get_info($storedPassword);
            $hashedPassword = !empty($storedPasswordInfo['algo']);
            $currentPasswordMatches = $hashedPassword
                ? password_verify($currentPassword, $storedPassword)
                : hash_equals($storedPassword, $currentPassword);

            if (!$currentPasswordMatches) {
                $_SESSION['user_update_password_feedback'] = [
                    'type' => 'error',
                    'message' => 'The current password is incorrect.'
                ];
                header('Location: user-update.php?user_id=' . $edit_user_id);
                exit();
            }

            $passwordUpdateHash = password_hash($newPassword, PASSWORD_DEFAULT);
        }
    }

    $name       = mysqli_real_escape_string($conn, $_POST['name'] ?? '');
    $email      = mysqli_real_escape_string($conn, $_POST['email'] ?? '');
    $age        = mysqli_real_escape_string($conn, $_POST['age'] ?? '');
    $sex        = mysqli_real_escape_string($conn, $_POST['sex'] ?? '');
    $address    = mysqli_real_escape_string($conn, $_POST['address'] ?? '');
    $dob        = mysqli_real_escape_string($conn, $_POST['dob'] ?? '');
    $contactno  = mysqli_real_escape_string($conn, $_POST['contactno'] ?? '');
    $usertype   = $isManagerViewer
        ? mysqli_real_escape_string($conn, $_POST['usertype'] ?? '')
        : mysqli_real_escape_string($conn, (string) ($isOwnProfile ? $user_data['user_type'] : $targetRoleRow['user_type']));
    if ($isManagerViewer && !in_array($usertype, ['Student', 'Guidancecounsellor', 'Teacher', 'Manager'], true)) {
        header("Location: " . $portalHomePage);
        exit();
    }
    $target_status_result = mysqli_query($conn, "SELECT user_status FROM users WHERE user_id='$edit_user_id'");
    if (!$target_status_result) {
        die("Unable to load the account status.");
    }
    $target_status_row = mysqli_fetch_assoc($target_status_result);
    if (!$target_status_row) {
        die("Unable to find the account being edited.");
    }
    $user_status = ($target_status_row['user_status'] ?? '') === 'Inactive' ? 'Inactive' : 'Approved';

    if (!empty($_FILES['profilepic']['tmp_name'])) {
        $profilepic = addslashes(file_get_contents($_FILES['profilepic']['tmp_name']));
        $passwordSql = $passwordUpdateHash === null ? '' : ", password='" . mysqli_real_escape_string($conn, $passwordUpdateHash) . "'";
        $updatesql = "UPDATE users SET name='$name', email='$email', age='$age', sex='$sex', address='$address', date_of_birth='$dob', contactno='$contactno', user_type='$usertype', user_status='$user_status', profilepic='$profilepic'$passwordSql WHERE user_id='$edit_user_id'";
    } else {
        $passwordSql = $passwordUpdateHash === null ? '' : ", password='" . mysqli_real_escape_string($conn, $passwordUpdateHash) . "'";
        $updatesql = "UPDATE users SET name='$name', email='$email', age='$age', sex='$sex', address='$address', date_of_birth='$dob', contactno='$contactno', user_type='$usertype', user_status='$user_status'$passwordSql WHERE user_id='$edit_user_id'";
    }

    if (!mysqli_query($conn, $updatesql)) {
        die('Unable to update the selected account.');
    }
    require_once __DIR__ . '/activity-log-schema.php';
    logActivity(
        $conn,
        $user_id2,
        (string) ($_SESSION['name'] ?? $viewer_name),
        (string) ($_SESSION['user_type'] ?? $viewer_role_label),
        'Profile Updated',
        'Updated profile and role information for user #' . (int) $edit_user_id . ' (role: ' . $usertype . ').'
    );
    if ($passwordUpdateHash !== null) {
        $_SESSION['user_update_password_feedback'] = [
            'type' => 'success',
            'message' => 'Your password has been updated successfully.'
        ];
        header('Location: user-update.php?user_id=' . $edit_user_id);
        exit();
    }
    header("Location: " . $portalHomePage);
    exit();
}

$result = mysqli_query($conn, "SELECT * FROM users WHERE user_id='$edit_user_id'");
$row = mysqli_fetch_assoc($result);
$targetAccountRoleKey = strtolower(str_replace([' ', '-', '_'], '', (string) ($row['user_type'] ?? '')));
$canDeleteTarget = !$isOwnProfile && !in_array($targetAccountRoleKey, ['manager', 'superadmin'], true);

$edit_pic_src = "";
if (!empty($row['profilepic'])) {
    $fi = finfo_open();
    $em = @finfo_buffer($fi, $row['profilepic'], FILEINFO_MIME_TYPE);
    if ($em && strpos($em, 'image/') === 0) {
        $edit_pic_src = 'data: ' . $em . ';base64,' . base64_encode($row['profilepic']);
    }
}
?>
<!DOCTYPE html>
<html lang="en">
<head>
    <meta charset="UTF-8">
    <meta name="viewport" content="width=device-width, initial-scale=1.0">
    <title><?= $isOwnProfile ? 'Edit Profile' : 'Manage User' ?> - H.O.P.E.</title>
<link rel="stylesheet" href="../assets/css/user-update.css">
</head>
<body class="dashboard-page">
    <aside class="sidebar">
        <div class="sidebar-brand">
            <a href="<?= htmlspecialchars($portalHomePage, ENT_QUOTES) ?>" class="brand-link">
                <img src="../images/hope-logo.png" alt="H.O.P.E. Logo" class="sidebar-logo">
            </a>
        </div>

        <div class="sidebar-user">
            <div class="user-avatar-sm">
                <?php if (!empty($has_profilepic)): ?>
                    <img src="<?= htmlspecialchars($profilepic_src, ENT_QUOTES) ?>" alt="<?= htmlspecialchars($viewer_name) ?>">
                <?php else: ?>
                    <span class="avatar-initials"><?= strtoupper(substr($viewer_name, 0, 1)) ?></span>
                <?php endif; ?>
            </div>
            <div class="user-details">
                <h4 class="user-name"><?= htmlspecialchars($viewer_name) ?></h4>
                <span class="user-role"><?= htmlspecialchars($viewer_role_label) ?></span>
            </div>
        </div>

        <nav class="sidebar-nav">
            <span class="nav-section-title">MAIN NAVIGATION</span>
            <ul class="nav-list">
                <?php if ($isTeacherViewer): ?>
                <li><a href="teacher-homepage.php" class="nav-item"><svg class="nav-icon" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2" stroke-linecap="round" stroke-linejoin="round"><rect x="3" y="3" width="7" height="7"></rect><rect x="14" y="3" width="7" height="7"></rect><rect x="14" y="14" width="7" height="7"></rect><rect x="3" y="14" width="7" height="7"></rect></svg><span>Home</span></a></li>
                <li><a href="students.php" class="nav-item"><svg class="nav-icon" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2" stroke-linecap="round" stroke-linejoin="round"><path d="M17 21v-2a4 4 0 0 0-4-4H5a4 4 0 0 0-4 4v2"></path><circle cx="9" cy="7" r="4"></circle><path d="M23 21v-2a4 4 0 0 0-3-3.87"></path><path d="M16 3.13a4 4 0 0 1 0 7.75"></path></svg><span>Students</span></a></li>
                <li><a href="reports.php" class="nav-item"><svg class="nav-icon" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2" stroke-linecap="round" stroke-linejoin="round"><line x1="18" y1="20" x2="18" y2="10"></line><line x1="12" y1="20" x2="12" y2="4"></line><line x1="6" y1="20" x2="6" y2="14"></line></svg><span>Reports</span></a></li>
                <?php elseif ($isStudentViewer): ?>
                <li><a href="student-homepage.php" class="nav-item"><svg class="nav-icon" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2" stroke-linecap="round" stroke-linejoin="round" aria-hidden="true"><rect x="3" y="3" width="7" height="7"></rect><rect x="14" y="3" width="7" height="7"></rect><rect x="14" y="14" width="7" height="7"></rect><rect x="3" y="14" width="7" height="7"></rect></svg><span>Dashboard</span></a></li>
                <li><a href="book-an-appointment.php" class="nav-item"><svg class="nav-icon" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2" stroke-linecap="round" stroke-linejoin="round" aria-hidden="true"><rect x="3" y="4" width="18" height="18" rx="2" ry="2"></rect><line x1="16" y1="2" x2="16" y2="6"></line><line x1="8" y1="2" x2="8" y2="6"></line><line x1="3" y1="10" x2="21" y2="10"></line></svg><span>Book Appointment</span></a></li>
                <li><a href="assessments.php" class="nav-item"><svg class="nav-icon" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2" stroke-linecap="round" stroke-linejoin="round" aria-hidden="true"><rect x="5" y="4" width="14" height="18" rx="2"></rect><path d="M9 4V3h6v1M8 11h8M8 15h8"></path></svg><span>Assessments</span></a></li>
                <?php elseif ($isCounsellorViewer): ?>
                <li><a href="guidance-counsellor-homepage.php" class="nav-item"><svg class="nav-icon" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2" stroke-linecap="round" stroke-linejoin="round"><rect x="3" y="3" width="7" height="7"></rect><rect x="14" y="3" width="7" height="7"></rect><rect x="14" y="14" width="7" height="7"></rect><rect x="3" y="14" width="7" height="7"></rect></svg><span>Home</span></a></li>
                <li><a href="students.php" class="nav-item"><svg class="nav-icon" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2" stroke-linecap="round" stroke-linejoin="round"><path d="M22 10v6M2 10l10-5 10 5-10 5z"></path><path d="M6 12v5c3 3 9 3 12 0v-5"></path></svg><span>Students</span></a></li>
                <li><a href="reports.php" class="nav-item"><svg class="nav-icon" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2" stroke-linecap="round" stroke-linejoin="round"><line x1="18" y1="20" x2="18" y2="10"></line><line x1="12" y1="20" x2="12" y2="4"></line><line x1="6" y1="20" x2="6" y2="14"></line></svg><span>Reports</span></a></li>
                <li><a href="appointments.php" class="nav-item"><svg class="nav-icon" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2" stroke-linecap="round" stroke-linejoin="round"><rect x="3" y="4" width="18" height="18" rx="2" ry="2"></rect><line x1="16" y1="2" x2="16" y2="6"></line><line x1="8" y1="2" x2="8" y2="6"></line><line x1="3" y1="10" x2="21" y2="10"></line></svg><span>Appointments</span></a></li>
                <?php elseif ($isSuperAdminViewer): ?>
                <li><a href="super-admin-dashboard.php" class="nav-item"><span class="nav-icon" aria-hidden="true">⌂</span><span>Dashboard</span></a></li>
                <li><a href="super-admin-dashboard.php#users" class="nav-item"><span class="nav-icon" aria-hidden="true">▦</span><span>Users</span></a></li>
                <li><a href="super-admin-dashboard.php#logs" class="nav-item"><span class="nav-icon" aria-hidden="true">≡</span><span>System Audit Logs</span></a></li>
                <li><a href="super-admin-dashboard.php#maintenance" class="nav-item"><span class="nav-icon" aria-hidden="true">⚙</span><span>System Maintenance</span></a></li>
                <?php else: ?>
                <li><a href="manager-homepage.php" class="nav-item"><svg class="nav-icon" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2" stroke-linecap="round" stroke-linejoin="round"><rect x="3" y="3" width="7" height="7"></rect><rect x="14" y="3" width="7" height="7"></rect><rect x="14" y="14" width="7" height="7"></rect><rect x="3" y="14" width="7" height="7"></rect></svg><span>Dashboard</span></a></li>
                <li><a href="users.php" class="nav-item <?= !$isOwnProfile ? 'active' : '' ?>"><svg class="nav-icon" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2" stroke-linecap="round" stroke-linejoin="round"><path d="M17 21v-2a4 4 0 0 0-4-4H5a4 4 0 0 0-4 4v2"></path><circle cx="9" cy="7" r="4"></circle><path d="M23 21v-2a4 4 0 0 0-3-3.87"></path><path d="M16 3.13a4 4 0 0 1 0 7.75"></path></svg><span>Users</span><?php if (!empty($pending_count)): ?><span class="nav-counter"><?= $pending_count ?></span><?php endif; ?></a></li>
                <?php if ($isManagerViewer): ?>
                <li><a href="appointments.php" class="nav-item"><span class="nav-icon">▣</span><span>Appointments</span></a></li>
                <li><a href="reports.php" class="nav-item"><span class="nav-icon">▤</span><span>Assessment Records</span></a></li>
                <li><a href="activity-logs.php" class="nav-item"><span class="nav-icon">◷</span><span>Activity Logs</span></a></li>
                <?php else: ?>
                <li><a href="guidance-counsellors.php" class="nav-item"><svg class="nav-icon" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2" stroke-linecap="round" stroke-linejoin="round"><path d="M20 21v-2a4 4 0 0 0-4-4H8a4 4 0 0 0-4 4v2"></path><circle cx="12" cy="7" r="4"></circle></svg><span>Guidance Counsellors</span></a></li>
                <li><a href="students.php" class="nav-item"><svg class="nav-icon" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2" stroke-linecap="round" stroke-linejoin="round"><path d="M22 10v6M2 10l10-5 10 5-10 5z"></path><path d="M6 12v5c3 3 9 3 12 0v-5"></path></svg><span>Students</span></a></li>
                <li><a href="teachers.php" class="nav-item"><svg class="nav-icon" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2" stroke-linecap="round" stroke-linejoin="round"><path d="M4 19.5A2.5 2.5 0 0 1 6.5 17H20"></path><path d="M6.5 2H20v20H6.5A2.5 2.5 0 0 1 4 19.5v-15A2.5 2.5 0 0 1 6.5 2z"></path></svg><span>Teachers</span></a></li>
                <?php endif; ?>
                <?php endif; ?>
            </ul>

            <span class="nav-section-title">ACCOUNT</span>
            <ul class="nav-list">
                <li>
                    <a href="user-update.php?user_id=<?= $isStudentViewer ? (int) $_SESSION['user_id'] : $user_id2 ?>" class="nav-item <?= $isOwnProfile || $isSuperAdminViewer ? 'active' : '' ?>">
                        <svg class="nav-icon" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2" stroke-linecap="round" stroke-linejoin="round"><path d="M11 4H4a2 2 0 0 0-2 2v14a2 2 0 0 0 2 2h14a2 2 0 0 0 2-2v-7"></path><path d="M18.5 2.5a2.121 2.121 0 0 1 3 3L12 15l-4 1 1-4 9.5-9.5z"></path></svg>
                        <span>Edit Profile</span>
                    </a>
                </li>
                <li>
                    <a href="<?= $isStudentViewer ? 'logout.php' : 'mental-health-logout.php' ?>" class="nav-item nav-logout">
                        <svg class="nav-icon" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2" stroke-linecap="round" stroke-linejoin="round"><path d="M9 21H5a2 2 0 0 1-2-2V5a2 2 0 0 1 2-2h4"></path><polyline points="16 17 21 12 16 7"></polyline><line x1="21" y1="12" x2="9" y2="12"></line></svg>
                        <span>Log Out</span>
                    </a>
                </li>
            </ul>
        </nav>
    </aside>

    <main class="main-content">
        <button type="button" class="sidebar-toggle dashboard-sidebar-toggle" data-sidebar-toggle aria-label="Toggle sidebar" title="Toggle sidebar" aria-expanded="true">☰</button>
        <header class="dashboard-header">
            <div class="header-titles">
                <span class="header-badge">ACCOUNT</span>
                <h1 class="header-title"><?= $isOwnProfile ? 'Edit Profile' : 'Manage User' ?></h1>
                <p class="header-subtitle">Update user account details, role assignment, and profile picture.</p>
            </div>
            <div class="header-actions"><!-- Back to Dashboard Button -->

            </div>
        </header>

        <section class="page-section">
            <div class="card update-card">
                <div class="card-header">
                    <span class="card-tag">USER RECORD</span>
                    <h2 class="card-title">Profile Information</h2>
                </div>

                <div class="update-card-body">
                    
                    <div class="update-avatar-col">
                        <?php if ($edit_pic_src): ?>
                            <img src="<?= $edit_pic_src ?>" alt="Profile" class="update-avatar-img">
                        <?php else: ?>
                            <div class="avatar-lg-placeholder">
                                <span><?= strtoupper(substr($row['name'] ?? 'U', 0, 1)) ?></span>
                            </div>
                        <?php endif; ?>
                        <p class="update-avatar-name"><?= htmlspecialchars($row['name'] ?? '') ?></p>
                        <span class="meta-pill"><?= htmlspecialchars($row['user_type'] ?? '') ?></span>
                    </div>

                    
                    <div class="update-form-col">
                        <form id="user-update-form" method="POST" enctype="multipart/form-data" class="update-form">
                            <input type="hidden" name="user_id" value="<?= (int) $targetUserId ?>">
                            <?php if ($isOwnProfile && $passwordFeedback !== null): ?>
                                <?php $passwordFeedbackIsError = $passwordFeedback['type'] === 'error'; ?>
                                <div class="password-feedback <?= $passwordFeedbackIsError ? 'is-error' : 'is-success' ?>" role="<?= $passwordFeedbackIsError ? 'alert' : 'status' ?>">
                                    <?= htmlspecialchars((string) $passwordFeedback['message'], ENT_QUOTES, 'UTF-8') ?>
                                </div>
                            <?php endif; ?>
                            <div class="form-row">
                                <div class="form-group">
                                    <label class="form-label">Full Name</label>
                                    <input type="text" name="name" class="form-input" placeholder="Enter full name" value="<?= htmlspecialchars($row['name'] ?? '') ?>" required>
                                </div>
                                <div class="form-group">
                                    <label class="form-label">Email Address</label>
                                    <input type="email" name="email" class="form-input" placeholder="Enter email" value="<?= htmlspecialchars($row['email'] ?? '') ?>" required>
                                </div>
                            </div>

                            <div class="form-row">
                                <div class="form-group">
                                    <label class="form-label">Age</label>
                                    <input type="number" name="age" class="form-input" placeholder="Age" value="<?= htmlspecialchars($row['age'] ?? '') ?>" required>
                                </div>
                                <div class="form-group">
                                    <label class="form-label">Sex</label>
                                    <select name="sex" class="form-input" required>
                                        <option value="Male" <?= ($row['sex'] ?? '') === 'Male' ? 'selected' : '' ?>>Male</option>
                                        <option value="Female" <?= ($row['sex'] ?? '') === 'Female' ? 'selected' : '' ?>>Female</option>
                                    </select>
                                </div>
                            </div>

                            <div class="form-row">
                                <div class="form-group">
                                    <label class="form-label">Date of Birth</label>
                                    <input type="text" name="dob" class="form-input" placeholder="yyyy/mm/dd" value="<?= htmlspecialchars($row['date_of_birth'] ?? '') ?>" required>
                                </div>
                                <div class="form-group">
                                    <label class="form-label">Contact No.</label>
                                    <input type="text" name="contactno" class="form-input" placeholder="Contact number" value="<?= htmlspecialchars($row['contactno'] ?? '') ?>" required>
                                </div>
                            </div>

                            <div class="form-group form-group-full">
                                <label class="form-label">Address</label>
                                <input type="text" name="address" class="form-input" placeholder="Enter address" value="<?= htmlspecialchars($row['address'] ?? '') ?>" required>
                            </div>

                            <div class="form-group form-group-full">
                                <label class="form-label">User Role</label>
                                <?php if ($isManagerViewer): ?>
                                    <select name="usertype" class="form-input" required>
                                        <option value="Student"              <?= ($row['user_type'] ?? '') === 'Student'              ? 'selected' : '' ?>>Student</option>
                                        <option value="Guidancecounsellor"   <?= ($row['user_type'] ?? '') === 'Guidancecounsellor'   ? 'selected' : '' ?>>Guidance Counsellor</option>
                                        <option value="Teacher"              <?= ($row['user_type'] ?? '') === 'Teacher'              ? 'selected' : '' ?>>Teacher</option>
                                        <option value="Manager"              <?= ($row['user_type'] ?? '') === 'Manager'              ? 'selected' : '' ?>>Manager</option>
                                    </select>
                                <?php else: ?>
                                    <input type="text" class="form-input" value="<?= htmlspecialchars($row['user_type'] ?? '') ?>" disabled>
                                <?php endif; ?>
                            </div>

                            <div class="form-group form-group-full">
                                <label class="form-label">Profile Picture</label>
                                <input type="file" name="profilepic" class="form-file-input" accept="image/*">
                                <span class="form-hint">Leave blank to keep the current photo.</span>
                            </div>

                            <?php if ($isOwnProfile): ?>
                                <section class="form-group-full password-change-section" aria-labelledby="password-change-heading">
                                    <h3 id="password-change-heading">Change Password (Optional)</h3>
                                    <div class="password-change-fields">
                                        <div class="form-group">
                                            <label class="form-label" for="current-password">Current Password</label>
                                            <input id="current-password" type="password" name="current_password" class="form-input" placeholder="Enter current password" autocomplete="current-password">
                                        </div>
                                        <div class="form-group">
                                            <label class="form-label" for="new-password">New Password</label>
                                            <input id="new-password" type="password" name="new_password" class="form-input" placeholder="Leave blank to keep current password" autocomplete="new-password">
                                        </div>
                                        <div class="form-group password-change-confirm">
                                            <label class="form-label" for="confirm-new-password">Confirm New Password</label>
                                            <input id="confirm-new-password" type="password" name="confirm_new_password" class="form-input" placeholder="Re-enter new password" autocomplete="new-password">
                                        </div>
                                    </div>
                                </section>
                            <?php endif; ?>

                        </form>
                        <div class="form-actions">
                            <button type="submit" name="updatebutton" value="1" form="user-update-form" class="btn-primary">
                                <svg width="18" height="18" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2" aria-hidden="true"><path d="M19 21H5a2 2 0 0 1-2-2V5a2 2 0 0 1 2-2h11l5 5v11a2 2 0 0 1-2 2z"></path><polyline points="17 21 17 13 7 13 7 21"></polyline><polyline points="7 3 7 8 15 8"></polyline></svg>
                                Save Changes
                            </button>
                            <?php if ($canDeleteTarget): ?>
                                <form method="POST" class="delete-user-form" onsubmit="return confirm('Are you sure you want to delete this user?');">
                                    <input type="hidden" name="csrf_token" value="<?= htmlspecialchars($userUpdateCsrfToken, ENT_QUOTES) ?>">
                                    <input type="hidden" name="delete_user_id" value="<?= (int) $target_user_id ?>">
                                    <input type="hidden" name="user_id" value="<?= (int) $targetUserId ?>">
                                    <button type="submit" name="delete_user" value="1" class="delete-user-button">Delete User</button>
                                </form>
                            <?php endif; ?>
                        </div>
                    </div>
                </div>
            </div>
        </section>
    </main>
<script src="../assets/js/animations.js" defer></script>
<script src="../assets/js/sidebar.js" defer></script>
<?php require_once __DIR__ . '/chat-widget.php'; renderFloatingChatWidget($conn); ?>
</body>
</html>