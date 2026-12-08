<?php
include "mental-health-db.php";
session_start();
$portalRoleKey = strtolower(str_replace([' ', '-', '_'], '', (string)($_SESSION['user_type'] ?? '')));
$portalHomePage = [
    'teacher' => 'teacher-homepage.php',
    'student' => 'student-homepage.php',
    'superadmin' => 'super-admin-dashboard.php',
    'manager' => 'manager-homepage.php',
    'admin' => 'manager-homepage.php',
    'guidancecounsellor' => 'guidance-counsellor-homepage.php',
    'guidancecounselor' => 'guidance-counsellor-homepage.php'
][$portalRoleKey] ?? '../index.php';
if (!isset($_SESSION['user_id'])) {
    header("Location: ../index.php");
    exit();
}
if (!in_array($portalRoleKey, ['manager', 'admin', 'superadmin'], true)) {
    header("Location: " . $portalHomePage);
    exit();
}

$user_id2 = (int) $_SESSION['user_id'];
$isManagerView = in_array($portalRoleKey, ['manager', 'admin'], true);
$userDeleteCsrfToken = $_SESSION['user_delete_csrf_token'] ?? '';
if ($userDeleteCsrfToken === '') {
    $userDeleteCsrfToken = bin2hex(random_bytes(32));
    $_SESSION['user_delete_csrf_token'] = $userDeleteCsrfToken;
}

$addUserError = '';
$addUserValues = [
    'name' => '',
    'email' => '',
    'age' => '',
    'sex' => '',
    'address' => '',
    'contactno' => '',
    'date_of_birth' => '',
    'user_type' => '',
];

if ($_SERVER['REQUEST_METHOD'] === 'POST' && isset($_POST['create_user'])) {
    $submittedToken = $_POST['csrf_token'] ?? '';
    if (!is_string($submittedToken) || !hash_equals($userDeleteCsrfToken, $submittedToken)) {
        http_response_code(403);
        exit('Invalid request token.');
    }

    foreach ($addUserValues as $field => $value) {
        $postedValue = $_POST[$field] ?? '';
        $addUserValues[$field] = is_string($postedValue) ? trim($postedValue) : '';
    }
    $name = $addUserValues['name'];
    $email = $addUserValues['email'];
    $password = $_POST['password'] ?? '';
    $password = is_string($password) ? $password : '';
    $age = filter_var($addUserValues['age'], FILTER_VALIDATE_INT);
    $sex = $addUserValues['sex'];
    $address = $addUserValues['address'];
    $contactNo = $addUserValues['contactno'];
    $dateOfBirthInput = $addUserValues['date_of_birth'];
    $userType = $addUserValues['user_type'];
    $birthDate = DateTime::createFromFormat('!Y-m-d', $dateOfBirthInput);
    $dateErrors = DateTime::getLastErrors();
    $validBirthDate = $birthDate
        && ($dateErrors === false || $dateErrors['warning_count'] === 0 && $dateErrors['error_count'] === 0)
        && $birthDate->format('Y-m-d') === $dateOfBirthInput;

    if ($name === '' || $email === '' || $password === '' || $age === false || $sex === '' || $address === '' || $contactNo === '' || !$validBirthDate) {
        $addUserError = 'Complete all fields with valid information.';
    } elseif (!filter_var($email, FILTER_VALIDATE_EMAIL)) {
        $addUserError = 'Enter a valid email address.';
    } elseif ($age < 1 || $age > 120) {
        $addUserError = 'Enter an age from 1 to 120.';
    } elseif (!in_array($sex, ['Male', 'Female', 'Other'], true)) {
        $addUserError = 'Choose a valid sex.';
    } elseif (!in_array($userType, ['Guidancecounsellor', 'Teacher'], true)) {
        $addUserError = 'Choose Guidance counsellor or Teacher as the role.';
    }

    if ($addUserError === '') {
        $emailCheck = $conn->prepare('SELECT user_id FROM users WHERE email = ? LIMIT 1');
        if ($emailCheck === false) {
            die('Unable to check the email address.');
        }
        $emailCheck->bind_param('s', $email);
        if (!$emailCheck->execute()) {
            die('Unable to check the email address.');
        }
        $emailCheck->store_result();
        if ($emailCheck->num_rows > 0) {
            $addUserError = 'An account already uses this email address.';
        }
        $emailCheck->close();
    }

    if ($addUserError === '') {
        $hashedPassword = password_hash($password, PASSWORD_DEFAULT);
        $userStatus = 'Approved';
        $emptyProfilePicture = '';
        $dateOfBirth = $birthDate->format('Y-m-d');
        $createStatement = $conn->prepare('INSERT INTO users (name, email, password, age, sex, address, date_of_birth, contactno, user_type, user_status, profilepic) VALUES (?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?)');
        if ($createStatement === false) {
            die('Unable to prepare the new user account.');
        }
        $createStatement->bind_param('sssisssssss', $name, $email, $hashedPassword, $age, $sex, $address, $dateOfBirth, $contactNo, $userType, $userStatus, $emptyProfilePicture);
        if ($createStatement->execute()) {
            require_once __DIR__ . '/activity-log-schema.php';
            logActivity(
                $conn,
                (int) $user_id2,
                (string) ($_SESSION['name'] ?? 'Manager'),
                (string) ($_SESSION['user_type'] ?? 'Manager'),
                'Account Created',
                'Created user account #' . (int) $createStatement->insert_id . ' with role ' . $userType . '.'
            );
            $createStatement->close();
            header('Location: users.php?created=1');
            exit();
        }
        $createStatement->close();
        $addUserError = 'Unable to add this user. Please check the details and try again.';
    }
}

