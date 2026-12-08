<?php
session_start();
include "mental-health-db.php";

$userId = (int) ($_SESSION['user_id'] ?? 0);
if ($userId < 1) {
    header("Location: mental-health-login.php");
    exit();
}

require_once __DIR__ . '/activity-log-schema.php';
ensureActivityLogsTable($conn);
$settingsSchema = "CREATE TABLE IF NOT EXISTS system_settings (
    setting_key VARCHAR(100) NOT NULL PRIMARY KEY,
    setting_value VARCHAR(255) NOT NULL
)";
if (!$conn->query($settingsSchema)) {
    die("Unable to initialize system administration tables.");
}
if (!$conn->query("INSERT IGNORE INTO system_settings (setting_key, setting_value) VALUES ('maintenance_mode', '0')")) {
    die("Unable to initialize system settings.");
}

$currentUserQuery = $conn->prepare("SELECT name, email, user_type, user_status, profilepic FROM users WHERE user_id = ? LIMIT 1");
if (!$currentUserQuery) {
   die("Unable to load the administrator account.");
}
$currentUserQuery->bind_param("i", $userId);
if (!$currentUserQuery->execute()) {
   die("Unable to load the administrator account.");
}
$currentUser = $currentUserQuery->get_result()->fetch_assoc();
$currentUserQuery->close();
$sessionRole = strtolower(str_replace([' ', '-', '_'], '', (string) ($_SESSION['user_type'] ?? '')));
$currentRole = strtolower(str_replace([' ', '-', '_'], '', (string) ($currentUser['user_type'] ?? '')));
if (!$currentUser || !in_array($sessionRole, ['superadmin'], true) || !in_array($currentRole, ['superadmin'], true) || $currentUser['user_status'] !== 'Approved') {
    session_unset();
    session_destroy();
    header("Location: mental-health-login.php");
    exit();
}

if (empty($_SESSION['admin_csrf_token'])) {
    $_SESSION['admin_csrf_token'] = bin2hex(random_bytes(32));
}
$csrfToken = $_SESSION['admin_csrf_token'];
$notice = (string) ($_GET['notice'] ?? '');
$error = '';
$roles = [
    'superadmin' => 'Super Admin',
    'Manager' => 'Manager',
    'Guidancecounsellor' => 'Guidance Counsellor',
    'Teacher' => 'Teacher',
    'Student' => 'Student'
];
$recordAudit = static function (string $action, string $details) use ($conn, $userId, $currentUser): void {
    if (!logActivity($conn, $userId, (string) $currentUser['name'], 'Super Admin', $action, $details)) {
        die("Unable to record the system activity.");
    }
};

