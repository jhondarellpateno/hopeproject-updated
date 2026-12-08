<?php 
    include "mental-health-db.php";
    session_start();
    if(!isset($_SESSION['user_id'])){
        header("Location: ../index.php");
        exit();
    }
    $roleKey = strtolower(str_replace([' ', '-', '_'], '', (string)($_SESSION['user_type'] ?? '')));
    if ($roleKey === 'teacher') {
        header("Location: teacher-homepage.php");
        exit();
    }
    $portalHomePage = [
        'teacher' => 'teacher-homepage.php',
        'student' => 'student-homepage.php',
        'superadmin' => 'super-admin-dashboard.php',
        'manager' => 'manager-homepage.php',
        'admin' => 'manager-homepage.php',
        'guidancecounsellor' => 'guidance-counsellor-homepage.php',
        'guidancecounselor' => 'guidance-counsellor-homepage.php'
    ][$roleKey] ?? '../index.php';
    if(!in_array($roleKey, ['manager','admin','superadmin','teacher','guidancecounsellor','guidancecounselor'], true)){
        header("Location: " . $portalHomePage);
        exit();
    }
    $isTeacher = ($roleKey === 'teacher');
    $isCounsellor = in_array($roleKey, ['guidancecounsellor','guidancecounselor'], true);
    $isManager = in_array($roleKey, ['manager', 'admin', 'superadmin'], true);
    $user_id2 = (int)$_SESSION['user_id'];

    $profile = "SELECT name, profilepic, user_type FROM users WHERE user_id='$user_id2'";
    $profile2 = mysqli_query($conn, $profile);
    $user_data = ($profile2 && mysqli_num_rows($profile2) > 0) ? mysqli_fetch_assoc($profile2) : [];
    $sidebar_name = !empty($user_data['name']) ? $user_data['name'] : (!empty($_SESSION['name']) ? $_SESSION['name'] : 'User');
    $sidebar_role = $isCounsellor ? 'GUIDANCE COUNSELLOR' : (!empty($user_data['user_type']) ? $user_data['user_type'] : (!empty($_SESSION['user_type']) ? $_SESSION['user_type'] : 'User'));
    $has_profilepic = false;
    $profilepic_src = "";
    if (!empty($user_data['profilepic'])) {
        $finfo = finfo_open();
        $mime = $finfo ? @finfo_buffer($finfo, $user_data['profilepic'], FILEINFO_MIME_TYPE) : '';
        if ($mime && strpos($mime, 'image/') === 0) {
            $has_profilepic = true;
            $profilepic_src = 'data: ' . $mime . ';base64,' . base64_encode($user_data['profilepic']);
        }
        if ($finfo) { finfo_close($finfo); }
    }
    $pending_count = 0;
    if ($isManager) {
        $pending_q = mysqli_query($conn, "SELECT COUNT(*) as cnt FROM users WHERE user_status = 'Pending' OR user_type = 'PENDING'");
        $pending_count = $pending_q ? (int)(mysqli_fetch_assoc($pending_q)['cnt'] ?? 0) : 0;
    }
    $manager_name = $sidebar_name;
    $appointmentStatusColumn = $conn->query("SHOW COLUMNS FROM appointments LIKE 'approval_status'");
    if ($appointmentStatusColumn === false) {
        die('Unable to inspect appointment approval status.');
    }
    if ($appointmentStatusColumn->num_rows === 0 && !$conn->query("ALTER TABLE appointments ADD COLUMN approval_status ENUM('Pending', 'Approved', 'Declined') NOT NULL DEFAULT 'Pending'")) {
        die('Unable to initialize appointment approval status.');
    }
    if ($isCounsellor && empty($_SESSION['appointment_approval_csrf'])) {
        $_SESSION['appointment_approval_csrf'] = bin2hex(random_bytes(32));
    }
    if ($isManager) {
        require_once __DIR__ . '/activity-log-schema.php';
        ensureActivityLogsTable($conn);
        if (empty($_SESSION['appointment_delete_csrf'])) {
            $_SESSION['appointment_delete_csrf'] = bin2hex(random_bytes(32));
        }
        if ($_SERVER['REQUEST_METHOD'] === 'POST' && isset($_POST['delete_appointment'])) {
            $token = $_POST['csrf_token'] ?? '';
            $appointmentId = filter_var($_POST['appointment_id'] ?? null, FILTER_VALIDATE_INT);
            if (!is_string($token) || !hash_equals($_SESSION['appointment_delete_csrf'], $token)) {
                http_response_code(403);
                exit('Invalid request token.');
            }
            if ($appointmentId === false || $appointmentId < 1) {
                http_response_code(400);
                exit('Invalid appointment identifier.');
            }
            $deleteStatement = $conn->prepare('DELETE FROM appointments WHERE appointment_id = ?');
            if ($deleteStatement === false) {
                die('Unable to prepare appointment deletion.');
            }
            $deleteStatement->bind_param('i', $appointmentId);
            if (!$deleteStatement->execute()) {
                die('Unable to delete the selected appointment.');
            }
            if ($deleteStatement->affected_rows !== 1) {
                http_response_code(404);
                exit('The selected appointment could not be found.');
            }
            $deleteStatement->close();
            logActivity($conn, $user_id2, $sidebar_name, $sidebar_role, 'Appointment Deleted', 'Deleted appointment #' . $appointmentId . '.');
            $_SESSION['appointment_management_message'] = 'Appointment deleted.';
            header('Location: appointments.php');
            exit();
        }
    }
    if ($_SERVER['REQUEST_METHOD'] === 'POST' && isset($_POST['appointment_decision'])) {
        if (!$isCounsellor) {
            http_response_code(403);
            exit('Only Guidance Counsellors can manage appointment approvals.');
        }
        $token = $_POST['csrf_token'] ?? '';
        $appointmentId = filter_var($_POST['appointment_id'] ?? null, FILTER_VALIDATE_INT);
        $decision = (string) ($_POST['appointment_decision'] ?? '');
        if (!is_string($token) || !hash_equals($_SESSION['appointment_approval_csrf'], $token)) {
            http_response_code(403);
            exit('Invalid request token.');
        }
        if ($appointmentId === false || $appointmentId < 1 || !in_array($decision, ['Approved', 'Declined'], true)) {
            http_response_code(400);
            exit('Invalid appointment decision.');
        }
        $approvalStatement = $conn->prepare("UPDATE appointments SET approval_status = ? WHERE appointment_id = ? AND approval_status = 'Pending'");
        if ($approvalStatement === false) {
            die('Unable to prepare the appointment decision.');
        }
        $approvalStatement->bind_param('si', $decision, $appointmentId);
        if (!$approvalStatement->execute()) {
            die('Unable to update the appointment decision.');
        }
        if ($approvalStatement->affected_rows !== 1) {
            $approvalStatement->close();
            http_response_code(409);
            exit('This appointment is no longer pending approval.');
        }
        $approvalStatement->close();
        require_once __DIR__ . '/activity-log-schema.php';
        logActivity($conn, $user_id2, $sidebar_name, $sidebar_role, 'Appointment ' . $decision, $decision . ' appointment #' . $appointmentId . '.');
        $_SESSION['appointment_management_message'] = 'Appointment ' . strtolower($decision) . '.';
        header('Location: appointments.php');
        exit();
    }
    $appointmentManagementMessage = $_SESSION['appointment_management_message'] ?? '';
    unset($_SESSION['appointment_management_message']);
    ?>
    <!DOCTYPE html>
    <html lang="en">
    <head>
    <meta charset="UTF-8">
    <meta name="viewport" content="width=device-width, initial-scale=1.0">
    <title>Appointments - H.O.P.E.</title>
