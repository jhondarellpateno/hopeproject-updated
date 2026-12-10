<?php
include "mental-health-db.php";
session_start();

if (!isset($_SESSION['user_id'])) {
  header("Location: ../index.php");
  exit();
}

$user_id = (int) $_SESSION['user_id'];
$roleKey = strtolower(preg_replace('/[^a-z]/i', '', (string) ($_SESSION['user_type'] ?? '')));
$portalHomePage = [
  'teacher' => 'teacher-homepage.php',
  'student' => 'student-homepage.php',
  'manager' => 'manager-homepage.php',
  'admin' => 'manager-homepage.php',
  'guidancecounsellor' => 'guidance-counsellor-homepage.php',
  'guidancecounselor' => 'guidance-counsellor-homepage.php',
  'guidance' => 'guidance-counsellor-homepage.php',
  'counselor' => 'guidance-counsellor-homepage.php',
  'counsellor' => 'guidance-counsellor-homepage.php'
][$roleKey] ?? '../index.php';
if (!in_array($roleKey, ['guidance', 'counselor', 'counsellor', 'guidancecounsellor', 'guidancecounselor'], true)) {
  header("Location: " . $portalHomePage);
  exit();
}

$result = mysqli_query($conn, "SELECT name, email, age, sex, address, profilepic, user_status, user_type FROM users WHERE user_id='$user_id'");
$user = ($result && mysqli_num_rows($result) > 0) ? mysqli_fetch_assoc($result) : [];
$currentRoleKey = strtolower(preg_replace('/[^a-z]/i', '', (string) ($user['user_type'] ?? '')));
if (!$user || !in_array($currentRoleKey, ['guidance', 'counselor', 'counsellor', 'guidancecounsellor', 'guidancecounselor'], true) || $user['user_status'] !== 'Approved') {
  session_unset();
  session_destroy();
  header("Location: mental-health-login.php");
  exit();
}
$name = $user['name'] ?? ($_SESSION['name'] ?? 'Guidance Counsellor');
$email = $user['email'] ?? ($_SESSION['email'] ?? '');
$age = $user['age'] ?? 'N/A';
$sex = $user['sex'] ?? 'N/A';
$address = $user['address'] ?? 'Main Campus';
$status = $user['user_status'] ?? 'Approved';
$roleLabel = 'GUIDANCE COUNSELLOR';

$has_photo = false;
$photo = '';
if (!empty($user['profilepic'])) {
  $finfo = finfo_open();
  $mime = $finfo ? @finfo_buffer($finfo, $user['profilepic'], FILEINFO_MIME_TYPE) : '';
  if ($mime && strpos($mime, 'image/') === 0) {
    $has_photo = true;
    $photo = 'data:' . $mime . ';base64,' . base64_encode($user['profilepic']);
  }
  if ($finfo) {
    finfo_close($finfo);
  }
}

