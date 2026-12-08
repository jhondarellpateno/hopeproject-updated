<?php
include 'mental-health-db.php';
session_start();

$roleKey = strtolower(str_replace([' ', '-', '_'], '', (string) ($_SESSION['user_type'] ?? '')));
if (!isset($_SESSION['user_id']) || !in_array($roleKey, ['manager', 'admin'], true)) {
    header('Location: manager-homepage.php');
    exit();
}

$userId = (int) $_SESSION['user_id'];
$profileStatement = $conn->prepare("SELECT name, email, age, sex, address, profilepic, user_status, user_type FROM users WHERE user_id = ? LIMIT 1");
if ($profileStatement === false) {
    die('Unable to verify your account.');
}
$profileStatement->bind_param('i', $userId);
if (!$profileStatement->execute()) {
    die('Unable to verify your account.');
}
$profile = $profileStatement->get_result()->fetch_assoc();
$profileStatement->close();
if (!$profile || $profile['user_status'] !== 'Approved' || !in_array(strtolower(str_replace([' ', '-', '_'], '', (string) $profile['user_type'])), ['manager', 'admin'], true)) {
    session_unset();
    session_destroy();
    header('Location: mental-health-login.php');
    exit();
}

$pending_q = mysqli_query($conn, "SELECT COUNT(*) as cnt FROM users WHERE user_status = 'Pending' OR user_type = 'PENDING'");
$pending_count = $pending_q ? (int) (mysqli_fetch_assoc($pending_q)['cnt'] ?? 0) : 0;

require_once __DIR__ . '/activity-log-schema.php';
ensureActivityLogsTable($conn);