if ($_SERVER['REQUEST_METHOD'] === 'POST') {
    $notice = '';
    if (!hash_equals($csrfToken, (string) ($_POST['csrf_token'] ?? ''))) {
        $error = "Your session token has expired. Reload the page and try again.";
    } else {
        $action = (string) ($_POST['action'] ?? '');
        if ($action === 'maintenance') {
            $maintenanceValue = ($_POST['maintenance_mode'] ?? '') === '1' ? '1' : '0';
            $updateSetting = $conn->prepare("UPDATE system_settings SET setting_value = ? WHERE setting_key = 'maintenance_mode'");
            if (!$updateSetting) {
                die("Unable to prepare the maintenance setting.");
            }
            $updateSetting->bind_param("s", $maintenanceValue);
            if (!$updateSetting->execute()) {
                $error = "Unable to update the maintenance setting.";
            } else {
                $details = $maintenanceValue === '1' ? 'Enabled maintenance mode' : 'Disabled maintenance mode';
                $recordAudit('Maintenance Mode', $details);
                $notice = "Maintenance setting updated.";
            }
            $updateSetting->close();
        } elseif (in_array($action, ['role', 'status', 'delete'], true)) {
            $targetId = (int) ($_POST['user_id'] ?? 0);
            if ($targetId < 1) {
                $error = "That account cannot be changed by this action.";
            } elseif ($targetId === $userId && $action !== 'status') {
                $error = "That account cannot be changed by this action.";
            } elseif ($targetId === $userId && $action === 'status') {
                $error = "You cannot deactivate your own account.";
            } elseif ($action === 'role') {
                $newRole = (string) ($_POST['user_type'] ?? '');
                if (!array_key_exists($newRole, $roles)) {
                    $error = "Choose a valid user role.";
                } else {
                    $updateUser = $conn->prepare("UPDATE users SET user_type = ? WHERE user_id = ?");
                    if (!$updateUser) {
                        die("Unable to prepare the user role update.");
                    }
                    $updateUser->bind_param("si", $newRole, $targetId);
                    if (!$updateUser->execute()) {
                        $error = "Unable to update the user role.";
                    } else {
                        $changed = $updateUser->affected_rows;
                        if ($changed) {
                            $details = "Changed user {$targetId} role to {$newRole}";
                            $recordAudit('Role Updated', $details);
                        }
                        $notice = "User role updated.";
                    }
                    $updateUser->close();
                }
            } elseif ($action === 'status') {
                $newStatus = (string) ($_POST['user_status'] ?? '');
                if (!in_array($newStatus, ['Approved', 'Inactive'], true)) {
                    $error = "Choose a valid account status.";
                } else {
                    $updateUser = $conn->prepare("UPDATE users SET user_status = ? WHERE user_id = ?");
                    if (!$updateUser) {
                        die("Unable to prepare the account status update.");
                    }
                    $updateUser->bind_param("si", $newStatus, $targetId);
                    if (!$updateUser->execute()) {
                        $error = "Unable to update the account status.";
                    } else {
                        $details = "Changed user {$targetId} status to {$newStatus}";
                        $recordAudit('User Status Updated', $details);
                        $notice = "Account status updated.";
                    }
                    $updateUser->close();
                }
            } else {
                $deleteRoleQuery = $conn->prepare("SELECT user_type FROM users WHERE user_id = ? LIMIT 1");
                if (!$deleteRoleQuery) {
                    die("Unable to verify the selected account.");
                }
                $deleteRoleQuery->bind_param("i", $targetId);
                if (!$deleteRoleQuery->execute()) {
                    die("Unable to verify the selected account.");
                }
                $deleteTarget = $deleteRoleQuery->get_result()->fetch_assoc();
                $deleteRoleQuery->close();
                $deleteTargetRole = strtolower(str_replace([' ', '-', '_'], '', (string) ($deleteTarget['user_type'] ?? '')));
                if (!$deleteTarget) {
                    $error = "The selected user could not be found.";
                } elseif (in_array($deleteTargetRole, ['manager', 'superadmin'], true)) {
                    $error = "Manager and Super Admin accounts cannot be deleted.";
                }
                if ($error === '') {
                    $deleteUser = $conn->prepare("DELETE FROM users WHERE user_id = ? AND user_id <> ? AND LOWER(REPLACE(REPLACE(REPLACE(user_type, ' ', ''), '-', ''), '_', '')) NOT IN ('manager', 'superadmin')");
                    if (!$deleteUser) {
                        die("Unable to prepare the user deletion.");
                    }
                    $deleteUser->bind_param("ii", $targetId, $userId);
                    if (!$deleteUser->execute()) {
                        $error = "Unable to delete the selected user.";
                    } else {
                        $deleted = $deleteUser->affected_rows;
                        if ($deleted) {
                            $details = "Deleted user {$targetId}";
                            $recordAudit('User Deleted', $details);
                            $notice = "User deleted.";
                        } else {
                            $error = "This account cannot be deleted.";
                        }
                    }
                    $deleteUser->close();
                }
            }
        } else {
            $error = "Unknown administrative action.";
        }
    }
}
if ($_SERVER['REQUEST_METHOD'] === 'POST' && $notice !== '') {
    header("Location: super-admin-dashboard.php?notice=" . rawurlencode($notice));
    exit();
}

$settingResult = $conn->query("SELECT setting_value FROM system_settings WHERE setting_key = 'maintenance_mode' LIMIT 1");
if (!$settingResult) {
    die("Unable to read system maintenance settings.");
}
$setting = $settingResult->fetch_assoc();
$maintenanceMode = $setting && $setting['setting_value'] === '1';

$selectedRole = (string) ($_GET['role'] ?? '');
$roleKeys = ['superadmin', 'manager', 'guidancecounsellor', 'teacher', 'student'];
if (!in_array($selectedRole, $roleKeys, true)) {
    $selectedRole = '';
}
$usersSql = "SELECT user_id, name, email, user_type, user_status FROM users";
if ($selectedRole !== '') {
    $usersSql .= " WHERE LOWER(REPLACE(REPLACE(REPLACE(user_type, ' ', ''), '-', ''), '_', '')) = ?";
}
$usersSql .= " ORDER BY name";
$usersQuery = $conn->prepare($usersSql);
if (!$usersQuery) {
    die("Unable to prepare the users query.");
}
if ($selectedRole !== '') {
    $usersQuery->bind_param("s", $selectedRole);
}
if (!$usersQuery->execute()) {
    die("Unable to load users.");
}
$usersResult = $usersQuery->get_result();
$users = $usersResult->fetch_all(MYSQLI_ASSOC);
$usersQuery->close();

