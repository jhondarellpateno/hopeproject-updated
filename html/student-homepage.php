<?php
include "mental-health-db.php";
session_start();

$userId = (int) ($_SESSION['user_id'] ?? 0);
if ($userId < 1) {
    header("Location: mental-health-login.php");
    exit();
}
$roleKey = strtolower(str_replace([' ', '-', '_'], '', (string) ($_SESSION['user_type'] ?? '')));
if ($roleKey !== 'student') {
    $dashboard = [
        'superadmin' => 'super-admin-dashboard.php',
        'manager' => 'manager-homepage.php',
        'teacher' => 'teacher-homepage.php',
        'guidancecounsellor' => 'guidance-counsellor-homepage.php'
    ][$roleKey] ?? '../index.php';
    header("Location: " . $dashboard);
    exit();
}

$profileQuery = $conn->prepare("SELECT name, email, age, sex, contactno, address, profilepic, user_status FROM users WHERE user_id = ? AND user_type IN ('Student', 'student') LIMIT 1");
$profileQuery->bind_param("i", $userId);
$profileQuery->execute();
$profile = $profileQuery->get_result()->fetch_assoc();
$profileQuery->close();
if (!$profile || $profile['user_status'] !== 'Approved') {
    session_unset();
    session_destroy();
    header("Location: mental-health-login.php");
    exit();
}
$name = (string) $profile['name'];
$email = (string) $profile['email'];
$age = (string) $profile['age'];
$sex = (string) $profile['sex'];
$contactNo = (string) $profile['contactno'];
$address = (string) $profile['address'];
$profilePhoto = '';
if (!empty($profile['profilepic'])) {
    $fileInfo = finfo_open(FILEINFO_MIME_TYPE);
    if ($fileInfo) {
        $mime = finfo_buffer($fileInfo, $profile['profilepic']);
        if ($mime && strpos($mime, 'image/') === 0) {
            $profilePhoto = 'data:' . $mime . ';base64,' . base64_encode($profile['profilepic']);
        }
    }
}