<link rel="stylesheet" href="../assets/css/appointments.css">
</head>
<body class="dashboard-page">
<?php if (!empty($isTeacher)): ?>
    <aside class="sidebar">
        <div class="sidebar-brand"><a href="teacher-homepage.php" class="brand-link"><img src="../images/hope-logo.png" alt="H.O.P.E. Logo" class="sidebar-logo"></a></div>
        <div class="sidebar-user"><div class="user-avatar-sm"><?php if (!empty($has_profilepic)): ?><img src="<?= htmlspecialchars($profilepic_src, ENT_QUOTES) ?>" alt="<?= htmlspecialchars($sidebar_name) ?>"><?php else: ?><span class="avatar-initials"><?= strtoupper(substr($sidebar_name, 0, 1)) ?></span><?php endif; ?></div><div class="user-details"><h4 class="user-name"><?= htmlspecialchars($sidebar_name) ?></h4><span class="user-role">Teacher</span></div></div>
        <nav class="sidebar-nav"><span class="nav-section-title">MAIN NAVIGATION</span><ul class="nav-list">
            <li><a href="teacher-homepage.php" class="nav-item"><svg class="nav-icon" width="18" height="18" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2" stroke-linecap="round" stroke-linejoin="round"><rect x="3" y="3" width="7" height="7"></rect><rect x="14" y="3" width="7" height="7"></rect><rect x="14" y="14" width="7" height="7"></rect><rect x="3" y="14" width="7" height="7"></rect></svg><span>Home</span></a></li>
            <li><a href="students.php" class="nav-item"><svg class="nav-icon" width="18" height="18" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2" stroke-linecap="round" stroke-linejoin="round"><path d="M22 10v6M2 10l10-5 10 5-10 5z"></path><path d="M6 12v5c3 3 9 3 12 0v-5"></path></svg><span>Students</span></a></li>
            <li><a href="reports.php" class="nav-item"><svg class="nav-icon" width="18" height="18" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2" stroke-linecap="round" stroke-linejoin="round"><line x1="18" y1="20" x2="18" y2="10"></line><line x1="12" y1="20" x2="12" y2="4"></line><line x1="6" y1="20" x2="6" y2="14"></line></svg><span>Reports</span></a></li>
            <li><a href="appointments.php" class="nav-item active"><svg class="nav-icon" width="18" height="18" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2" stroke-linecap="round" stroke-linejoin="round"><rect x="3" y="4" width="18" height="18" rx="2" ry="2"></rect><line x1="16" y1="2" x2="16" y2="6"></line><line x1="8" y1="2" x2="8" y2="6"></line><line x1="3" y1="10" x2="21" y2="10"></line></svg><span>Appointments</span></a></li>
        </ul><span class="nav-section-title">ACCOUNT</span><ul class="nav-list">
            <li><a href="user-update.php?user_id=<?= (int)$user_id2 ?>" class="nav-item"><svg class="nav-icon" width="18" height="18" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2" stroke-linecap="round" stroke-linejoin="round"><path d="M11 4H4a2 2 0 0 0-2 2v14a2 2 0 0 0 2 2h14a2 2 0 0 0 2-2v-7"></path><path d="M18.5 2.5a2.121 2.121 0 0 1 3 3L12 15l-4 1 1-4 9.5-9.5z"></path></svg><span>Edit Profile</span></a></li>
            <li><a href="mental-health-logout.php" class="nav-item nav-logout"><svg class="nav-icon" width="18" height="18" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2" stroke-linecap="round" stroke-linejoin="round"><path d="M9 21H5a2 2 0 0 1-2-2V5a2 2 0 0 1 2-2h4"></path><polyline points="16 17 21 12 16 7"></polyline><line x1="21" y1="12" x2="9" y2="12"></line></svg><span>Log Out</span></a></li>
        </ul></nav>
    </aside>