$auditSearch = trim((string) ($_GET['audit_search'] ?? ''));
$auditLike = '%' . $auditSearch . '%';
$auditQuery = $conn->prepare(
    "SELECT log_id, user_id, user_name, role, action, details, created_at
     FROM activity_logs
     WHERE action LIKE ? OR details LIKE ? OR user_name LIKE ? OR role LIKE ?
     ORDER BY created_at DESC LIMIT 200"
);
if (!$auditQuery) {
    die("Unable to prepare the audit log query.");
}
$auditQuery->bind_param("ssss", $auditLike, $auditLike, $auditLike, $auditLike);
if (!$auditQuery->execute()) {
    die("Unable to load system audit logs.");
}
$auditResult = $auditQuery->get_result();
$auditLogs = $auditResult->fetch_all(MYSQLI_ASSOC);
$auditQuery->close();
$profilePictureSource = '';
$profileInfo = finfo_open(FILEINFO_MIME_TYPE);
if (!empty($currentUser['profilepic']) && $profileInfo) {
    $profileMime = finfo_buffer($profileInfo, $currentUser['profilepic']);
    if ($profileMime && strpos($profileMime, 'image/') === 0) {
        $profilePictureSource = 'data:' . $profileMime . ';base64,' . base64_encode($currentUser['profilepic']);
    }
}
$safeName = htmlspecialchars((string) $currentUser['name'], ENT_QUOTES, 'UTF-8');
$avatarInitial = htmlspecialchars(strtoupper(substr((string) $currentUser['name'], 0, 1)), ENT_QUOTES, 'UTF-8');
?>
<!doctype html>
<html lang="en">
<head>
  <meta charset="UTF-8">
  <meta name="viewport" content="width=device-width, initial-scale=1.0">
  <title>Super Admin Dashboard - H.O.P.E.</title>
  <link rel="stylesheet" href="../assets/css/super-admin-dashboard.css">
