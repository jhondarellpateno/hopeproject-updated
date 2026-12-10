<?php
include "mental-health-db.php";
session_start();
$portalRoleKey = strtolower(str_replace([' ', '-', '_'], '', (string) ($_SESSION['user_type'] ?? '')));
$portalHomePage = [
    'teacher' => 'teacher-homepage.php',
    'student' => 'student-homepage.php',
    'manager' => 'manager-homepage.php',
    'admin' => 'manager-homepage.php',
    'guidancecounsellor' => 'guidance-counsellor-homepage.php',
    'guidancecounselor' => 'guidance-counsellor-homepage.php'
][$portalRoleKey] ?? '../index.php';
if (!isset($_SESSION['user_id'])) {
    header("Location: mental-health-login.php");
    exit();
}
if ($portalRoleKey !== 'student') {
    header("Location: " . $portalHomePage);
    exit();
}

$userId = (int) $_SESSION['user_id'];
$createAppointments = $conn->query("CREATE TABLE IF NOT EXISTS appointments (
    appointment_id INT(11) NOT NULL AUTO_INCREMENT,
    user_id INT(11) NULL,
    guidance_id INT(11) NULL,
    concern VARCHAR(255) NOT NULL DEFAULT 'Counselling appointment request',
    reason TEXT NULL,
    appointmentdate DATETIME NULL,
    approval_status VARCHAR(50) NOT NULL DEFAULT 'Pending',
    student_id INT(11) NULL,
    counselor_id INT(11) NULL,
    appointment_date DATE NULL,
    appointment_time TIME NULL,
    status VARCHAR(50) NOT NULL DEFAULT 'Pending',
    date_created DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
    PRIMARY KEY (appointment_id)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4");
if ($createAppointments === false) {
    die('Unable to initialize appointments.');
}

$columnResult = $conn->query('SHOW COLUMNS FROM appointments');
if ($columnResult === false) {
    die('Unable to inspect appointment columns.');
}
$appointmentColumns = [];
while ($column = $columnResult->fetch_assoc()) {
    $appointmentColumns[$column['Field']] = strtolower((string) $column['Type']);
}
$columnResult->free();
$requiredAppointmentColumns = [
    'appointment_id' => 'INT(11) NOT NULL AUTO_INCREMENT UNIQUE',
    'user_id' => 'INT(11) NULL',
    'guidance_id' => 'INT(11) NULL',
    'concern' => "VARCHAR(255) NOT NULL DEFAULT 'Counselling appointment request'",
    'reason' => 'TEXT NULL',
    'appointmentdate' => 'DATETIME NULL',
    'approval_status' => "VARCHAR(50) NOT NULL DEFAULT 'Pending'",
    'student_id' => 'INT(11) NULL',
    'counselor_id' => 'INT(11) NULL',
    'appointment_date' => 'DATE NULL',
    'appointment_time' => 'TIME NULL',
    'status' => "VARCHAR(50) NOT NULL DEFAULT 'Pending'",
    'date_created' => 'DATETIME NULL'
];
foreach ($requiredAppointmentColumns as $columnName => $definition) {
    if (!isset($appointmentColumns[$columnName]) && !$conn->query("ALTER TABLE appointments ADD COLUMN `$columnName` $definition")) {
        die('Unable to update the appointment schema.');
    }
}
if (isset($appointmentColumns['approval_status']) && strpos($appointmentColumns['approval_status'], 'enum(') === 0
    && !$conn->query("ALTER TABLE appointments MODIFY approval_status VARCHAR(50) NOT NULL DEFAULT 'Pending'")) {
    die('Unable to allow cancelled appointment status.');
}

$profileQuery = $conn->prepare('SELECT name, profilepic FROM users WHERE user_id = ? LIMIT 1');
if ($profileQuery === false) {
    die('Unable to prepare your profile lookup.');
}
$profileQuery->bind_param('i', $userId);
if (!$profileQuery->execute()) {
    die('Unable to load your profile.');
}
$studentProfile = $profileQuery->get_result()->fetch_assoc();
$profileQuery->close();
if (!$studentProfile) {
    header("Location: mental-health-login.php");
    exit();
}

$manager_name = (string) $studentProfile['name'];
$sidebar_role = 'Student';
$has_profilepic = false;
$profilepic_src = '';
$imageInfo = finfo_open(FILEINFO_MIME_TYPE);
if (!empty($studentProfile['profilepic']) && $imageInfo) {
    $mime = finfo_buffer($imageInfo, $studentProfile['profilepic']);
    if ($mime && strpos($mime, 'image/') === 0) {
        $has_profilepic = true;
        $profilepic_src = 'data:' . $mime . ';base64,' . base64_encode($studentProfile['profilepic']);
    }
}

$escape = static function ($value) {
    return htmlspecialchars((string) $value, ENT_QUOTES, 'UTF-8');
};
$timeSlots = [
    '08:30:00' => '8:30 AM',
    '09:30:00' => '9:30 AM',
    '10:30:00' => '10:30 AM',
    '13:30:00' => '1:30 PM',
    '14:30:00' => '2:30 PM',
    '15:30:00' => '3:30 PM',
    '16:30:00' => '4:30 PM'
];
if (empty($_SESSION['appointment_booking_csrf'])) {
    $_SESSION['appointment_booking_csrf'] = bin2hex(random_bytes(32));
}
$bookingValues = [
    'counselor_id' => 0,
    'counselor_name' => '',
    'date' => '',
    'time' => '',
    'reason' => ''
];
$bookingError = '';
$bookingModalOpen = false;

$postedAction = $_POST['appointment_action'] ?? '';
if ($_SERVER['REQUEST_METHOD'] === 'POST' && is_string($postedAction) && in_array($postedAction, ['book', 'cancel'], true)) {
    $token = $_POST['csrf_token'] ?? '';
    if (!is_string($token) || !hash_equals($_SESSION['appointment_booking_csrf'], $token)) {
        http_response_code(403);
        $bookingError = 'Your request could not be verified. Refresh the page and try again.';
    } elseif ($postedAction === 'cancel') {
        $postedAppointmentId = $_POST['appointment_id'] ?? null;
        $appointmentId = filter_var(is_scalar($postedAppointmentId) ? $postedAppointmentId : null, FILTER_VALIDATE_INT);
        if ($appointmentId === false || $appointmentId < 1) {
            $bookingError = 'Choose a valid appointment to cancel.';
        } else {
            $cancelStatement = $conn->prepare("UPDATE appointments
                SET status = 'Cancelled', approval_status = 'Cancelled'
                WHERE appointment_id = ? AND COALESCE(student_id, user_id) = ?
                AND status = 'Pending' AND approval_status = 'Pending'");
            if ($cancelStatement === false) {
                die('Unable to prepare the appointment cancellation.');
            }
            $cancelStatement->bind_param('ii', $appointmentId, $userId);
            if (!$cancelStatement->execute()) {
                die('Unable to cancel the appointment.');
            }
            $wasCancelled = $cancelStatement->affected_rows === 1;
            $cancelStatement->close();
            if (!$wasCancelled) {
                $bookingError = 'Only your pending appointments can be cancelled.';
            } else {
                require_once __DIR__ . '/activity-log-schema.php';
                logActivity($conn, $userId, $manager_name, 'Student', 'Appointment Cancelled', 'Cancelled appointment #' . $appointmentId . '.');
                $_SESSION['appointment_booking_message'] = 'Your pending appointment request was cancelled.';
                header('Location: book-an-appointment.php');
                exit();
            }
        }
    } else {
        $bookingModalOpen = true;
        $postedCounselorId = $_POST['counselor_id'] ?? null;
        $counselorId = filter_var(is_scalar($postedCounselorId) ? $postedCounselorId : null, FILTER_VALIDATE_INT);
        $bookingValues['counselor_id'] = $counselorId === false ? 0 : (int) $counselorId;
        $postedDate = $_POST['appointment_date'] ?? '';
        $postedTime = $_POST['appointment_time'] ?? '';
        $postedReason = $_POST['reason'] ?? '';
        $bookingValues['date'] = is_string($postedDate) ? trim($postedDate) : '';
        $bookingValues['time'] = is_string($postedTime) ? $postedTime : '';
        $bookingValues['reason'] = is_string($postedReason) ? trim($postedReason) : '';

        $selectedCounselor = null;
        if ($bookingValues['counselor_id'] > 0) {
            $counselorStatement = $conn->prepare("SELECT user_id, name FROM users
                WHERE user_id = ?
                AND LOWER(REPLACE(REPLACE(REPLACE(user_type, ' ', ''), '-', ''), '_', '')) IN ('guidancecounsellor', 'guidancecounselor')
                AND LOWER(user_status) = 'approved'
                LIMIT 1");
            if ($counselorStatement === false) {
                die('Unable to prepare the counsellor lookup.');
            }
            $counselorStatement->bind_param('i', $bookingValues['counselor_id']);
            if (!$counselorStatement->execute()) {
                die('Unable to verify the selected counsellor.');
            }
            $selectedCounselor = $counselorStatement->get_result()->fetch_assoc();
            $counselorStatement->close();
        }
        if (!$selectedCounselor) {
            $bookingError = 'Select an approved Guidance Counsellor before booking.';
        } else {
            $bookingValues['counselor_id'] = (int) $selectedCounselor['user_id'];
            $bookingValues['counselor_name'] = (string) $selectedCounselor['name'];
            $dateParts = [];
            $hasValidDate = preg_match('/^(\d{4})-(\d{2})-(\d{2})$/D', $bookingValues['date'], $dateParts)
                && checkdate((int) $dateParts[2], (int) $dateParts[3], (int) $dateParts[1]);
            if (!$hasValidDate || $bookingValues['date'] < date('Y-m-d')) {
                $bookingError = 'Choose a valid appointment date that is today or later.';
            } elseif (!isset($timeSlots[$bookingValues['time']])) {
                $bookingError = 'Choose one of the available appointment time slots.';
            } elseif ($bookingValues['reason'] === '' || strlen($bookingValues['reason']) > 2000) {
                $bookingError = 'Enter a reason of 1 to 2,000 characters for your appointment.';
            }
        }

        if ($bookingError === '') {
            $appointmentDateTime = $bookingValues['date'] . ' ' . $bookingValues['time'];
            $concern = 'Counselling appointment request';
            $insertStatement = $conn->prepare("INSERT INTO appointments
                (user_id, guidance_id, concern, reason, appointmentdate, approval_status,
                 student_id, counselor_id, appointment_date, appointment_time, status)
                VALUES (?, ?, ?, ?, ?, 'Pending', ?, ?, ?, ?, 'Pending')");
            if ($insertStatement === false) {
                die('Unable to prepare the appointment request.');
            }
            $insertStatement->bind_param(
                'iisssiiss',
                $userId,
                $bookingValues['counselor_id'],
                $concern,
                $bookingValues['reason'],
                $appointmentDateTime,
                $userId,
                $bookingValues['counselor_id'],
                $bookingValues['date'],
                $bookingValues['time']
            );
            if (!$insertStatement->execute()) {
                $insertStatement->close();
                die('Unable to submit the appointment request.');
            }
            $appointmentId = (int) $insertStatement->insert_id;
            $insertStatement->close();
            require_once __DIR__ . '/activity-log-schema.php';
            logActivity(
                $conn,
                $userId,
                $manager_name,
                'Student',
                'Appointment Requested',
                'Requested an appointment with ' . $bookingValues['counselor_name'] . ' for ' . $bookingValues['date'] . ' ' . $timeSlots[$bookingValues['time']] . ' (appointment #' . $appointmentId . ').'
            );
            $_SESSION['appointment_booking_message'] = 'Your appointment request with ' . $bookingValues['counselor_name'] . ' was submitted and is pending review.';
            $_SESSION['appointment_booking_animation'] = true;
            header('Location: book-an-appointment.php');
            exit();
        }
    }
}

$bookingMessage = (string) ($_SESSION['appointment_booking_message'] ?? '');
$bookingSuccessAnimation = !empty($_SESSION['appointment_booking_animation']);
unset($_SESSION['appointment_booking_message'], $_SESSION['appointment_booking_animation']);

$counselorStatement = $conn->prepare("SELECT user_id, name, age, sex, profilepic
    FROM users
    WHERE LOWER(REPLACE(REPLACE(REPLACE(user_type, ' ', ''), '-', ''), '_', '')) IN ('guidancecounsellor', 'guidancecounselor')
    AND LOWER(user_status) = 'approved'
    ORDER BY name ASC");
if ($counselorStatement === false) {
    die('Unable to prepare the counsellor directory.');
}
if (!$counselorStatement->execute()) {
    die('Unable to load the counsellor directory.');
}
$guidanceCounsellors = $counselorStatement->get_result();
$counsellorCount = $guidanceCounsellors->num_rows;

$appointmentsStatement = $conn->prepare("SELECT a.appointment_id, a.user_id, a.student_id, a.concern,
        a.appointment_date, a.appointment_time, a.appointmentdate, a.approval_status, a.status, a.reason,
        counsellor.name AS counselor_name
    FROM appointments AS a
    LEFT JOIN users AS counsellor ON counsellor.user_id = COALESCE(a.counselor_id, a.guidance_id)
    WHERE a.user_id = ? OR a.student_id = ?
    ORDER BY COALESCE(a.appointmentdate, TIMESTAMP(a.appointment_date, a.appointment_time)) DESC, a.appointment_id DESC");
if ($appointmentsStatement === false) {
    die('Unable to prepare your appointment list.');
}
$appointmentsStatement->bind_param('ii', $userId, $userId);
if (!$appointmentsStatement->execute()) {
    die('Unable to load your appointments.');
}
$scheduledAppointments = $appointmentsStatement->get_result();
?>
<!DOCTYPE html>
<html lang="en">

<head>
    <meta charset="UTF-8">
    <meta name="viewport" content="width=device-width, initial-scale=1.0">
    <title>Book an Appointment - H.O.P.E.</title>
<link rel="stylesheet" href="../assets/css/book-an-appointment.css">
</head>

<body class="dashboard-page">
    <?php
    $pending_count = $pending_count ?? 0;
    $user_id2 = $user_id2 ?? ($_SESSION['user_id'] ?? 0);
    ?>
    <aside class="sidebar">
        <div class="sidebar-brand">
            <a href="<?= htmlspecialchars($portalHomePage, ENT_QUOTES) ?>" class="brand-link">
                <img src="../images/hope-logo.png" alt="H.O.P.E. Logo" class="sidebar-logo">
            </a>
        </div>

        <div class="sidebar-user">
            <div class="user-avatar-sm">
                <?php if (!empty($has_profilepic)): ?>
                    <img src="<?= htmlspecialchars($profilepic_src, ENT_QUOTES, 'UTF-8') ?>" alt="<?= htmlspecialchars($manager_name, ENT_QUOTES, 'UTF-8') ?>">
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
                        <svg class="nav-icon" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2"
                            stroke-linecap="round" stroke-linejoin="round">
                            <rect x="3" y="3" width="7" height="7"></rect>
                            <rect x="14" y="3" width="7" height="7"></rect>
                            <rect x="14" y="14" width="7" height="7"></rect>
                            <rect x="3" y="14" width="7" height="7"></rect>
                        </svg>
                        <span>Dashboard</span>
                    </a>
                </li>
                <li>
                    <a href="book-an-appointment.php" class="nav-item active" aria-current="page">
                        <svg class="nav-icon" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2" stroke-linecap="round" stroke-linejoin="round" aria-hidden="true">
                            <rect x="3" y="4" width="18" height="18" rx="2" ry="2"></rect>
                            <line x1="16" y1="2" x2="16" y2="6"></line>
                            <line x1="8" y1="2" x2="8" y2="6"></line>
                            <line x1="3" y1="10" x2="21" y2="10"></line>
                        </svg>
                        <span>Book Appointment</span>
                    </a>
                </li>
                <li>
                    <a href="assessments.php" class="nav-item">
                        <svg class="nav-icon" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2" stroke-linecap="round" stroke-linejoin="round" aria-hidden="true"><rect x="5" y="4" width="14" height="18" rx="2"></rect><path d="M9 4V3h6v1M8 11h8M8 15h8"></path></svg>
                        <span>Assessments</span>
                    </a>
                </li>
            </ul>

            <span class="nav-section-title">ACCOUNT</span>
            <ul class="nav-list">
                <li>
                    <a href="user-update.php?user_id=<?= (int) $_SESSION['user_id'] ?>" class="nav-item">
                        <svg class="nav-icon" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2"
                            stroke-linecap="round" stroke-linejoin="round">
                            <path d="M11 4H4a2 2 0 0 0-2 2v14a2 2 0 0 0 2 2h14a2 2 0 0 0 2-2v-7"></path>
                            <path d="M18.5 2.5a2.121 2.121 0 0 1 3 3L12 15l-4 1 1-4 9.5-9.5z"></path>
                        </svg>
                        <span>Edit Profile</span>
                    </a>
                </li>
                <li>
                    <a href="logout.php" class="nav-item nav-logout">
                        <svg class="nav-icon" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2"
                            stroke-linecap="round" stroke-linejoin="round">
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
                <span class="header-badge">APPOINTMENTS</span>
                <h1 class="header-title">Guidance Counsellors</h1>
                <p class="header-subtitle">Find an approved guidance counsellor and book your appointment.</p>
            </div>
        </header>
        <?php if ($bookingMessage !== ''): ?>
            <div class="booking-feedback booking-feedback-success<?= $bookingSuccessAnimation ? ' booking-success-animated' : '' ?>" role="status"><?php if ($bookingSuccessAnimation): ?><svg class="booking-success-icon" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2.5" stroke-linecap="round" stroke-linejoin="round" aria-hidden="true"><path d="m5 12 4 4L19 6"></path></svg><?php endif; ?><?= $escape($bookingMessage) ?></div>
        <?php endif; ?>
        <?php if ($bookingError !== ''): ?>
            <div class="booking-feedback booking-feedback-error" role="alert"><?= $escape($bookingError) ?></div>
        <?php endif; ?>
        <section class="page-section">
            <div class="search-card search-toolbar directory-search">
                <label for="counsellor-search">Search guidance counsellors</label>
                <input id="counsellor-search" type="search" class="search1 portal-search-input" data-counsellor-search placeholder="Search by name, age, or sex" autocomplete="off">
                <p class="search-results-count" data-counsellor-count aria-live="polite"></p>
            </div>
            <div class="counsellorcontainer counsellor-directory-grid">
                <?php while ($counselor = $guidanceCounsellors->fetch_assoc()): ?>
                    <?php
                    $counselorName = (string) $counselor['name'];
                    $counselorAge = trim((string) ($counselor['age'] ?? ''));
                    $counselorSex = trim((string) ($counselor['sex'] ?? ''));
                    $hasCounselorPhoto = false;
                    $counselorPhoto = '';
                    if (!empty($counselor['profilepic']) && $imageInfo) {
                        $photoMime = finfo_buffer($imageInfo, $counselor['profilepic']);
                        if ($photoMime && strpos($photoMime, 'image/') === 0) {
                            $hasCounselorPhoto = true;
                            $counselorPhoto = 'data:' . $photoMime . ';base64,' . base64_encode($counselor['profilepic']);
                        }
                    }
                    ?>
                    <article class="counsellorprofile" data-counsellor-card data-counsellor-search-value="<?= $escape($counselorName . ' ' . $counselorAge . ' ' . $counselorSex) ?>">
                        <div class="counsellor-avatar">
                            <?php if ($hasCounselorPhoto): ?>
                                <img src="<?= $escape($counselorPhoto) ?>" alt="<?= $escape($counselorName) ?>">
                            <?php else: ?>
                                <span class="counsellor-avatar-placeholder" aria-hidden="true"><?= $escape(strtoupper(substr($counselorName, 0, 1))) ?></span>
                            <?php endif; ?>
                        </div>
                        <h2 class="counsellor-name"><?= $escape($counselorName) ?></h2>
                        <div class="counsellor-meta">
                            <span class="counsellor-role-pill">Guidance Counsellor</span>
                            <span class="counsellor-meta-detail">Age <?= $counselorAge !== '' ? $escape($counselorAge) : '—' ?> &bull; <?= $counselorSex !== '' ? $escape($counselorSex) : 'Not specified' ?></span>
                        </div>
                        <button type="button" class="bookanappointment" data-book-appointment data-counselor-id="<?= (int) $counselor['user_id'] ?>" data-counselor-name="<?= $escape($counselorName) ?>">Book an Appointment</button>
                    </article>
                <?php endwhile; ?>
                <?php $counselorStatement->close(); ?>
                <p class="counsellor-empty-state" data-counsellor-empty <?= $counsellorCount > 0 ? 'hidden' : '' ?>>No approved Guidance Counsellors match your search.</p>
            </div>
        </section>
        <section class="page-section scheduled-appointments-section" aria-labelledby="scheduled-appointments-title">
            <div class="scheduled-appointments-heading">
                <div>
                    <span class="header-badge">YOUR BOOKINGS</span>
                    <h2 id="scheduled-appointments-title">My Scheduled Appointments</h2>
                </div>
            </div>
            <div class="scheduled-appointments-list">
                <?php if ($scheduledAppointments->num_rows === 0): ?>
                    <p class="scheduled-appointments-empty">You do not have any appointment requests yet.</p>
                <?php else: ?>
                    <?php while ($appointment = $scheduledAppointments->fetch_assoc()): ?>
                        <?php
                        $rawStatus = (string) ($appointment['status'] ?? '');
                        $displayStatus = in_array(strtolower($rawStatus), ['cancelled', 'completed'], true)
                            ? ucfirst(strtolower($rawStatus))
                            : (string) ($appointment['approval_status'] ?: ($rawStatus !== '' ? $rawStatus : 'Pending'));
                        $statusClass = strtolower(str_replace(' ', '-', $displayStatus));
                        $appointmentDate = (string) ($appointment['appointment_date'] ?: substr((string) $appointment['appointmentdate'], 0, 10));
                        $appointmentTime = (string) ($appointment['appointment_time'] ?: substr((string) $appointment['appointmentdate'], 11));
                        $timeValue = $appointmentTime !== '' ? strtotime($appointmentTime) : false;
                        $timeLabel = $timeValue === false ? 'Time to be confirmed' : date('g:i A', $timeValue);
                        $appointmentConcern = trim((string) ($appointment['concern'] ?? ''));
                        $isCounsellorFollowUp = strcasecmp($appointmentConcern, 'Counsellor Follow-Up') === 0;
                        $appointmentTimestamp = !empty($appointment['appointmentdate'])
                            ? strtotime((string) $appointment['appointmentdate'])
                            : strtotime($appointmentDate . ' ' . $appointmentTime);
                        $isUpcomingCounsellorFollowUp = $isCounsellorFollowUp
                            && $displayStatus === 'Approved'
                            && $appointmentTimestamp !== false
                            && $appointmentTimestamp >= time();
                        ?>
                        <article class="scheduled-appointment-card<?= $isUpcomingCounsellorFollowUp ? ' is-counsellor-follow-up' : '' ?>">
                            <?php if ($isUpcomingCounsellorFollowUp): ?><span class="scheduled-follow-up-badge">Counsellor Scheduled Follow-Up</span><?php endif; ?>
                            <div class="scheduled-appointment-details">
                                <h3><?= $escape($appointment['counselor_name'] ?? 'Guidance Counsellor') ?></h3>
                                <p><?= $escape($appointmentDate) ?> &bull; <?= $escape($timeLabel) ?></p>
                                <?php if ((string) ($appointment['reason'] ?? '') !== ''): ?>
                                    <p class="scheduled-appointment-reason"><?= $escape($appointment['reason']) ?></p>
                                <?php endif; ?>
                            </div>
                            <div class="scheduled-appointment-actions">
                                <span class="appointment-status appointment-status-<?= $escape($statusClass) ?>"><?= $escape($displayStatus) ?></span>
                                <?php if ($displayStatus === 'Pending'): ?>
                                    <form method="post" class="cancel-appointment-form">
                                        <input type="hidden" name="csrf_token" value="<?= $escape($_SESSION['appointment_booking_csrf']) ?>">
                                        <input type="hidden" name="appointment_action" value="cancel">
                                        <input type="hidden" name="appointment_id" value="<?= (int) $appointment['appointment_id'] ?>">
                                        <button type="submit" class="cancel-appointment-button">Cancel Request</button>
                                    </form>
                                <?php endif; ?>
                            </div>
                        </article>
                    <?php endwhile; ?>
                <?php endif; ?>
            </div>
        </section>
        <?php $appointmentsStatement->close(); ?>
        <dialog class="booking-modal" data-booking-modal data-open-on-load="<?= $bookingModalOpen && $bookingValues['counselor_name'] !== '' ? 'true' : 'false' ?>" aria-labelledby="booking-modal-title">
            <form method="post" class="booking-modal-form">
                <input type="hidden" name="csrf_token" value="<?= $escape($_SESSION['appointment_booking_csrf']) ?>">
                <input type="hidden" name="appointment_action" value="book">
                <input type="hidden" name="counselor_id" value="<?= (int) $bookingValues['counselor_id'] ?>" data-booking-counselor-id>
                <div class="booking-modal-heading">
                    <div>
                        <span class="header-badge">APPOINTMENT REQUEST</span>
                        <h2 id="booking-modal-title">Book an Appointment</h2>
                    </div>
                </div>
                <p class="booking-selected-counselor">Guidance Counsellor: <strong data-selected-counselor><?= $escape($bookingValues['counselor_name']) ?></strong></p>
                <div class="booking-modal-field">
                    <label for="booking-date">Preferred Date</label>
                    <input id="booking-date" type="date" name="appointment_date" min="<?= date('Y-m-d') ?>" value="<?= $escape($bookingValues['date']) ?>" required>
                </div>
                <div class="booking-modal-field">
                    <label for="booking-time">Preferred Time Slot</label>
                    <select id="booking-time" name="appointment_time" required>
                        <option value="">Select a time slot</option>
                        <?php foreach ($timeSlots as $timeValue => $timeLabel): ?>
                            <option value="<?= $escape($timeValue) ?>" <?= $bookingValues['time'] === $timeValue ? 'selected' : '' ?>><?= $escape($timeLabel) ?></option>
                        <?php endforeach; ?>
                    </select>
                </div>
                <div class="booking-modal-field">
                    <label for="booking-reason">Reason / Concern</label>
                    <textarea id="booking-reason" name="reason" rows="4" maxlength="2000" placeholder="Briefly describe what you would like to discuss." required><?= $escape($bookingValues['reason']) ?></textarea>
                </div>
                <div class="booking-modal-actions">
                    <button type="button" class="booking-cancel-button" data-close-booking>Cancel</button>
                    <button type="submit" class="booking-confirm-button">Confirm Booking</button>
                </div>
            </form>
        </dialog>
    </main>
    <script src="../assets/js/animations.js" defer></script>
    <script src="../assets/js/sidebar.js" defer></script>
    <script src="../assets/js/book-an-appointment.js" defer></script>
    <?php require_once __DIR__ . '/chat-widget.php'; renderFloatingChatWidget($conn); ?>
</body>

</html>