require_once __DIR__ . '/intake-assessment-schema.php';
ensureIntakeAssessmentsTable($conn);
$assessmentResponseStatement = $conn->prepare("SELECT a.assessment_id, a.counselor_action_status, a.counselor_notes,
        a.reviewed_by, a.submitted_at, reviewer.name AS reviewed_by_name
    FROM intake_assessments AS a
    LEFT JOIN users AS reviewer ON reviewer.user_id = a.reviewed_by
    WHERE a.user_id = ?
    ORDER BY a.submitted_at DESC, a.assessment_id DESC LIMIT 1");
if ($assessmentResponseStatement === false) {
    die('Unable to load your counsellor response.');
}
$assessmentResponseStatement->bind_param('i', $userId);
if (!$assessmentResponseStatement->execute()) {
    die('Unable to load your counsellor response.');
}
$assessmentResponse = $assessmentResponseStatement->get_result()->fetch_assoc();
$assessmentResponseStatement->close();

$followUpStatement = $conn->prepare("SELECT a.appointment_id, a.concern, a.reason,
        COALESCE(a.appointmentdate, TIMESTAMP(a.appointment_date, a.appointment_time)) AS scheduled_at,
        counsellor.name AS counselor_name
    FROM appointments AS a
    LEFT JOIN users AS counsellor ON counsellor.user_id = COALESCE(a.counselor_id, a.guidance_id)
    WHERE (a.user_id = ? OR a.student_id = ?)
    AND a.concern = 'Counsellor Follow-Up'
    AND a.approval_status = 'Approved'
    AND COALESCE(a.appointmentdate, TIMESTAMP(a.appointment_date, a.appointment_time)) >= NOW()
    ORDER BY scheduled_at ASC, a.appointment_id ASC");
if ($followUpStatement === false) {
    die('Unable to load your counsellor-scheduled follow-ups.');
}
$followUpStatement->bind_param('ii', $userId, $userId);
if (!$followUpStatement->execute()) {
    die('Unable to load your counsellor-scheduled follow-ups.');
}
$upcomingCounsellorFollowUps = $followUpStatement->get_result()->fetch_all(MYSQLI_ASSOC);
$followUpStatement->close();
?>
<!doctype html>
<html lang="en">
<head>
  <meta charset="UTF-8">
  <meta name="viewport" content="width=device-width, initial-scale=1.0">
  <title>Student Dashboard - H.O.P.E.</title>
  <link rel="stylesheet" href="../assets/css/student-homepage.css">
</head>
<body class="dashboard-page student-dashboard">
  <aside class="sidebar">
    <div class="sidebar-brand"><a href="student-homepage.php" class="brand-link"><img src="../images/hope-logo.png" alt="H.O.P.E. Logo" class="sidebar-logo"></a></div>
    <div class="sidebar-user"><div class="user-avatar-sm"><?php if ($profilePhoto !== ''): ?><img src="<?= htmlspecialchars($profilePhoto, ENT_QUOTES, 'UTF-8') ?>" alt="<?= htmlspecialchars($name, ENT_QUOTES, 'UTF-8') ?>"><?php else: ?><span class="avatar-initials"><?= htmlspecialchars(strtoupper(substr($name, 0, 1)), ENT_QUOTES, 'UTF-8') ?></span><?php endif; ?></div><div class="user-details"><h4 class="user-name"><?= htmlspecialchars($name, ENT_QUOTES, 'UTF-8') ?></h4><span class="user-role">STUDENT</span></div></div>
    <nav class="sidebar-nav">
      <span class="nav-section-title">MAIN NAVIGATION</span>
      <ul class="nav-list">
        <li><a href="student-homepage.php" class="nav-item active" aria-current="page"><svg class="nav-icon" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2" stroke-linecap="round" stroke-linejoin="round" aria-hidden="true"><rect x="3" y="3" width="7" height="7"></rect><rect x="14" y="3" width="7" height="7"></rect><rect x="14" y="14" width="7" height="7"></rect><rect x="3" y="14" width="7" height="7"></rect></svg><span>Dashboard</span></a></li>
        <li><a href="book-an-appointment.php" class="nav-item"><svg class="nav-icon" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2" stroke-linecap="round" stroke-linejoin="round" aria-hidden="true"><rect x="3" y="4" width="18" height="18" rx="2" ry="2"></rect><line x1="16" y1="2" x2="16" y2="6"></line><line x1="8" y1="2" x2="8" y2="6"></line><line x1="3" y1="10" x2="21" y2="10"></line></svg><span>Book Appointment</span></a></li>
        <li><a href="assessments.php" class="nav-item"><svg class="nav-icon" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2" stroke-linecap="round" stroke-linejoin="round" aria-hidden="true"><rect x="5" y="4" width="14" height="18" rx="2"></rect><path d="M9 4V3h6v1M8 11h8M8 15h8"></path></svg><span>Assessments</span></a></li>
      </ul>
      <span class="nav-section-title">ACCOUNT</span>
      <ul class="nav-list">
        <li><a href="user-update.php?user_id=<?= $userId ?>" class="nav-item"><span class="nav-icon" aria-hidden="true">✎</span><span>Edit Profile</span></a></li>
        <li><a href="logout.php" class="nav-item nav-logout"><span class="nav-icon" aria-hidden="true">↪</span><span>Log Out</span></a></li>
      </ul>
    </nav>
  </aside>
  <main class="main-content">
    <button type="button" class="sidebar-toggle dashboard-sidebar-toggle" data-sidebar-toggle aria-label="Toggle sidebar" title="Toggle sidebar" aria-expanded="true">☰</button>
    <header class="dashboard-header">
      <div class="header-titles"><span class="header-badge">STUDENT PORTAL</span><h1 class="header-title">Welcome, <?= htmlspecialchars($name, ENT_QUOTES, 'UTF-8') ?></h1><p class="header-subtitle">A private place to find guidance, support, and wellbeing resources.</p></div>
      <div class="header-actions"><span class="status-indicator"><span class="status-dot"></span>Account Active</span></div>
    </header>
    <section class="student-welcome dashboard-card">
      <span class="card-tag">YOUR WELLBEING MATTERS</span>
      <h2>Support is here when you need it.</h2>
      <p>Connect with a guidance counsellor, schedule an appointment, or explore assessments and resources at your own pace.</p>
      <div class="student-actions"><a class="dashboard-button btn-primary" href="book-an-appointment.php">Book an Appointment</a><a class="dashboard-button btn-secondary" href="assessments.php">Explore Assessments</a></div>
    </section>
    <?php if ($upcomingCounsellorFollowUps): ?>
      <section class="student-follow-up-notice dashboard-card" aria-labelledby="student-follow-up-title">
        <span class="student-follow-up-badge">UPCOMING APPOINTMENT</span>
        <h2 id="student-follow-up-title">Counsellor Scheduled Follow-Up</h2>
        <?php foreach ($upcomingCounsellorFollowUps as $followUp): ?>
          <?php
          $followUpTimestamp = strtotime((string) ($followUp['scheduled_at'] ?? ''));
          $followUpDateLabel = $followUpTimestamp !== false ? date('F j, Y', $followUpTimestamp) : 'Date to be confirmed';
          $followUpTimeLabel = $followUpTimestamp !== false ? date('g:i A', $followUpTimestamp) : 'Time to be confirmed';
          $followUpPurpose = trim((string) ($followUp['reason'] ?? '')) ?: 'Counsellor follow-up';
          ?>
          <article class="student-follow-up-entry">
            <p><strong>Scheduled with:</strong> <?= htmlspecialchars((string) ($followUp['counselor_name'] ?? 'Guidance Counsellor'), ENT_QUOTES, 'UTF-8') ?></p>
            <p><strong>Date and time:</strong> <?= htmlspecialchars($followUpDateLabel . ' at ' . $followUpTimeLabel, ENT_QUOTES, 'UTF-8') ?></p>
            <p><strong>Purpose:</strong> <?= htmlspecialchars($followUpPurpose, ENT_QUOTES, 'UTF-8') ?></p>
          </article>
        <?php endforeach; ?>
        <a href="book-an-appointment.php" class="dashboard-button btn-secondary">View Appointments</a>
      </section>
    <?php endif; ?>
    <?php
    $dashboardResponseStatus = trim((string) ($assessmentResponse['counselor_action_status'] ?? ''));
    $dashboardResponseNotes = trim((string) ($assessmentResponse['counselor_notes'] ?? ''));
    $dashboardReviewedById = (int) ($assessmentResponse['reviewed_by'] ?? 0);
    $dashboardReviewedByName = trim((string) ($assessmentResponse['reviewed_by_name'] ?? ''));
    ?>
    <?php if ($assessmentResponse && ($dashboardResponseStatus !== '' || $dashboardResponseNotes !== '')): ?>
      <section class="student-counselor-response dashboard-card" aria-labelledby="student-counselor-response-title">
        <div class="student-counselor-response-heading">
          <div><span class="card-tag">ASSESSMENT FOLLOW-UP</span><h2 id="student-counselor-response-title">Counsellor Response &amp; Follow-Up</h2></div>
          <span class="student-response-status"><?= htmlspecialchars($dashboardResponseStatus !== '' ? $dashboardResponseStatus : 'Response added', ENT_QUOTES, 'UTF-8') ?></span>
        </div>
        <h3>Counsellor Notes / Action Plan</h3>
        <p class="student-response-notes"><?= $dashboardResponseNotes !== '' ? nl2br(htmlspecialchars($dashboardResponseNotes, ENT_QUOTES, 'UTF-8')) : 'No notes or action plan have been added yet.' ?></p>
        <p><strong>Reviewed By:</strong> <?= htmlspecialchars($dashboardReviewedByName !== '' ? $dashboardReviewedByName : 'Not assigned', ENT_QUOTES, 'UTF-8') ?></p>
        <button type="button" class="dashboard-button btn-primary student-message-counsellor" data-open-chat <?= $dashboardReviewedById > 0 ? 'data-chat-contact-id="' . $dashboardReviewedById . '"' : '' ?>>Message Counsellor</button>
      </section>
    <?php endif; ?>
    <section class="student-dashboard-grid">
      <section class="student-profile dashboard-card">
        <div class="card-header">
          <div>
            <span class="card-tag">ACCOUNT</span>
            <h2 class="card-title">Your Profile</h2>
          </div>
        </div>
        <div class="student-profile-body">
          <div class="student-profile-portrait">
            <?php if ($profilePhoto !== ''): ?>
              <img src="<?= htmlspecialchars($profilePhoto, ENT_QUOTES, 'UTF-8') ?>" alt="<?= htmlspecialchars($name, ENT_QUOTES, 'UTF-8') ?>">
            <?php else: ?>
              <span class="student-profile-photo-placeholder"><?= htmlspecialchars(strtoupper(substr($name, 0, 1)), ENT_QUOTES, 'UTF-8') ?></span>
            <?php endif; ?>
            <span class="student-profile-status"><span class="student-profile-status-dot" aria-hidden="true"></span><?= htmlspecialchars((string) $profile['user_status'], ENT_QUOTES, 'UTF-8') ?></span>
          </div>
          <div class="student-profile-info">
            <h3 class="student-profile-name"><?= htmlspecialchars($name, ENT_QUOTES, 'UTF-8') ?></h3>
            <p class="student-profile-subtitle">Student &bull; Wellbeing Portal</p>
            <dl class="student-profile-details">
              <div><dt>EMAIL</dt><dd><?= htmlspecialchars($email, ENT_QUOTES, 'UTF-8') ?></dd></div>
              <div><dt>ADDRESS</dt><dd><?= htmlspecialchars($address, ENT_QUOTES, 'UTF-8') ?></dd></div>
              <div><dt>AGE / GENDER</dt><dd><?= htmlspecialchars($age, ENT_QUOTES, 'UTF-8') ?> / <?= htmlspecialchars($sex, ENT_QUOTES, 'UTF-8') ?></dd></div>
              <div><dt>CONTACT NO.</dt><dd><?= htmlspecialchars($contactNo, ENT_QUOTES, 'UTF-8') ?></dd></div>
            </dl>
            <p class="student-profile-welcome">We're glad you're here. Your wellbeing matters, and support is available whenever you need it.</p>
            <a href="user-update.php?user_id=<?= $userId ?>" class="dashboard-button btn-primary student-profile-edit">Edit Profile</a>
          </div>
        </div>
      </section>
      <div class="card dashboard-card showcase-card student-resources">
        <div class="card-header">
          <span class="card-tag">CARE & SUPPORT</span>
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
            <a href="book-an-appointment.php" class="quick-btn">
              <span class="qbtn-icon"><svg width="18" height="18" viewBox="0 0 24 24" fill="none"
                  stroke="currentColor" stroke-width="2" stroke-linecap="round" stroke-linejoin="round"
                  aria-hidden="true">
                  <rect x="3" y="4" width="18" height="18" rx="2" ry="2"></rect>
                  <line x1="16" y1="2" x2="16" y2="6"></line>
                  <line x1="8" y1="2" x2="8" y2="6"></line>
                  <line x1="3" y1="10" x2="21" y2="10"></line>
                </svg></span>
              <span class="qbtn-label">Book Appointment</span>
            </a>
            <a href="assessments.php" class="quick-btn">
              <span class="qbtn-icon"><svg width="18" height="18" viewBox="0 0 24 24" fill="none"
                  stroke="currentColor" stroke-width="2" stroke-linecap="round" stroke-linejoin="round"
                  aria-hidden="true">
                  <rect x="5" y="4" width="14" height="18" rx="2"></rect>
                  <path d="M9 4V3h6v1M8 11h8M8 15h8"></path>
                </svg></span>
              <span class="qbtn-label">Assessments</span>
            </a>
            <a href="user-update.php?user_id=<?= $userId ?>" class="quick-btn">
              <span class="qbtn-icon"><svg width="18" height="18" viewBox="0 0 24 24" fill="none"
                  stroke="currentColor" stroke-width="2" stroke-linecap="round" stroke-linejoin="round"
                  aria-hidden="true">
                  <path d="M11 4H4a2 2 0 0 0-2 2v14a2 2 0 0 0 2 2h14a2 2 0 0 0 2-2v-7"></path>
                  <path d="M18.5 2.5a2.121 2.121 0 0 1 3 3L12 15l-4 1 1-4 9.5-9.5z"></path>
                </svg></span>
              <span class="qbtn-label">Edit Profile</span>
            </a>
            <a href="student-homepage.php" class="quick-btn">
              <span class="qbtn-icon"><svg width="18" height="18" viewBox="0 0 24 24" fill="none"
                  stroke="currentColor" stroke-width="2" stroke-linecap="round" stroke-linejoin="round"
                  aria-hidden="true">
                  <rect x="3" y="3" width="7" height="7"></rect>
                  <rect x="14" y="3" width="7" height="7"></rect>
                  <rect x="14" y="14" width="7" height="7"></rect>
                  <rect x="3" y="14" width="7" height="7"></rect>
                </svg></span>
              <span class="qbtn-label">Home</span>
            </a>
          </div>
        </div>
      </div>
    </section>
  </main>
  <script src="../assets/js/sidebar.js" defer></script>
  <?php require_once __DIR__ . '/chat-widget.php'; renderFloatingChatWidget($conn); ?>
</body>
</html>