$search = trim((string) ($_GET['q'] ?? ''));
$actionFilter = trim((string) ($_GET['action'] ?? ''));
$where = [];
if ($search !== '') {
    $safeSearch = mysqli_real_escape_string($conn, $search);
    $where[] = "(user_name LIKE '%$safeSearch%' OR role LIKE '%$safeSearch%' OR action LIKE '%$safeSearch%' OR details LIKE '%$safeSearch%')";
}
if ($actionFilter !== '') {
    $safeAction = mysqli_real_escape_string($conn, $actionFilter);
    $where[] = "action = '$safeAction'";
}
$whereSql = $where ? 'WHERE ' . implode(' AND ', $where) : '';
$logsResult = $conn->query("SELECT log_id, user_id, user_name, role, action, details, created_at
    FROM activity_logs $whereSql ORDER BY created_at DESC, log_id DESC LIMIT 100");
if ($logsResult === false) {
    die('Unable to load activity logs.');
}

$escape = static function ($value) {
    return htmlspecialchars((string) $value, ENT_QUOTES, 'UTF-8');
};
$managerName = (string) $profile['name'];
$sidebarRole = (string) ($_SESSION['user_type'] ?? 'Manager');
$profilePictureSource = '';
if (!empty($profile['profilepic'])) {
    $finfo = finfo_open();
    $mime = $finfo ? @finfo_buffer($finfo, $profile['profilepic'], FILEINFO_MIME_TYPE) : false;
    if ($mime && strpos($mime, 'image/') === 0) {
        $profilePictureSource = 'data: ' . $mime . ';base64,' . base64_encode($profile['profilepic']);
    }
}
$activityActions = ['Login', 'Account Created', 'Profile Updated', 'Role Updated', 'User Status Updated', 'User Deleted', 'Maintenance Mode', 'Assessment Submitted', 'High-Risk Assessment', 'Appointment Requested', 'Appointment Approved', 'Appointment Declined', 'Appointment Deleted', 'Counsellor Follow-Up', 'Appointment Scheduled'];
?>
<!DOCTYPE html>
<html lang="en">
<head>
    <meta charset="UTF-8">
    <meta name="viewport" content="width=device-width, initial-scale=1.0">
    <title>Activity Logs - H.O.P.E.</title>
    <link rel="stylesheet" href="../assets/css/activity-logs.css">
</head>
<body class="dashboard-page activity-logs-page">
    <aside class="sidebar">
        <div class="sidebar-brand"><a href="manager-homepage.php" class="brand-link"><img src="../images/hope-logo.png" alt="H.O.P.E. Logo" class="sidebar-logo"></a></div>
        <div class="sidebar-user">
            <div class="user-avatar-sm">
                <?php if ($profilePictureSource !== ''): ?>
                    <img src="<?= $escape($profilePictureSource) ?>" alt="<?= $escape($managerName) ?> profile photo">
                <?php else: ?>
                    <span class="avatar-initials"><?= $escape(strtoupper(substr($managerName, 0, 1))) ?></span>
                <?php endif; ?>
            </div>
            <div class="user-details">
                <h4 class="user-name"><?= $escape($managerName) ?></h4>
                <span class="user-role"><?= $escape($sidebarRole) ?></span>
            </div>
        </div>
        <nav class="sidebar-nav">
            <span class="nav-section-title">MAIN NAVIGATION</span>
            <ul class="nav-list">
                <li>
                    <a href="manager-homepage.php" class="nav-item">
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
                <li><a href="appointments.php" class="nav-item"><span class="nav-icon">▣</span><span>Appointments</span></a></li>
                <li><a href="reports.php" class="nav-item"><span class="nav-icon">▤</span><span>Assessment Records</span></a></li>
                <li><a href="activity-logs.php" class="nav-item active" aria-current="page"><span class="nav-icon">◷</span><span>Activity Logs</span></a></li>
            </ul>
            <span class="nav-section-title">ACCOUNT</span>
            <ul class="nav-list">
                <li>
                    <a href="user-update.php?user_id=<?= $userId ?>" class="nav-item">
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
    <main class="main-content">
        <button type="button" class="sidebar-toggle dashboard-sidebar-toggle" data-sidebar-toggle aria-label="Toggle sidebar" title="Toggle sidebar" aria-expanded="true">☰</button>
        <header class="dashboard-header">
            <div><span class="header-badge">SYSTEM HISTORY</span><h1>Activity Logs</h1><p>Search recent account, assessment, and appointment actions.</p></div>
        </header>
        <section class="logs-card">
            <form class="logs-filters" method="get" action="activity-logs.php">
                <label for="activity-search">Search activity</label>
                <input id="activity-search" type="search" name="q" value="<?= $escape($search) ?>" placeholder="Name, role, action, or details">
                <label for="activity-action">Action</label>
                <select id="activity-action" name="action">
                    <option value="">All actions</option>
                    <?php foreach ($activityActions as $action): ?>
                        <option value="<?= $escape($action) ?>" <?= $actionFilter === $action ? 'selected' : '' ?>><?= $escape($action) ?></option>
                    <?php endforeach; ?>
                </select>
                <button type="submit">Search</button>
            </form>
            <div class="logs-table-wrap">
                <table class="logs-table">
                    <thead><tr><th>Time</th><th>User</th><th>Role</th><th>Action</th><th>Details</th></tr></thead>
                    <tbody>
                    <?php if ($logsResult->num_rows === 0): ?>
                        <tr><td colspan="5" class="logs-empty">No activity matched your search.</td></tr>
                    <?php else: ?>
                        <?php while ($log = $logsResult->fetch_assoc()): ?>
                            <tr>
                                <td><?= $escape($log['created_at']) ?></td>
                                <td><?= $escape($log['user_name']) ?><?= $log['user_id'] ? ' (#' . (int) $log['user_id'] . ')' : '' ?></td>
                                <td><?= $escape($log['role']) ?></td>
                                <td><span class="action-pill"><?= $escape($log['action']) ?></span></td>
                                <td><?= $escape($log['details']) ?></td>
                            </tr>
                        <?php endwhile; ?>
                    <?php endif; ?>
                    </tbody>
                </table>
            </div>
            <p class="logs-note">Showing up to 100 recent events.</p>
        </section>
    </main>
    <script src="../assets/js/sidebar.js" defer></script>
</body>
</html>