if ($_SERVER['REQUEST_METHOD'] === 'POST' && isset($_POST['delete_user_id'])) {
    $submittedToken = $_POST['csrf_token'] ?? '';
    if (!is_string($submittedToken) || !hash_equals($userDeleteCsrfToken, $submittedToken)) {
        http_response_code(403);
        exit('Invalid request token.');
    }

    $deleteUserId = (int) $_POST['delete_user_id'];
    if ($deleteUserId < 1) {
        http_response_code(400);
        exit('Invalid user identifier.');
    }

    $targetUserQuery = $conn->prepare('SELECT user_type FROM users WHERE user_id = ? LIMIT 1');
    if ($targetUserQuery === false) {
        die('Unable to verify the selected account.');
    }
    $targetUserQuery->bind_param('i', $deleteUserId);
    if (!$targetUserQuery->execute()) {
        die('Unable to verify the selected account.');
    }
    $deleteTarget = $targetUserQuery->get_result()->fetch_assoc();
    $targetUserQuery->close();
    if (!$deleteTarget) {
        http_response_code(404);
        exit('The selected user could not be found.');
    }
    $deleteTargetRole = strtolower(str_replace([' ', '-', '_'], '', (string) $deleteTarget['user_type']));
    if ($deleteUserId === (int) $user_id2 || in_array($deleteTargetRole, ['manager', 'superadmin'], true)) {
        http_response_code(403);
        exit('This account cannot be deleted.');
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
    require_once __DIR__ . '/activity-log-schema.php';
    logActivity(
        $conn,
        (int) $user_id2,
        (string) ($_SESSION['name'] ?? 'Manager'),
        (string) ($_SESSION['user_type'] ?? 'Manager'),
        'Account Deleted',
        'Deleted user account #' . $deleteUserId . '.'
    );
    $deleteStatement->close();
    header('Location: users.php');
    exit();
}

$profile = "SELECT name, email, profilepic FROM users WHERE user_id='$user_id2'";
$profile2 = mysqli_query($conn, $profile);
$user_data = ($profile2 && mysqli_num_rows($profile2) > 0) ? mysqli_fetch_assoc($profile2) : [];

$manager_name = !empty($user_data['name']) ? $user_data['name'] : (!empty($_SESSION['name']) ? $_SESSION['name'] : 'Manager');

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

$pending_q = mysqli_query($conn, "SELECT COUNT(*) as cnt FROM users WHERE user_status = 'Pending' OR user_type = 'PENDING'");
$pending_count = $pending_q ? mysqli_fetch_assoc($pending_q)['cnt'] : 0;
$addUserNotice = isset($_GET['created']) ? 'User added successfully.' : '';
$roleFilterOptions = [
    'manager' => 'Manager',
    'guidancecounsellor' => 'Guidance Counsellor',
    'teacher' => 'Teacher',
    'student' => 'Student'
];
$requestedRole = strtolower(str_replace([' ', '-', '_'], '', (string) ($_GET['role'] ?? '')));
$roleFilterKey = isset($roleFilterOptions[$requestedRole]) ? $requestedRole : '';
?>
<!DOCTYPE html>
<html lang="en">
<head>
    <meta charset="UTF-8">
    <meta name="viewport" content="width=device-width, initial-scale=1.0">
    <title>Users - H.O.P.E.</title>
<link rel="stylesheet" href="../assets/css/users.css">
</head>
<body class="dashboard-page">
    
    <?php
$manager_name = $manager_name ?? (string)($_SESSION['name'] ?? 'User');
$has_profilepic = $has_profilepic ?? false;
$profilepic_src = $profilepic_src ?? '';
$pending_count = $pending_count ?? 0;
$user_id2 = $user_id2 ?? ($_SESSION['user_id'] ?? 0);
$sidebar_role = (string)($_SESSION['user_type'] ?? 'User');
?><aside class="sidebar">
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
                    <a href="users.php" class="nav-item active">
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
                <li>
                    <a href="appointments.php" class="nav-item"><span class="nav-icon">▣</span><span>Appointments</span></a>
                </li>
                <li>
                    <a href="reports.php" class="nav-item"><span class="nav-icon">▤</span><span>Assessment Records</span></a>
                </li>
                <li>
                    <a href="activity-logs.php" class="nav-item"><span class="nav-icon">◷</span><span>Activity Logs</span></a>
                </li>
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

    
    <main class="main-content">
        <button type="button" class="sidebar-toggle dashboard-sidebar-toggle" data-sidebar-toggle aria-label="Toggle sidebar" title="Toggle sidebar" aria-expanded="true">☰</button>
        
        <header class="dashboard-header">
            <div class="header-titles">
                <span class="header-badge">MANAGEMENT</span>
                <h1 class="header-title">Users</h1>
                <p class="header-subtitle">Review and manage all registered accounts on the platform.</p>
            </div>
            <div class="header-actions">
                <?php if ($pending_count > 0): ?>
                <div class="status-indicator status-warning">
                    <span class="status-dot dot-amber"></span>
                    <span><?= $pending_count ?> Pending</span>
                </div>
                <?php else: ?>
                <div class="status-indicator">
                    <span class="status-dot"></span>
                    <span>All Active</span>
                </div>
                <?php endif; ?>
                <button type="button" class="btn-primary add-user-open-button" id="open-add-user">+ Add User</button>
            </div>
        </header>

        <dialog class="add-user-dialog" id="add-user-dialog" data-reopen="<?= $addUserError !== '' ? 'true' : 'false' ?>" aria-labelledby="add-user-title">
            <div class="add-user-dialog-header">
                <div>
                    <span class="card-tag">NEW ACCOUNT</span>
                    <h2 id="add-user-title">Add User</h2>
                </div>
                <button type="button" class="add-user-close-button" data-close-add-user aria-label="Close dialog">×</button>
            </div>
            <?php if ($addUserError !== ''): ?>
                <p class="add-user-error" role="alert"><?= htmlspecialchars($addUserError, ENT_QUOTES, 'UTF-8') ?></p>
            <?php endif; ?>
            <form method="post" action="users.php" class="add-user-form">
                <input type="hidden" name="csrf_token" value="<?= htmlspecialchars($userDeleteCsrfToken, ENT_QUOTES, 'UTF-8') ?>">
                <div class="add-user-form-grid">
                    <label>Full Name
                        <input type="text" name="name" autocomplete="name" value="<?= htmlspecialchars($addUserValues['name'], ENT_QUOTES, 'UTF-8') ?>" required>
                    </label>
                    <label>Email
                        <input type="email" name="email" autocomplete="email" value="<?= htmlspecialchars($addUserValues['email'], ENT_QUOTES, 'UTF-8') ?>" required>
                    </label>
                    <label>Password
                        <input type="password" name="password" autocomplete="new-password" required>
                    </label>
                    <label>Age
                        <input type="number" name="age" min="1" max="120" value="<?= htmlspecialchars($addUserValues['age'], ENT_QUOTES, 'UTF-8') ?>" required>
                    </label>
                    <label>Sex
                        <select name="sex" required>
                            <option value="">Select</option>
                            <?php foreach (['Male', 'Female', 'Other'] as $sexOption): ?>
                                <option value="<?= $sexOption ?>" <?= $addUserValues['sex'] === $sexOption ? 'selected' : '' ?>><?= $sexOption ?></option>
                            <?php endforeach; ?>
                        </select>
                    </label>
                    <label>ID / Address
                        <input type="text" name="address" value="<?= htmlspecialchars($addUserValues['address'], ENT_QUOTES, 'UTF-8') ?>" required>
                    </label>
                    <label>Contact No.
                        <input type="tel" name="contactno" value="<?= htmlspecialchars($addUserValues['contactno'], ENT_QUOTES, 'UTF-8') ?>" required>
                    </label>
                    <label>Date of Birth
                        <input type="date" name="date_of_birth" value="<?= htmlspecialchars($addUserValues['date_of_birth'], ENT_QUOTES, 'UTF-8') ?>" required>
                    </label>
                    <label class="add-user-full-width">Role
                        <select name="user_type" required>
                            <option value="">Select a role</option>
                            <option value="Guidancecounsellor" <?= $addUserValues['user_type'] === 'Guidancecounsellor' ? 'selected' : '' ?>>Guidance counsellor</option>
                            <option value="Teacher" <?= $addUserValues['user_type'] === 'Teacher' ? 'selected' : '' ?>>Teacher</option>
                        </select>
                    </label>
                    <div class="add-user-form-actions add-user-full-width">
                        <button type="button" class="add-user-cancel-button" data-close-add-user>Cancel</button>
                        <button type="submit" class="btn-primary" name="create_user" value="1">Create User</button>
                    </div>
                </div>
            </form>
        </dialog>

        
        <section class="page-section">
            <div class="card">
                <div class="card-header">
                    <span class="card-tag">ALL ACCOUNTS</span>
                    <h2 class="card-title">Registered Users</h2>
                </div>
                <?php if ($addUserNotice !== ''): ?>
                    <p class="add-user-notice" role="status"><?= htmlspecialchars($addUserNotice, ENT_QUOTES, 'UTF-8') ?></p>
                <?php endif; ?>
                <div class="user-filter-panel" role="search" aria-label="Filter users on this page">
                    <input type="search" id="user-prefix-filter" data-user-search placeholder="Search by name, email or role..." aria-label="Search users by name, email or role">
                    <select id="user-role-filter" aria-label="Filter by role">
                        <option value="">All roles</option>
                        <?php foreach ($roleFilterOptions as $roleValue => $roleLabel): ?>
                            <option value="<?= htmlspecialchars($roleValue, ENT_QUOTES, 'UTF-8') ?>" <?= $roleFilterKey === $roleValue ? 'selected' : '' ?>><?= htmlspecialchars($roleLabel, ENT_QUOTES, 'UTF-8') ?></option>
                        <?php endforeach; ?>
                    </select>
                </div>
                <div class="portal-grid">
                <?php
                $limit = 9;
                $page = isset($_GET['page']) ? (int)$_GET['page'] : 1;
                if ($page < 1) { $page = 1; }
                $startingrecord = ($page - 1) * $limit;

                if (isset($_POST['search1']) && $_POST['search1'] !== '') {
                    $search1 = mysqli_real_escape_string($conn, $_POST['search1']);
                } else {
                    $search1 = '';
                }
                $userFilters = [];
                if ($isManagerView) {
                    $userFilters[] = "LOWER(REPLACE(REPLACE(REPLACE(user_type, ' ', ''), '-', ''), '_', '')) <> 'superadmin'";
                }
                if ($roleFilterKey !== '') {
                    $userFilters[] = "LOWER(REPLACE(REPLACE(REPLACE(user_type, ' ', ''), '-', ''), '_', '')) = '$roleFilterKey'";
                }
                if ($search1 !== '') {
                    $userFilters[] = "name LIKE '%$search1%'";
                }
                $usersWhere = $userFilters ? 'WHERE ' . implode(' AND ', $userFilters) : '';
                $sql = "SELECT * FROM users $usersWhere ORDER BY name LIMIT $limit OFFSET $startingrecord";
                $count_sql = "SELECT COUNT(*) AS total FROM users $usersWhere";

                $users = mysqli_query($conn, $sql);
                while ($row = mysqli_fetch_assoc($users)) {
                    $rowRoleKey = strtolower(str_replace([' ', '-', '_'], '', (string) $row['user_type']));
                    $canDeleteUser = (int) $row['user_id'] !== (int) $user_id2
                        && !in_array($rowRoleKey, ['manager', 'superadmin'], true);
                    $finfo = finfo_open();
                    $mime = @finfo_buffer($finfo, $row['profilepic'], FILEINFO_MIME_TYPE);
                    $has_pic = $mime && strpos($mime, 'image/') === 0;
                ?>
                    <div class="portal-card" data-user-name="<?= htmlspecialchars($row['name'], ENT_QUOTES, 'UTF-8') ?>" data-user-email="<?= htmlspecialchars($row['email'], ENT_QUOTES, 'UTF-8') ?>" data-user-role="<?= htmlspecialchars($row['user_type'], ENT_QUOTES, 'UTF-8') ?>">
                        <div class="portal-card-avatar">
                            <?php if ($has_pic): ?>
                                <img src="data: <?= $mime ?>;base64,<?= base64_encode($row['profilepic']) ?>" alt="<?= htmlspecialchars($row['name']) ?>">
                            <?php else: ?>
                                <div class="avatar-placeholder"><?= strtoupper(substr($row['name'], 0, 1)) ?></div>
                            <?php endif; ?>
                        </div>
                        <div class="portal-card-info">
                            <h3 class="portal-card-name"><?= htmlspecialchars($row['name']) ?></h3>
                            <div class="portal-card-meta">
                                <span class="meta-pill"><?= htmlspecialchars($row['user_type']) ?></span>
                                <span class="meta-item">Age <?= htmlspecialchars($row['age']) ?></span>
                                <span class="meta-item"><?= htmlspecialchars($row['sex']) ?></span>
                            </div>
                        </div>
                        <div class="portal-card-actions">
                            <div class="manageprofile"><a href="user-update.php?user_id=<?= (int) $row['user_id'] ?>">Manage User</a></div>
                            <?php if ($canDeleteUser): ?>
                            <div class="deleteprofile">
                                <form method="post" action="users.php" onsubmit="return confirm('Delete this user?')">
                                    <input type="hidden" name="delete_user_id" value="<?= (int) $row['user_id'] ?>">
                                    <input type="hidden" name="csrf_token" value="<?= htmlspecialchars($userDeleteCsrfToken, ENT_QUOTES, 'UTF-8') ?>">
                                    <button type="submit">Delete</button>
                                </form>
                            </div>
                            <?php endif; ?>
                        </div>
                    </div>
                <?php } ?>
                </div>

                
                <?php
                $count_result = mysqli_query($conn, $count_sql);
                $count_row = mysqli_fetch_assoc($count_result);
                $total = $count_row['total'];
                $total_pages = ceil($total / $limit);
                if ($total_pages > 1):
                ?>
                <div class="portal-pagination">
                    <?php for ($i = 1; $i <= $total_pages; $i++): ?>
                        <a href="?page=<?= $i ?><?= $roleFilterKey !== '' ? '&amp;role=' . urlencode($roleFilterKey) : '' ?>" class="page-btn <?= $i === $page ? 'active' : '' ?>"><?= $i ?></a>
                    <?php endfor; ?>
                </div>
                <?php endif; ?>
            </div>
        </section>
    </main>
<script src="../assets/js/animations.js" defer></script>
<script src="../assets/js/users-filter.js" defer></script>
<script src="../assets/js/sidebar.js" defer></script>
</body>
</html>