</head>
<body class="dashboard-page super-admin-dashboard">
  <aside class="sidebar">
    <div class="sidebar-brand"><a href="super-admin-dashboard.php" class="brand-link"><img src="../images/hope-logo.png" alt="H.O.P.E. Logo" class="sidebar-logo"></a></div>
    <div class="sidebar-user">
      <div class="user-avatar-sm"><?php if ($profilePictureSource !== ''): ?><img class="user-avatar-image" src="<?= htmlspecialchars($profilePictureSource, ENT_QUOTES, 'UTF-8') ?>" alt="<?= $safeName ?>"><?php else: ?><span class="avatar-initials"><?= $avatarInitial ?></span><?php endif; ?></div>
      <div class="user-details"><h4 class="user-name"><?= $safeName ?></h4><span class="user-role">SUPER ADMIN</span></div>
    </div>
    <nav class="sidebar-nav">
      <span class="nav-section-title">MAIN NAVIGATION</span>
      <ul class="nav-list">
        <li><a href="#dashboard" class="nav-item active"><span class="nav-icon" aria-hidden="true">⌂</span><span>Dashboard</span></a></li>
        <li><a href="#users" class="nav-item"><span class="nav-icon" aria-hidden="true">▦</span><span>Users</span></a></li>
        <li><a href="#logs" class="nav-item"><span class="nav-icon" aria-hidden="true">≡</span><span>System Audit Logs</span></a></li>
        <li><a href="#maintenance" class="nav-item"><span class="nav-icon" aria-hidden="true">⚙</span><span>System Maintenance</span></a></li>
      </ul>
      <span class="nav-section-title">ACCOUNT</span>
      <ul class="nav-list">
        <li><a href="user-update.php?user_id=<?= $userId ?>" class="nav-item"><span class="nav-icon" aria-hidden="true">✎</span><span>Edit Profile</span></a></li>
        <li><a href="mental-health-logout.php" class="nav-item nav-logout"><span class="nav-icon" aria-hidden="true">↪</span><span>Log Out</span></a></li>
      </ul>
    </nav>
  </aside>
  <main class="main-content" id="dashboard">
    <button type="button" class="sidebar-toggle dashboard-sidebar-toggle" data-sidebar-toggle aria-label="Toggle sidebar" title="Toggle sidebar" aria-expanded="true">☰</button>
    <header class="dashboard-header">
      <div class="header-titles"><span class="header-badge">SYSTEM ADMINISTRATION</span><h1 class="header-title">Super Admin Dashboard</h1><p class="header-subtitle">Manage user access, review system activity, and control maintenance mode.</p></div>
      <div class="header-actions">
        <span class="status-indicator"><span class="status-dot"></span>Super Admin</span>
      </div>
    </header>
    <?php if ($notice !== ''): ?><p class="admin-message success-message" role="status"><?= htmlspecialchars($notice, ENT_QUOTES, 'UTF-8') ?></p><?php endif; ?>
    <?php if ($error !== ''): ?><p class="admin-message error-message" role="alert"><?= htmlspecialchars($error, ENT_QUOTES, 'UTF-8') ?></p><?php endif; ?>

    <section class="admin-section" id="users">
      <div class="section-heading"><div><span class="card-tag">ACCESS CONTROL</span><h2>Users &amp; Role Control</h2></div>
        <form method="get" class="filter-form"><label for="role-filter">Filter by role</label><select id="role-filter" name="role" onchange="this.form.submit()"><option value="">All roles</option><?php foreach ($roleKeys as $role): ?><option value="<?= htmlspecialchars($role, ENT_QUOTES, 'UTF-8') ?>" <?= $selectedRole === $role ? 'selected' : '' ?>><?= htmlspecialchars($roles[$role] ?? $roles[ucfirst($role)] ?? $role, ENT_QUOTES, 'UTF-8') ?></option><?php endforeach; ?></select></form>
      </div>
      <div class="table-wrap"><table class="admin-table"><thead><tr><th>Name</th><th>Email</th><th>Role</th><th>Status</th><th>Actions</th></tr></thead><tbody>
      <?php foreach ($users as $user): ?>
        <?php
          $userRoleKey = strtolower(str_replace([' ', '-', '_'], '', (string) $user['user_type']));
          $selectedUserRole = null;
          foreach ($roles as $roleValue => $roleLabel) {
              if ($userRoleKey === strtolower(str_replace([' ', '-', '_'], '', (string) $roleValue))) {
                  $selectedUserRole = $roleValue;
                  break;
              }
          }
          $canDeleteUser = (int) $user['user_id'] !== $userId
              && !in_array($userRoleKey, ['manager', 'superadmin'], true);
        ?>
        <tr>
          <td><?= htmlspecialchars($user['name'], ENT_QUOTES, 'UTF-8') ?></td>
          <td><?= htmlspecialchars($user['email'], ENT_QUOTES, 'UTF-8') ?></td>
          <td><form method="post" class="inline-form"><input type="hidden" name="csrf_token" value="<?= htmlspecialchars($csrfToken, ENT_QUOTES, 'UTF-8') ?>"><input type="hidden" name="action" value="role"><input type="hidden" name="user_id" value="<?= (int) $user['user_id'] ?>"><label class="sr-only" for="role-<?= (int) $user['user_id'] ?>">Role for <?= htmlspecialchars($user['name'], ENT_QUOTES, 'UTF-8') ?></label><select id="role-<?= (int) $user['user_id'] ?>" name="user_type"><?php if ($selectedUserRole === null): ?><option value="" selected disabled><?= htmlspecialchars($user['user_type'], ENT_QUOTES, 'UTF-8') ?> (unmapped)</option><?php endif; ?><?php foreach ($roles as $value => $label): ?><option value="<?= htmlspecialchars($value, ENT_QUOTES, 'UTF-8') ?>" <?= $selectedUserRole === $value ? 'selected' : '' ?>><?= htmlspecialchars($label, ENT_QUOTES, 'UTF-8') ?></option><?php endforeach; ?></select><button type="submit" class="small-button">Save</button></form></td>
          <td><span class="status-pill <?= $user['user_status'] === 'Approved' ? 'is-approved' : 'is-inactive' ?>"><?= htmlspecialchars($user['user_status'], ENT_QUOTES, 'UTF-8') ?></span></td>
          <td class="action-cell"><form method="post" class="inline-form"><input type="hidden" name="csrf_token" value="<?= htmlspecialchars($csrfToken, ENT_QUOTES, 'UTF-8') ?>"><input type="hidden" name="action" value="status"><input type="hidden" name="user_id" value="<?= (int) $user['user_id'] ?>"><input type="hidden" name="user_status" value="<?= $user['user_status'] === 'Approved' ? 'Inactive' : 'Approved' ?>"><button type="submit" class="small-button secondary-button" <?= (int) $user['user_id'] === $userId ? 'disabled' : '' ?>><?= $user['user_status'] === 'Approved' ? 'Deactivate' : 'Approve' ?></button></form><?php if ($canDeleteUser): ?><form method="post" class="inline-form" onsubmit="return confirm('Delete this user account?')"><input type="hidden" name="csrf_token" value="<?= htmlspecialchars($csrfToken, ENT_QUOTES, 'UTF-8') ?>"><input type="hidden" name="action" value="delete"><input type="hidden" name="user_id" value="<?= (int) $user['user_id'] ?>"><button type="submit" class="small-button delete-button">Delete</button></form><?php endif; ?></td>
        </tr>
      <?php endforeach; ?>
      <?php if (!$users): ?><tr><td colspan="5" class="empty-state">No users found for this role.</td></tr><?php endif; ?>
      </tbody></table></div>
    </section>

    <section class="admin-section" id="logs">
      <div class="section-heading"><div><span class="card-tag">ACCOUNTABILITY</span><h2>System Audit Logs</h2></div>
        <form method="get" class="filter-form audit-search"><label for="audit-search">Search logs</label><input id="audit-search" type="search" name="audit_search" value="<?= htmlspecialchars($auditSearch, ENT_QUOTES, 'UTF-8') ?>" placeholder="Search action, detail, or admin"><button type="submit" class="small-button">Search</button></form>
      </div>
      <div class="table-wrap"><table class="admin-table"><thead><tr><th>Date</th><th>Actor</th><th>Action</th><th>Details</th></tr></thead><tbody>
      <?php foreach ($auditLogs as $log): ?><tr><td><?= htmlspecialchars($log['created_at'], ENT_QUOTES, 'UTF-8') ?></td><td><?= htmlspecialchars($log['user_name'], ENT_QUOTES, 'UTF-8') ?></td><td><?= htmlspecialchars($log['action'], ENT_QUOTES, 'UTF-8') ?></td><td><?= htmlspecialchars($log['details'], ENT_QUOTES, 'UTF-8') ?></td></tr><?php endforeach; ?>
      <?php if (!$auditLogs): ?><tr><td colspan="4" class="empty-state">No audit records match that search.</td></tr><?php endif; ?>
      </tbody></table></div>
    </section>

    <section class="admin-section maintenance-section" id="maintenance">
      <div><span class="card-tag">AVAILABILITY</span><h2>System Maintenance Toggle</h2><p>When enabled, non-superadmin accounts cannot log in and a maintenance notice appears on the landing page.</p></div>
      <form method="post" class="maintenance-control"><input type="hidden" name="csrf_token" value="<?= htmlspecialchars($csrfToken, ENT_QUOTES, 'UTF-8') ?>"><input type="hidden" name="action" value="maintenance"><input type="hidden" name="maintenance_mode" value="<?= $maintenanceMode ? '0' : '1' ?>"><span class="maintenance-state <?= $maintenanceMode ? 'is-on' : 'is-off' ?>"><?= $maintenanceMode ? 'Maintenance enabled' : 'Maintenance disabled' ?></span><button type="submit" class="small-button"><?= $maintenanceMode ? 'Disable maintenance' : 'Enable maintenance' ?></button></form>
    </section>
  </main>
  <script>
    (() => {
      const sectionIds = ['dashboard', 'users', 'logs', 'maintenance'];
      const navLinks = Array.from(document.querySelectorAll('.sidebar-nav a.nav-item[href^="#"]'));

      const setActiveSection = (sectionId) => {
        const activeLink = navLinks.find((link) => link.hash === `#${sectionId}`);
        if (!activeLink) return false;
        navLinks.forEach((link) => link.classList.toggle('active', link === activeLink));
        return true;
      };

      const setActiveFromScroll = () => {
        if (window.scrollY <= 5) {
          setActiveSection('dashboard');
          return;
        }

        const atPageBottom = window.innerHeight + window.scrollY >= document.documentElement.scrollHeight - 2;
        if (atPageBottom) {
          setActiveSection(sectionIds[sectionIds.length - 1]);
          return;
        }

        const activationPoint = window.scrollY + 140;
        let activeSection = 'dashboard';
        sectionIds.slice(1).forEach((sectionId) => {
          const section = document.getElementById(sectionId);
          if (section && section.getBoundingClientRect().top + window.scrollY <= activationPoint) {
            activeSection = sectionId;
          }
        });
        setActiveSection(activeSection);
      };

      document.addEventListener('click', (event) => {
        const link = event.target.closest('.sidebar-nav a.nav-item[href^="#"]');
        if (link) setActiveSection(link.hash.slice(1));
      });

      window.addEventListener('hashchange', () => {
        if (!setActiveSection(window.location.hash.slice(1))) setActiveFromScroll();
      });
      window.addEventListener('scroll', setActiveFromScroll, { passive: true });

      if (!setActiveSection(window.location.hash.slice(1))) setActiveFromScroll();
    })();
  </script>
  <script src="../assets/js/sidebar.js" defer></script>
</body>
</html>