<?php elseif (!empty($isCounsellor)): ?>
    <aside class="sidebar">
        <div class="sidebar-brand"><a href="guidance-counsellor-homepage.php" class="brand-link"><img src="../images/hope-logo.png" alt="H.O.P.E. Logo" class="sidebar-logo"></a></div>
        <div class="sidebar-user"><div class="user-avatar-sm"><?php if (!empty($has_profilepic)): ?><img src="<?= htmlspecialchars($profilepic_src, ENT_QUOTES) ?>" alt="<?= htmlspecialchars($sidebar_name) ?>"><?php else: ?><span class="avatar-initials"><?= strtoupper(substr($sidebar_name, 0, 1)) ?></span><?php endif; ?></div><div class="user-details"><h4 class="user-name"><?= htmlspecialchars($sidebar_name) ?></h4><span class="user-role">GUIDANCE COUNSELLOR</span></div></div>
        <nav class="sidebar-nav"><span class="nav-section-title">MAIN NAVIGATION</span><ul class="nav-list">
            <li><a href="guidance-counsellor-homepage.php" class="nav-item"><svg class="nav-icon" width="18" height="18" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2" stroke-linecap="round" stroke-linejoin="round"><rect x="3" y="3" width="7" height="7"></rect><rect x="14" y="3" width="7" height="7"></rect><rect x="14" y="14" width="7" height="7"></rect><rect x="3" y="14" width="7" height="7"></rect></svg><span>Home</span></a></li>
            <li><a href="students.php" class="nav-item"><svg class="nav-icon" width="18" height="18" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2" stroke-linecap="round" stroke-linejoin="round"><path d="M22 10v6M2 10l10-5 10 5-10 5z"></path><path d="M6 12v5c3 3 9 3 12 0v-5"></path></svg><span>Students</span></a></li>
            <li><a href="reports.php" class="nav-item"><svg class="nav-icon" width="18" height="18" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2" stroke-linecap="round" stroke-linejoin="round"><line x1="18" y1="20" x2="18" y2="10"></line><line x1="12" y1="20" x2="12" y2="4"></line><line x1="6" y1="20" x2="6" y2="14"></line></svg><span>Reports</span></a></li>
            <li><a href="appointments.php" class="nav-item active"><svg class="nav-icon" width="18" height="18" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2" stroke-linecap="round" stroke-linejoin="round"><rect x="3" y="4" width="18" height="18" rx="2" ry="2"></rect><line x1="16" y1="2" x2="16" y2="6"></line><line x1="8" y1="2" x2="8" y2="6"></line><line x1="3" y1="10" x2="21" y2="10"></line></svg><span>Appointments</span></a></li>
        </ul><span class="nav-section-title">ACCOUNT</span><ul class="nav-list">
            <li><a href="user-update.php?user_id=<?= (int)$user_id2 ?>" class="nav-item"><svg class="nav-icon" width="18" height="18" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2" stroke-linecap="round" stroke-linejoin="round"><path d="M11 4H4a2 2 0 0 0-2 2v14a2 2 0 0 0 2 2h14a2 2 0 0 0 2-2v-7"></path><path d="M18.5 2.5a2.121 2.121 0 0 1 3 3L12 15l-4 1 1-4 9.5-9.5z"></path></svg><span>Edit Profile</span></a></li>
            <li><a href="mental-health-logout.php" class="nav-item nav-logout"><svg class="nav-icon" width="18" height="18" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2" stroke-linecap="round" stroke-linejoin="round"><path d="M9 21H5a2 2 0 0 1-2-2V5a2 2 0 0 1 2-2h4"></path><polyline points="16 17 21 12 16 7"></polyline><line x1="21" y1="12" x2="9" y2="12"></line></svg><span>Log Out</span></a></li>
        </ul></nav>
    </aside>