require_once __DIR__ . '/intake-assessment-schema.php';
ensureIntakeAssessmentsTable($conn);
require_once __DIR__ . '/teacher-report-schema.php';
ensureTeacherReportsTable($conn);
$unreadSafetyCountResult = $conn->query("SELECT COUNT(*) AS unread_count FROM counselor_notifications
  WHERE is_read = 0 AND alert_level = 'HIGH PRIORITY' AND teacher_report_id IS NULL");
if ($unreadSafetyCountResult === false) {
  die('Unable to load student safety notifications.');
}
$unreadSafetyCount = (int) ($unreadSafetyCountResult->fetch_assoc()['unread_count'] ?? 0);
$unreadSafetyAlerts = $conn->query("SELECT n.assessment_id, n.student_name, n.summary, n.created_at,
    a.baseline_score, a.risk_flags
  FROM counselor_notifications AS n
  INNER JOIN intake_assessments AS a ON a.assessment_id = n.assessment_id
  WHERE n.is_read = 0 AND n.alert_level = 'HIGH PRIORITY' AND n.teacher_report_id IS NULL
  ORDER BY n.created_at DESC, n.notif_id DESC LIMIT 5");
if ($unreadSafetyAlerts === false) {
  die('Unable to load student safety notifications.');
}
$unreadTeacherReferralCountResult = $conn->query("SELECT COUNT(*) AS unread_count FROM counselor_notifications
  WHERE is_read = 0 AND teacher_report_id IS NOT NULL");
if ($unreadTeacherReferralCountResult === false) {
  die('Unable to load teacher referral alerts.');
}
$unreadTeacherReferralCount = (int) ($unreadTeacherReferralCountResult->fetch_assoc()['unread_count'] ?? 0);
$appointmentCountStatement = $conn->prepare('SELECT COUNT(*) AS appointment_count FROM appointments WHERE counselor_id = ?');
if ($appointmentCountStatement === false) {
  die('Unable to load assigned appointments.');
}
$appointmentCountStatement->bind_param('i', $user_id);
if (!$appointmentCountStatement->execute()) {
  die('Unable to load assigned appointments.');
}
$assignedAppointmentCount = (int) ($appointmentCountStatement->get_result()->fetch_assoc()['appointment_count'] ?? 0);
$appointmentCountStatement->close();
?>
<!DOCTYPE html>
<html lang="en">

<head>
  <meta charset="UTF-8">
  <meta name="viewport" content="width=device-width, initial-scale=1.0">
  <title>Guidance Counsellor Dashboard - H.O.P.E.</title>
<link rel="stylesheet" href="../assets/css/guidance-counsellor-homepage.css">
</head>

<body class="dashboard-page counsellor-dashboard">
  <aside class="sidebar">
    <div class="sidebar-brand">
      <a href="guidance-counsellor-homepage.php" class="brand-link">
        <img src="../images/hope-logo.png" alt="H.O.P.E. Logo" class="sidebar-logo">
      </a>
    </div>

    <div class="sidebar-user">
      <div class="user-avatar-sm">
        <?php if ($has_photo): ?>
          <img src="<?= htmlspecialchars($photo, ENT_QUOTES) ?>" alt="<?= htmlspecialchars($name) ?>">
        <?php else: ?>
          <span class="avatar-initials"><?= strtoupper(substr($name, 0, 1)) ?></span>
        <?php endif; ?>
      </div>
      <div class="user-details">
        <h4 class="user-name"><?= htmlspecialchars($name) ?></h4>
        <span class="user-role"><?= htmlspecialchars($roleLabel) ?></span>
      </div>
    </div>

    <nav class="sidebar-nav">
      <span class="nav-section-title">MAIN NAVIGATION</span>
      <ul class="nav-list">
        <li><a href="guidance-counsellor-homepage.php" class="nav-item active"><svg class="nav-icon" width="18"
              height="18" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2" stroke-linecap="round"
              stroke-linejoin="round">
              <rect x="3" y="3" width="7" height="7"></rect>
              <rect x="14" y="3" width="7" height="7"></rect>
              <rect x="14" y="14" width="7" height="7"></rect>
              <rect x="3" y="14" width="7" height="7"></rect>
            </svg><span>Home</span></a></li>
        <li><a href="students.php" class="nav-item"><svg class="nav-icon" width="18" height="18" viewBox="0 0 24 24"
              fill="none" stroke="currentColor" stroke-width="2" stroke-linecap="round" stroke-linejoin="round">
              <path d="M22 10v6M2 10l10-5 10 5-10 5z"></path>
              <path d="M6 12v5c3 3 9 3 12 0v-5"></path>
            </svg><span>Students</span></a></li>
        <li><a href="reports.php" class="nav-item"><svg class="nav-icon" width="18" height="18" viewBox="0 0 24 24"
              fill="none" stroke="currentColor" stroke-width="2" stroke-linecap="round" stroke-linejoin="round">
              <line x1="18" y1="20" x2="18" y2="10"></line>
              <line x1="12" y1="20" x2="12" y2="4"></line>
              <line x1="6" y1="20" x2="6" y2="14"></line>
            </svg><span>Reports</span></a></li>
        <li><a href="appointments.php" class="nav-item"><svg class="nav-icon" width="18" height="18" viewBox="0 0 24 24"
              fill="none" stroke="currentColor" stroke-width="2" stroke-linecap="round" stroke-linejoin="round">
              <rect x="3" y="4" width="18" height="18" rx="2" ry="2"></rect>
              <line x1="16" y1="2" x2="16" y2="6"></line>
              <line x1="8" y1="2" x2="8" y2="6"></line>
              <line x1="3" y1="10" x2="21" y2="10"></line>
            </svg><span>Appointments</span></a></li>
      </ul>

      <span class="nav-section-title">ACCOUNT</span>
      <ul class="nav-list">
        <li><a href="user-update.php?user_id=<?= $user_id ?>" class="nav-item"><svg class="nav-icon" width="18"
              height="18" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2" stroke-linecap="round"
              stroke-linejoin="round">
              <path d="M11 4H4a2 2 0 0 0-2 2v14a2 2 0 0 0 2 2h14a2 2 0 0 0 2-2v-7"></path>
              <path d="M18.5 2.5a2.121 2.121 0 0 1 3 3L12 15l-4 1 1-4 9.5-9.5z"></path>
            </svg><span>Edit Profile</span></a></li>
        <li><a href="mental-health-logout.php" class="nav-item nav-logout"><svg class="nav-icon" width="18" height="18"
              viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2" stroke-linecap="round"
              stroke-linejoin="round">
              <path d="M9 21H5a2 2 0 0 1-2-2V5a2 2 0 0 1 2-2h4"></path>
              <polyline points="16 17 21 12 16 7"></polyline>
              <line x1="21" y1="12" x2="9" y2="12"></line>
            </svg><span>Log Out</span></a></li>
      </ul>
    </nav>
  </aside>

  <main class="main-content">
    <button type="button" class="sidebar-toggle dashboard-sidebar-toggle" data-sidebar-toggle aria-label="Toggle sidebar" title="Toggle sidebar" aria-expanded="true">☰</button>
    <header class="dashboard-header">
      <div class="header-titles">
        <span class="header-badge">GUIDANCE COUNSELLOR PORTAL</span>
        <h1 class="header-title">Guidance Counsellor Dashboard</h1>
        <p class="header-subtitle">Welcome back, <?= htmlspecialchars($name) ?>. Support students through appointments,
          reports, and secure conversations.</p>
      </div>
      <div class="header-actions">
        <div class="status-indicator"><span class="status-dot"></span><span>Account Active</span></div>
        <a href="user-update.php?user_id=<?= $user_id ?>" class="btn-profile-quick">Edit Profile</a>
      </div>
    </header>

    <?php if ($unreadSafetyCount > 0): ?>
      <section class="safety-alert-banner" aria-labelledby="safety-alert-title" role="alert">
        <div class="safety-alert-heading">
          <span class="safety-alert-bell" aria-hidden="true">!</span>
          <div><h2 id="safety-alert-title">High-Priority Student Alerts <span><?= $unreadSafetyCount ?> unread</span></h2>
            <p>Review and follow up on students whose submitted assessments contain immediate safety indicators.</p>
          </div>
          <a href="reports.php?tab=high_risk">Open Assessment Records</a>
        </div>
        <ul class="safety-alert-list">
          <?php while ($safetyAlert = $unreadSafetyAlerts->fetch_assoc()): ?>
            <li>
              <a href="reports.php?assessment_id=<?= (int) $safetyAlert['assessment_id'] ?>#assessment-detail">
                <strong><?= htmlspecialchars($safetyAlert['student_name'], ENT_QUOTES, 'UTF-8') ?></strong>
                <span>Baseline <?= (int) $safetyAlert['baseline_score'] ?>/10 · <?= htmlspecialchars((string) $safetyAlert['risk_flags'], ENT_QUOTES, 'UTF-8') ?></span>
                <time><?= htmlspecialchars($safetyAlert['created_at'], ENT_QUOTES, 'UTF-8') ?></time>
              </a>
            </li>
          <?php endwhile; ?>
        </ul>
      </section>
    <?php endif; ?>

    <section class="teacher-referral-alert-card" aria-labelledby="teacher-referral-alert-title">
      <div>
        <span class="card-tag">TEACHER REFERRALS</span>
        <h2 id="teacher-referral-alert-title">Student Concern Reports <span><?= $unreadTeacherReferralCount ?> new</span></h2>
        <p><?= $unreadTeacherReferralCount > 0 ? 'New student concerns from Teachers are ready for review.' : 'There are no new Teacher referrals to review.' ?></p>
      </div>
      <a href="reports.php?tab=teacher_referrals#teacher-referrals">Review Teacher Referrals</a>
    </section>

    <section class="stats-grid">
      <a href="appointments.php" class="stat-card dashboard-card stat-card-interactive">
        <div class="stat-icon-wrapper icon-counsellor"><svg class="nav-icon" width="20" height="20" viewBox="0 0 24 24"
            fill="none" stroke="currentColor" stroke-width="2" stroke-linecap="round" stroke-linejoin="round">
            <rect x="3" y="4" width="18" height="18" rx="2" ry="2"></rect>
            <line x1="16" y1="2" x2="16" y2="6"></line>
            <line x1="8" y1="2" x2="8" y2="6"></line>
            <line x1="3" y1="10" x2="21" y2="10"></line>
          </svg></div>
        <div class="stat-data"><span class="stat-label">APPOINTMENTS</span>
          <h3 class="stat-number"><?= $assignedAppointmentCount ?></h3><span class="stat-subtext">Assigned appointments to review</span>
        </div>
      </a>
      <a href="reports.php" class="stat-card dashboard-card stat-card-interactive">
        <div class="stat-icon-wrapper icon-student"><svg class="nav-icon" width="20" height="20" viewBox="0 0 24 24"
            fill="none" stroke="currentColor" stroke-width="2" stroke-linecap="round" stroke-linejoin="round">
            <line x1="18" y1="20" x2="18" y2="10"></line>
            <line x1="12" y1="20" x2="12" y2="4"></line>
            <line x1="6" y1="20" x2="6" y2="14"></line>
          </svg></div>
        <div class="stat-data"><span class="stat-label">ASSESSMENT RECORDS</span>
          <h3 class="stat-number">&rarr;</h3><span class="stat-subtext">Review student assessments and follow-ups</span>
        </div>
      </a>
      <a href="#" class="stat-card dashboard-card stat-card-interactive" data-open-chat>
        <div class="stat-icon-wrapper icon-teacher"><svg class="nav-icon" width="20" height="20" viewBox="0 0 24 24"
            fill="none" stroke="currentColor" stroke-width="2" stroke-linecap="round" stroke-linejoin="round">
            <path d="M21 15a2 2 0 0 1-2 2H7l-4 4V5a2 2 0 0 1 2-2h14a2 2 0 0 1 2 2z"></path>
          </svg></div>
        <div class="stat-data"><span class="stat-label">CHAT</span>
          <h3 class="stat-number">&rarr;</h3><span class="stat-subtext">Connect with students securely</span>
        </div>
      </a>
    </section>

    <section class="dashboard-grid">
      <div class="card dashboard-card profile-card">
        <div class="card-header"><span class="card-tag">COUNSELLOR PROFILE</span>
          <h2 class="card-title">Profile Overview</h2>
        </div>
        <div class="profile-card-body">
          <div class="profile-avatar-wrap">
            <?php if ($has_photo): ?>
              <img src="<?= htmlspecialchars($photo, ENT_QUOTES) ?>" alt="<?= htmlspecialchars($name) ?>"
                class="profile-avatar-lg">
            <?php else: ?>
              <div class="avatar-lg-placeholder"><span><?= strtoupper(substr($name, 0, 1)) ?></span></div>
            <?php endif; ?>
            <div class="profile-badge-pill"><span class="dot-online"></span><?= htmlspecialchars($status) ?></div>
          </div>
          <div class="profile-info-content">
            <h3 class="profile-heading"><?= htmlspecialchars($name) ?></h3>
            <p class="profile-role-sub">Guidance Counsellor &bull; Student Support</p>
            <div class="profile-meta-grid">
              <div class="meta-item"><span class="meta-label">EMAIL</span><span
                  class="meta-value"><?= htmlspecialchars($email) ?></span></div>
              <div class="meta-item"><span class="meta-label">CAMPUS</span><span
                  class="meta-value"><?= htmlspecialchars($address) ?></span></div>
              <div class="meta-item"><span class="meta-label">AGE / GENDER</span><span
                  class="meta-value"><?= htmlspecialchars($age) ?> &bull; <?= htmlspecialchars($sex) ?></span></div>
              <div class="meta-item"><span class="meta-label">ROLE TYPE</span><span class="meta-value">Guidance
                  Counsellor</span></div>
            </div>
            <p class="profile-quote">Use your H.O.P.E. portal to review appointments, follow up on reports, and provide
              timely guidance to students in need.</p>
            <div class="profile-actions">
              <a href="appointments.php" class="btn-primary dashboard-button">View Appointments</a>
              <a href="user-update.php?user_id=<?= $user_id ?>" class="btn-secondary dashboard-button">Edit Profile
                &rarr;</a>
            </div>
          </div>
        </div>
      </div>

      <div class="card dashboard-card showcase-card">
        <div class="card-header"><span class="card-tag">CARE & SUPPORT</span>
          <h2 class="card-title">H.O.P.E. Resources</h2>
        </div>
        <div class="facility-grid">
          <img src="../images/asylum1.jpg" alt="Care facility" class="facility-img">
          <img src="../images/asylum2.jpg" alt="Support facility" class="facility-img">
          <img src="../images/psychiatrist.jpg" alt="Counseling room" class="facility-img">
        </div>
        <div class="quick-nav-block">
          <span class="quick-nav-title">QUICK ACCESS</span>
          <div class="quick-nav-buttons">
            <a href="students.php" class="quick-btn">
              <span class="qbtn-icon"><svg width="18" height="18" viewBox="0 0 24 24" fill="none"
                  stroke="currentColor" stroke-width="2" stroke-linecap="round"
                  stroke-linejoin="round" aria-hidden="true">
                  <path d="M22 10v6M2 10l10-5 10 5-10 5z"></path>
                  <path d="M6 12v5c3 3 9 3 12 0v-5"></path>
                </svg></span>
              <span class="qbtn-label">Students</span>
            </a>
            <a href="reports.php" class="quick-btn">
              <span class="qbtn-icon"><svg width="18" height="18" viewBox="0 0 24 24" fill="none"
                  stroke="currentColor" stroke-width="2" stroke-linecap="round"
                  stroke-linejoin="round" aria-hidden="true">
                  <line x1="18" y1="20" x2="18" y2="10"></line>
                  <line x1="12" y1="20" x2="12" y2="4"></line>
                  <line x1="6" y1="20" x2="6" y2="14"></line>
                </svg></span>
              <span class="qbtn-label">Reports</span>
            </a>
            <a href="appointments.php" class="quick-btn">
              <span class="qbtn-icon"><svg width="18" height="18" viewBox="0 0 24 24" fill="none"
                  stroke="currentColor" stroke-width="2" stroke-linecap="round"
                  stroke-linejoin="round" aria-hidden="true">
                  <rect x="3" y="4" width="18" height="18" rx="2" ry="2"></rect>
                  <line x1="16" y1="2" x2="16" y2="6"></line>
                  <line x1="8" y1="2" x2="8" y2="6"></line>
                  <line x1="3" y1="10" x2="21" y2="10"></line>
                </svg></span>
              <span class="qbtn-label">Appointments</span>
            </a>
            <a href="user-update.php?user_id=<?= (int) $_SESSION['user_id'] ?>" class="quick-btn">
              <span class="qbtn-icon"><svg width="18" height="18" viewBox="0 0 24 24" fill="none"
                  stroke="currentColor" stroke-width="2" stroke-linecap="round"
                  stroke-linejoin="round" aria-hidden="true">
                  <path d="M11 4H4a2 2 0 0 0-2 2v14a2 2 0 0 0 2 2h14a2 2 0 0 0 2-2v-7"></path>
                  <path d="M18.5 2.5a2.121 2.121 0 0 1 3 3L12 15l-4 1 1-4 9.5-9.5z"></path>
                </svg></span>
              <span class="qbtn-label">Edit Profile</span>
            </a>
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