<?php else: ?>
    <aside class="sidebar">
        <div class="sidebar-brand">
            <a href="<?= htmlspecialchars($portalHomePage, ENT_QUOTES) ?>" class="brand-link">
                <img src="../images/hope-logo.png" alt="H.O.P.E. Logo" class="sidebar-logo">
            </a>
        </div>

        <div class="sidebar-user">
            <div class="user-avatar-sm">
                <?php if (!empty($has_profilepic)): ?>
                    <img src="<?= $profilepic_src ?>" alt="<?= htmlspecialchars($manager_name) ?>">
                <?php else: ?>
                    <span class="avatar-initials"><?= strtoupper(substr($manager_name, 0, 1)) ?></span>
                <?php endif; ?>
            </div>
            <div class="user-details">
                <h4 class="user-name"><?= htmlspecialchars($manager_name) ?></h4>
                <span class="user-role"><?= htmlspecialchars($sidebar_role) ?></span>
            </div>
        </div>

        <nav class="sidebar-nav">
            <span class="nav-section-title">MAIN NAVIGATION</span>
            <ul class="nav-list">
                <li>
                    <a href="<?= htmlspecialchars($portalHomePage, ENT_QUOTES) ?>" class="nav-item">
                        <svg class="nav-icon" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2" stroke-linecap="round" stroke-linejoin="round">
                            <rect x="3" y="3" width="7" height="7"></rect>
                            <rect x="14" y="3" width="7" height="7"></rect>
                            <rect x="14" y="14" width="7" height="7"></rect>
                            <rect x="3" y="14" width="7" height="7"></rect>
                        </svg>
                        <span>Dashboard</span>
                    </a>
                </li>
                <li>
                    <a href="users.php" class="nav-item">
                        <svg class="nav-icon" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2" stroke-linecap="round" stroke-linejoin="round">
                            <path d="M17 21v-2a4 4 0 0 0-4-4H5a4 4 0 0 0-4 4v2"></path>
                            <circle cx="9" cy="7" r="4"></circle>
                            <path d="M23 21v-2a4 4 0 0 0-3-3.87"></path>
                            <path d="M16 3.13a4 4 0 0 1 0 7.75"></path>
                        </svg>
                        <span>Users</span>
                        <?php if (!empty($pending_count)): ?>
                            <span class="nav-counter"><?= $pending_count ?></span>
                        <?php endif; ?>
                    </a>
                </li>
                <li><a href="appointments.php" class="nav-item active" aria-current="page"><span class="nav-icon">▣</span><span>Appointments</span></a></li>
                <li><a href="reports.php" class="nav-item"><span class="nav-icon">▤</span><span>Assessment Records</span></a></li>
                <li><a href="activity-logs.php" class="nav-item"><span class="nav-icon">◷</span><span>Activity Logs</span></a></li>
            </ul>

            <span class="nav-section-title">ACCOUNT</span>
            <ul class="nav-list">
                <li>
                    <a href="user-update.php?user_id=<?= $user_id2 ?>" class="nav-item">
                        <svg class="nav-icon" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2" stroke-linecap="round" stroke-linejoin="round">
                            <path d="M11 4H4a2 2 0 0 0-2 2v14a2 2 0 0 0 2 2h14a2 2 0 0 0 2-2v-7"></path>
                            <path d="M18.5 2.5a2.121 2.121 0 0 1 3 3L12 15l-4 1 1-4 9.5-9.5z"></path>
                        </svg>
                        <span>Edit Profile</span>
                    </a>
                </li>
                <li>
                    <a href="mental-health-logout.php" class="nav-item nav-logout">
                        <svg class="nav-icon" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2" stroke-linecap="round" stroke-linejoin="round">
                            <path d="M9 21H5a2 2 0 0 1-2-2V5a2 2 0 0 1 2-2h4"></path>
                            <polyline points="16 17 21 12 16 7"></polyline>
                            <line x1="21" y1="12" x2="9" y2="12"></line>
                        </svg>
                        <span>Log Out</span>
                    </a>
                </li>
            </ul>
        </nav>
    </aside>
<?php endif; ?>
    <main class="main-content">
        <button type="button" class="sidebar-toggle dashboard-sidebar-toggle" data-sidebar-toggle aria-label="Toggle sidebar" title="Toggle sidebar" aria-expanded="true">☰</button>
        <header class="dashboard-header">
            <div class="header-titles">
                <span class="header-badge">APPOINTMENTS</span>
                <h1 class="header-title">Appointments</h1>
                <p class="header-subtitle">Review scheduled appointments and connect with students.</p>
            </div>
        </header>
        <?php if ($appointmentManagementMessage !== ''): ?>
            <p class="appointment-management-message" role="status"><?= htmlspecialchars($appointmentManagementMessage, ENT_QUOTES, 'UTF-8') ?></p>
        <?php endif; ?>
        <section class="page-section">
            <div class="search-card searchcontainer">
    <div class="searchbar">
        <form method="get" action="appointments.php">
    <input type="text" name="search1" class="search1" value="<?= htmlspecialchars((string) ($_GET['search1'] ?? ''), ENT_QUOTES, 'UTF-8') ?>" placeholder="Search" aria-label="Search appointments by student name">
    <button type="submit" class="submit1">Search</button>
</form>
</div>
<br>
<br>
<div class="appointmentcontainer">
<?php
$limit = 9;
$page = isset($_GET['page']) ? (int)$_GET['page'] : 1;
if ($page < 1) {
    $page = 1;
}

$startingrecord = ($page - 1) * $limit;
    if(isset($_GET['search1']) && trim((string) $_GET['search1']) !== ''){
    $search1 = trim((string) $_GET['search1']);
    $searchTerm = '%' . $search1 . '%';
    $searchappointments = $conn->prepare("SELECT * FROM appointments INNER JOIN users ON users.user_id = appointments.user_id WHERE users.name LIKE ? ORDER BY appointments.appointmentdate ASC LIMIT ? OFFSET ?");
    if ($searchappointments === false) {
        die('Unable to prepare appointment search.');
    }
    $searchappointments->bind_param('sii', $searchTerm, $limit, $startingrecord);
    if (!$searchappointments->execute()) {
        die('Unable to search appointments.');
    }
    $appointments = $searchappointments->get_result();
    $searchappointments->close();
    while($row = mysqli_fetch_assoc($appointments)){
        $mime = finfo_buffer(finfo_open(), $row['profilepic'], FILEINFO_MIME_TYPE);
        ?>
    <div class="appointmentprofile">
        <td><?php echo '<img width="200px" height="200px" class="profilepic3" src="data: '.$mime.';base64,'.base64_encode($row['profilepic']).'">';?></td>
        <div class="infocontainer2">
      <p class="p">Name: <?= htmlspecialchars((string) $row['name'], ENT_QUOTES, 'UTF-8') ?></p>
      <p class="p">Age: <?= htmlspecialchars((string) $row['age'], ENT_QUOTES, 'UTF-8') ?></p>
      <p class="p">Sex: <?= htmlspecialchars((string) $row['sex'], ENT_QUOTES, 'UTF-8') ?></p>
      <p class="p">Concern: <?= htmlspecialchars((string) $row['concern'], ENT_QUOTES, 'UTF-8') ?></p>
      <div class="reportcontainer3">
      <p class="p2">Reason: <?= htmlspecialchars((string) $row['reason'], ENT_QUOTES, 'UTF-8') ?></p>
    </div>
      <p class="p">Appointment Date: <?= htmlspecialchars((string) $row['appointmentdate'], ENT_QUOTES, 'UTF-8') ?></p>
      <p class="p">Approval Status: <?= htmlspecialchars($row['approval_status'], ENT_QUOTES, 'UTF-8') ?></p>
      <p class="p">Date Created: <?= htmlspecialchars((string) $row['date_created'], ENT_QUOTES, 'UTF-8') ?></p>
    </div>
      <?php if ($isManager): ?><form method="post" class="appointment-delete-form" onsubmit="return confirm('Delete this appointment?');"><input type="hidden" name="csrf_token" value="<?= htmlspecialchars($_SESSION['appointment_delete_csrf'], ENT_QUOTES, 'UTF-8') ?>"><input type="hidden" name="appointment_id" value="<?= (int) $row['appointment_id'] ?>"><button type="submit" name="delete_appointment" class="appointment-delete-button">Delete Appointment</button></form><?php elseif ($isCounsellor): ?><?php if ($row['approval_status'] === 'Pending'): ?><form method="post" class="appointment-approval-form"><input type="hidden" name="csrf_token" value="<?= htmlspecialchars($_SESSION['appointment_approval_csrf'], ENT_QUOTES, 'UTF-8') ?>"><input type="hidden" name="appointment_id" value="<?= (int) $row['appointment_id'] ?>"><button type="submit" name="appointment_decision" value="Approved" class="appointment-approve-button">Approve</button><button type="submit" name="appointment_decision" value="Declined" class="appointment-decline-button">Decline</button></form><?php endif; ?><a class="chatreport" href="#" data-open-chat data-chat-contact-id="<?= (int) $row['user_id'] ?>">Chat</a><?php elseif ($isTeacher): ?><a class="chatreport" href="#" data-open-chat data-chat-contact-id="<?= (int) $row['user_id'] ?>">Chat</a><?php else: ?><a class="chatreport" name="edit" href="report-chat.php?user_id=<?= (int)$row['user_id'] ?>">Chat</a><?php endif; ?>
        <div class="pages">
        <?php $countStatement = $conn->prepare('SELECT COUNT(*) AS total FROM appointments INNER JOIN users ON users.user_id = appointments.user_id WHERE users.name LIKE ?');
              if ($countStatement === false) { die('Unable to prepare appointment count.'); }
              $countStatement->bind_param('s', $searchTerm);
              if (!$countStatement->execute()) { die('Unable to count matching appointments.'); }
              $count_result = $countStatement->get_result();
              $count_row = $count_result->fetch_assoc();
              $total = (int) $count_row['total'];
              $countStatement->close();
              $total_pages = ceil($total / $limit);
              for($i = 1; $i <= $total_pages; $i++) {
        ?>
        <a id="pages2" href="?page=<?php echo $i; ?>&amp;search1=<?= urlencode($search1) ?>"><?php echo $i ?></a>
        <?php } ?>
              </div>
    </div>
        <?php } }
        else if(empty($_GET['search1'])){
           $defaultappointments = $conn->prepare("SELECT * FROM appointments INNER JOIN users ON users.user_id = appointments.user_id ORDER BY appointments.appointmentdate ASC LIMIT ? OFFSET ?");
           if ($defaultappointments === false) { die('Unable to prepare the appointment list.'); }
           $defaultappointments->bind_param('ii', $limit, $startingrecord);
           if (!$defaultappointments->execute()) { die('Unable to load appointments.'); }
           $appointments2 = $defaultappointments->get_result();
           $defaultappointments->close();
           while($row = mysqli_fetch_assoc($appointments2)){
            $mime = finfo_buffer(finfo_open(), $row['profilepic'], FILEINFO_MIME_TYPE);
            ?>
            <div class="appointmentprofile">
        <td><?php echo '<img width="200px" height="200px" class="profilepic3" src="data: '.$mime.';base64,'.base64_encode($row['profilepic']).'">';?></td>
        <div class="infocontainer2">
        <p class="p">Name: <?= htmlspecialchars((string) $row['name'], ENT_QUOTES, 'UTF-8') ?></p>
      <p class="p">Age: <?= htmlspecialchars((string) $row['age'], ENT_QUOTES, 'UTF-8') ?></p>
      <p class="p">Sex: <?= htmlspecialchars((string) $row['sex'], ENT_QUOTES, 'UTF-8') ?></p>
      <p class="p">Concern: <?= htmlspecialchars((string) $row['concern'], ENT_QUOTES, 'UTF-8') ?></p>
      <div class="reportcontainer3">
      <p class="p2">Reason: <?= htmlspecialchars((string) $row['reason'], ENT_QUOTES, 'UTF-8') ?></p>
    </div>
      <p class="p">Appointment Date: <?= htmlspecialchars((string) $row['appointmentdate'], ENT_QUOTES, 'UTF-8') ?></p>
      <p class="p">Approval Status: <?= htmlspecialchars($row['approval_status'], ENT_QUOTES, 'UTF-8') ?></p>
      <p class="p">Date Created: <?= htmlspecialchars((string) $row['date_created'], ENT_QUOTES, 'UTF-8') ?></p>
           </div>
           <?php if ($isManager): ?><form method="post" class="appointment-delete-form" onsubmit="return confirm('Delete this appointment?');"><input type="hidden" name="csrf_token" value="<?= htmlspecialchars($_SESSION['appointment_delete_csrf'], ENT_QUOTES, 'UTF-8') ?>"><input type="hidden" name="appointment_id" value="<?= (int) $row['appointment_id'] ?>"><button type="submit" name="delete_appointment" class="appointment-delete-button">Delete Appointment</button></form><?php elseif ($isCounsellor): ?><?php if ($row['approval_status'] === 'Pending'): ?><form method="post" class="appointment-approval-form"><input type="hidden" name="csrf_token" value="<?= htmlspecialchars($_SESSION['appointment_approval_csrf'], ENT_QUOTES, 'UTF-8') ?>"><input type="hidden" name="appointment_id" value="<?= (int) $row['appointment_id'] ?>"><button type="submit" name="appointment_decision" value="Approved" class="appointment-approve-button">Approve</button><button type="submit" name="appointment_decision" value="Declined" class="appointment-decline-button">Decline</button></form><?php endif; ?><a class="chatreport" href="#" data-open-chat data-chat-contact-id="<?= (int) $row['user_id'] ?>">Chat</a><?php elseif ($isTeacher): ?><a class="chatreport" href="#" data-open-chat data-chat-contact-id="<?= (int) $row['user_id'] ?>">Chat</a><?php else: ?><a class="chatreport" name="edit" href="report-chat.php?user_id=<?= (int)$row['user_id'] ?>">Chat</a><?php endif; ?>
        <div class="pages">
        <?php $count_result = $conn->query("SELECT COUNT(*) AS total FROM appointments");
              if ($count_result === false) { die('Unable to count appointments.'); }
              $count_row = $count_result->fetch_assoc();
              $total = $count_row['total'];
              $total_pages = ceil($total / $limit);
              for($i = 1; $i <= $total_pages; $i++) {
        ?>
        <a id="pages2" href="?page=<?php echo $i; ?>"><?php echo $i ?></a>
        <?php } ?>
              </div>
        <?php } } ?>
            </div>
        </section>
    </main>
    <script src="../assets/js/animations.js" defer></script>
    <script src="../assets/js/sidebar.js" defer></script>
    <script src="../assets/js/live-record-search.js" defer></script>
    <?php require_once __DIR__ . '/chat-widget.php'; renderFloatingChatWidget($conn); ?>
</body>
    </html>
