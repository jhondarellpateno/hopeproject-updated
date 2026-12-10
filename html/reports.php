<?php 
    include "mental-health-db.php";
    session_start();
    if(!isset($_SESSION['user_id'])){
        header("Location: ../index.php");
        exit();
    }
    $roleKey = strtolower(preg_replace('/[^a-z]/i', '', (string) ($_SESSION['user_type'] ?? '')));
    $portalHomePage = [
        'teacher' => 'teacher-homepage.php',
        'student' => 'student-homepage.php',
        'superadmin' => 'super-admin-dashboard.php',
        'manager' => 'manager-homepage.php',
        'admin' => 'manager-homepage.php',
        'guidancecounsellor' => 'guidance-counsellor-homepage.php',
        'guidancecounselor' => 'guidance-counsellor-homepage.php',
        'guidance' => 'guidance-counsellor-homepage.php',
        'counselor' => 'guidance-counsellor-homepage.php',
        'counsellor' => 'guidance-counsellor-homepage.php'
    ][$roleKey] ?? '../index.php';
    if(!in_array($roleKey, ['manager','admin','superadmin','teacher','guidance','counselor','counsellor','guidancecounsellor','guidancecounselor'], true)){
        header("Location: " . $portalHomePage);
        exit();
    }
    $isTeacher = ($roleKey === 'teacher');
    $isCounsellor = in_array($roleKey, ['guidance','counselor','counsellor','guidancecounsellor','guidancecounselor'], true);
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
    if (in_array($roleKey, ['manager','admin','superadmin'], true)) {
        $pending_q = mysqli_query($conn, "SELECT COUNT(*) as cnt FROM users WHERE user_status = 'Pending' OR user_type = 'PENDING'");
        $pending_count = $pending_q ? (int)(mysqli_fetch_assoc($pending_q)['cnt'] ?? 0) : 0;
    }
    $manager_name = $sidebar_name; // for existing template refs

    require_once __DIR__ . '/intake-assessment-schema.php';
    ensureIntakeAssessmentsTable($conn);
    require_once __DIR__ . '/teacher-report-schema.php';
    ensureTeacherReportsTable($conn);
    $assessmentCsrfToken = $_SESSION['assessment_record_csrf'] ?? '';
    if (!is_string($assessmentCsrfToken) || $assessmentCsrfToken === '') {
        $assessmentCsrfToken = bin2hex(random_bytes(32));
        $_SESSION['assessment_record_csrf'] = $assessmentCsrfToken;
    }
    $assessmentRecordMessage = $_SESSION['assessment_record_message'] ?? '';
    unset($_SESSION['assessment_record_message']);
    $assessmentRecordError = '';
    $followUpStatuses = ['Pending Review', 'Reached Out / Comfort Check-In', 'Scheduled 1-on-1 Session', 'Ongoing Support', 'Resolved'];
    $teacherReferralStatuses = ['Pending Review', 'Acknowledged', 'Counseling Scheduled', 'Resolved'];
    $teacherConcernCategories = [
        'Academic / Attendance Drop',
        'Emotional Distress / Withdrawal',
        'Behavioral Change',
        'Peer / Bullying Issue',
        'Urgent Safety / Self-Harm Concern'
    ];
    $teacherUrgencyLevels = ['Routine', 'Priority', 'Urgent'];
    $teacherReportCsrfToken = $_SESSION['teacher_report_csrf'] ?? '';
    if (!is_string($teacherReportCsrfToken) || $teacherReportCsrfToken === '') {
        $teacherReportCsrfToken = bin2hex(random_bytes(32));
        $_SESSION['teacher_report_csrf'] = $teacherReportCsrfToken;
    }
    $teacherReportMessage = $_SESSION['teacher_report_message'] ?? '';
    unset($_SESSION['teacher_report_message']);
    $teacherReferralMessage = $_SESSION['teacher_referral_message'] ?? '';
    unset($_SESSION['teacher_referral_message']);
    $teacherReportError = '';
    $teacherReportForm = [
        'student_id' => isset($_GET['student_id']) ? (int) $_GET['student_id'] : 0,
        'concern_category' => '',
        'urgency_level' => '',
        'observation_details' => ''
    ];
    $teacherStudents = null;
    $myTeacherReports = null;
    $teacherReferrals = null;

    if ($_SERVER['REQUEST_METHOD'] === 'POST' && $isTeacher && isset($_POST['teacher_report_action'])) {
        $submittedToken = $_POST['csrf_token'] ?? '';
        if (!is_string($submittedToken) || !hash_equals($teacherReportCsrfToken, $submittedToken)) {
            http_response_code(403);
            exit('Invalid request token.');
        }

        $teacherReportForm = [
            'student_id' => filter_var($_POST['student_id'] ?? null, FILTER_VALIDATE_INT) ?: 0,
            'concern_category' => (string) ($_POST['concern_category'] ?? ''),
            'urgency_level' => (string) ($_POST['urgency_level'] ?? ''),
            'observation_details' => trim((string) ($_POST['observation_details'] ?? ''))
        ];
        $studentId = filter_var($_POST['student_id'] ?? null, FILTER_VALIDATE_INT);
        $studentName = '';
        if ($studentId === false || $studentId < 1
            || !in_array($teacherReportForm['concern_category'], $teacherConcernCategories, true)
            || !in_array($teacherReportForm['urgency_level'], $teacherUrgencyLevels, true)
            || $teacherReportForm['observation_details'] === ''
            || strlen($teacherReportForm['observation_details']) > 10000) {
            $teacherReportError = 'Choose a student, category, and urgency, then enter observed behavior and details (up to 10,000 characters).';
        } else {
            $studentStatement = $conn->prepare("SELECT name FROM users WHERE user_id = ? AND user_type = 'Student' LIMIT 1");
            if ($studentStatement === false) {
                die('Unable to prepare the selected student lookup.');
            }
            $studentStatement->bind_param('i', $studentId);
            if (!$studentStatement->execute()) {
                die('Unable to load the selected student.');
            }
            $selectedStudent = $studentStatement->get_result()->fetch_assoc();
            $studentStatement->close();
            if (!$selectedStudent) {
                $teacherReportError = 'The selected student is not available for a referral.';
            } else {
                $studentName = (string) $selectedStudent['name'];
                require_once __DIR__ . '/activity-log-schema.php';
                ensureActivityLogsTable($conn);
                if (!$conn->begin_transaction()) {
                    die('Unable to start the referral submission.');
                }

                $insertReport = $conn->prepare('INSERT INTO teacher_reports
                    (teacher_id, teacher_name, student_id, student_name, concern_category, urgency_level, observation_details)
                    VALUES (?, ?, ?, ?, ?, ?, ?)');
                if ($insertReport === false) {
                    $conn->rollback();
                    die('Unable to prepare the teacher referral.');
                }
                $teacherName = (string) $sidebar_name;
                $insertReport->bind_param(
                    'isissss',
                    $user_id2,
                    $teacherName,
                    $studentId,
                    $studentName,
                    $teacherReportForm['concern_category'],
                    $teacherReportForm['urgency_level'],
                    $teacherReportForm['observation_details']
                );
                if (!$insertReport->execute()) {
                    $insertReport->close();
                    $conn->rollback();
                    die('Unable to submit the teacher referral.');
                }
                $insertReport->close();
                $teacherReportId = (int) $conn->insert_id;
                $alertLevel = in_array($teacherReportForm['urgency_level'], ['Urgent', 'Priority'], true) ? 'HIGH PRIORITY' : 'Standard';
                $notificationSummary = 'Teacher referral (' . $teacherReportForm['urgency_level'] . '): '
                    . $teacherReportForm['concern_category'] . ' reported by ' . $teacherName . '.';
                $insertNotification = $conn->prepare('INSERT INTO counselor_notifications
                    (assessment_id, teacher_report_id, student_id, student_name, alert_level, summary)
                    VALUES (NULL, ?, ?, ?, ?, ?)');
                if ($insertNotification === false) {
                    $conn->rollback();
                    die('Unable to prepare the counsellor referral notification.');
                }
                $insertNotification->bind_param('iisss', $teacherReportId, $studentId, $studentName, $alertLevel, $notificationSummary);
                if (!$insertNotification->execute()) {
                    $insertNotification->close();
                    $conn->rollback();
                    die('Unable to create the counsellor referral notification.');
                }
                $insertNotification->close();
                if (!logActivity(
                    $conn,
                    $user_id2,
                    $teacherName,
                    'Teacher',
                    'Student Referral Submitted',
                    'Submitted a ' . $teacherReportForm['urgency_level'] . ' referral for student #' . $studentId . '.'
                )) {
                    $conn->rollback();
                    die('Unable to record the referral in the activity log.');
                }
                if (!$conn->commit()) {
                    die('Unable to complete the teacher referral.');
                }

                $_SESSION['teacher_report_message'] = 'Your student concern report was sent to the Guidance Counsellor.';
                header('Location: reports.php#submit-referral');
                exit();
            }
        }
    }

    if ($_SERVER['REQUEST_METHOD'] === 'POST' && $isCounsellor && isset($_POST['teacher_referral_action'])) {
        $submittedToken = $_POST['csrf_token'] ?? '';
        if (!is_string($submittedToken) || !hash_equals($teacherReportCsrfToken, $submittedToken)) {
            http_response_code(403);
            exit('Invalid request token.');
        }
        $reportId = filter_var($_POST['report_id'] ?? null, FILTER_VALIDATE_INT);
        $referralStatus = (string) ($_POST['status'] ?? '');
        $counselorNotes = trim((string) ($_POST['counselor_notes'] ?? ''));
        if ($reportId === false || $reportId < 1
            || !in_array($referralStatus, $teacherReferralStatuses, true)
            || strlen($counselorNotes) > 60000) {
            http_response_code(400);
            exit('Enter a valid referral status and response note.');
        }
        require_once __DIR__ . '/activity-log-schema.php';
        ensureActivityLogsTable($conn);
        if (!$conn->begin_transaction()) {
            die('Unable to start the referral update.');
        }
        $updateReferral = $conn->prepare('UPDATE teacher_reports SET status = ?, counselor_notes = ? WHERE report_id = ?');
        if ($updateReferral === false) {
            $conn->rollback();
            die('Unable to prepare the referral update.');
        }
        $updateReferral->bind_param('ssi', $referralStatus, $counselorNotes, $reportId);
        if (!$updateReferral->execute()) {
            $updateReferral->close();
            $conn->rollback();
            die('Unable to save the referral response.');
        }
        $updatedRows = $updateReferral->affected_rows;
        $updateReferral->close();
        if ($updatedRows === 0) {
            $existsStatement = $conn->prepare('SELECT report_id FROM teacher_reports WHERE report_id = ? LIMIT 1');
            if ($existsStatement === false) {
                $conn->rollback();
                die('Unable to verify the referral update.');
            }
            $existsStatement->bind_param('i', $reportId);
            if (!$existsStatement->execute()) {
                $existsStatement->close();
                $conn->rollback();
                die('Unable to verify the referral update.');
            }
            $referralExists = $existsStatement->get_result()->num_rows > 0;
            $existsStatement->close();
            if (!$referralExists) {
                $conn->rollback();
                http_response_code(404);
                exit('The teacher referral could not be found.');
            }
        }
        $readReferralNotification = $conn->prepare('UPDATE counselor_notifications SET is_read = 1 WHERE teacher_report_id = ?');
        if ($readReferralNotification === false) {
            $conn->rollback();
            die('Unable to prepare the referral notification update.');
        }
        $readReferralNotification->bind_param('i', $reportId);
        if (!$readReferralNotification->execute()) {
            $readReferralNotification->close();
            $conn->rollback();
            die('Unable to update the referral notification.');
        }
        $readReferralNotification->close();
        if (!logActivity(
            $conn,
            $user_id2,
            $sidebar_name,
            $sidebar_role,
            'Teacher Referral Reviewed',
            'Updated referral #' . $reportId . ' to ' . $referralStatus . '.'
        )) {
            $conn->rollback();
            die('Unable to record the referral response in the activity log.');
        }
        if (!$conn->commit()) {
            die('Unable to complete the referral update.');
        }
        $_SESSION['teacher_referral_message'] = 'The teacher referral response was saved.';
        header('Location: reports.php?tab=teacher_referrals#teacher-referrals');
        exit();
    }

    if ($isTeacher) {
        $teacherStudents = $conn->query("SELECT user_id, name FROM users WHERE user_type = 'Student' ORDER BY name");
        if ($teacherStudents === false) {
            die('Unable to load students for referral.');
        }
        $myTeacherReports = $conn->prepare('SELECT report_id, student_name, concern_category, urgency_level, status, counselor_notes, created_at
            FROM teacher_reports WHERE teacher_id = ? ORDER BY created_at DESC, report_id DESC');
        if ($myTeacherReports === false) {
            die('Unable to prepare your referral history.');
        }
        $myTeacherReports->bind_param('i', $user_id2);
        if (!$myTeacherReports->execute()) {
            die('Unable to load your referral history.');
        }
        $myTeacherReports = $myTeacherReports->get_result();
    }
    if ($isCounsellor) {
        $unreadTeacherReferralCountResult = $conn->query('SELECT COUNT(*) AS unread_count FROM counselor_notifications
            WHERE is_read = 0 AND teacher_report_id IS NOT NULL');
        if ($unreadTeacherReferralCountResult === false) {
            die('Unable to count new teacher referrals.');
        }
        $unreadTeacherReferralCount = (int) ($unreadTeacherReferralCountResult->fetch_assoc()['unread_count'] ?? 0);
        $teacherReferrals = $conn->query('SELECT report_id, teacher_name, student_name, concern_category, urgency_level,
            observation_details, status, counselor_notes, created_at
            FROM teacher_reports ORDER BY created_at DESC, report_id DESC');
        if ($teacherReferrals === false) {
            die('Unable to load teacher referrals.');
        }
    }

    if ($_SERVER['REQUEST_METHOD'] === 'POST' && $isCounsellor && isset($_POST['assessment_record_action'])) {
        $submittedToken = $_POST['csrf_token'] ?? '';
        if (!is_string($submittedToken) || !hash_equals($assessmentCsrfToken, $submittedToken)) {
            http_response_code(403);
            exit('Invalid request token.');
        }
        $assessmentId = filter_var($_POST['assessment_id'] ?? null, FILTER_VALIDATE_INT);
        if ($assessmentId === false || $assessmentId < 1) {
            http_response_code(400);
            exit('Invalid assessment identifier.');
        }
        $targetStatement = $conn->prepare("SELECT user_id, student_name FROM intake_assessments WHERE assessment_id = ? AND status = 'submitted' LIMIT 1");
        if ($targetStatement === false) {
            die('Unable to prepare the selected assessment.');
        }
        $targetStatement->bind_param('i', $assessmentId);
        if (!$targetStatement->execute()) {
            die('Unable to load the selected assessment.');
        }
        $assessmentTarget = $targetStatement->get_result()->fetch_assoc();
        $targetStatement->close();
        if (!$assessmentTarget) {
            http_response_code(404);
            exit('The submitted assessment could not be found.');
        }

        $recordAction = (string) $_POST['assessment_record_action'];
        if ($recordAction === 'save_follow_up') {
            $actionStatus = (string) ($_POST['counselor_action_status'] ?? '');
            $counselorNotes = trim((string) ($_POST['counselor_notes'] ?? ''));
            if (!in_array($actionStatus, $followUpStatuses, true) || strlen($counselorNotes) > 60000) {
                http_response_code(400);
                exit('Enter a valid support action and notes.');
            }
            $saveActionStatement = $conn->prepare("UPDATE intake_assessments
                SET counselor_action_status = ?, counselor_notes = ?, reviewed_by = ?
                WHERE assessment_id = ? AND status = 'submitted'");
            if ($saveActionStatement === false) {
                die('Unable to prepare the support action update.');
            }
            $saveActionStatement->bind_param('ssii', $actionStatus, $counselorNotes, $user_id2, $assessmentId);
            if (!$saveActionStatement->execute()) {
                die('Unable to save the counsellor support action.');
            }
            $saveActionStatement->close();
            $readAlertStatement = $conn->prepare('UPDATE counselor_notifications SET is_read = 1 WHERE assessment_id = ?');
            if ($readAlertStatement === false) {
                die('Unable to update the counsellor alert.');
            }
            $readAlertStatement->bind_param('i', $assessmentId);
            if (!$readAlertStatement->execute()) {
                die('Unable to update the counsellor alert.');
            }
            $readAlertStatement->close();
            require_once __DIR__ . '/activity-log-schema.php';
            logActivity($conn, (int) $user_id2, $sidebar_name, $sidebar_role, 'Counsellor Follow-Up', 'Updated follow-up status for student #' . (int) $assessmentTarget['user_id'] . ': ' . $actionStatus . '.');
            $_SESSION['assessment_record_message'] = 'Support actions and private notes were saved.';
            header('Location: reports.php?assessment_id=' . (int) $assessmentId . '#assessment-detail');
            exit();
        }

        if ($recordAction === 'schedule_appointment') {
            $dateInput = trim((string) ($_POST['appointmentdate'] ?? ''));
            $reason = trim((string) ($_POST['appointment_reason'] ?? ''));
            $appointmentDate = DateTime::createFromFormat('!Y-m-d\TH:i', $dateInput);
            $dateErrors = DateTime::getLastErrors();
            $validDate = $appointmentDate
                && ($dateErrors === false || ($dateErrors['warning_count'] === 0 && $dateErrors['error_count'] === 0))
                && $appointmentDate->format('Y-m-d\TH:i') === $dateInput
                && $appointmentDate->getTimestamp() > time();
            if (!$validDate || $reason === '' || strlen($reason) > 2000) {
                http_response_code(400);
                exit('Choose a future appointment time and enter a brief reason.');
            }
            $scheduledDate = $appointmentDate->format('Y-m-d H:i:s');
            $scheduledDateOnly = $appointmentDate->format('Y-m-d');
            $scheduledTimeOnly = $appointmentDate->format('H:i:s');
            $concern = 'Counsellor Follow-Up';
            $appointmentStatement = $conn->prepare("INSERT INTO appointments
                (guidance_id, user_id, concern, reason, appointmentdate, approval_status,
                 student_id, counselor_id, appointment_date, appointment_time, status)
                VALUES (?, ?, ?, ?, ?, 'Approved', ?, ?, ?, ?, 'Approved')");
            if ($appointmentStatement === false) {
                die('Unable to prepare the appointment.');
            }
            $studentId = (int) $assessmentTarget['user_id'];
            $appointmentStatement->bind_param(
                'iisssiiss',
                $user_id2,
                $studentId,
                $concern,
                $reason,
                $scheduledDate,
                $studentId,
                $user_id2,
                $scheduledDateOnly,
                $scheduledTimeOnly
            );
            if (!$appointmentStatement->execute()) {
                die('Unable to schedule the appointment.');
            }
            $appointmentStatement->close();
            require_once __DIR__ . '/activity-log-schema.php';
            logActivity($conn, (int) $user_id2, $sidebar_name, $sidebar_role, 'Appointment Scheduled', 'Scheduled a student follow-up for student #' . $studentId . ' at ' . $scheduledDate . '.');
            $_SESSION['assessment_record_message'] = 'The follow-up appointment was scheduled.';
            header('Location: reports.php?assessment_id=' . (int) $assessmentId . '#assessment-detail');
            exit();
        }

        http_response_code(400);
        exit('Invalid assessment record action.');
    }

    $unreadSafetyCount = 0;
    $unreadSafetyAlerts = null;
    if ($isCounsellor) {
        $unreadCountResult = $conn->query("SELECT COUNT(*) AS unread_count FROM counselor_notifications WHERE is_read = 0 AND alert_level = 'HIGH PRIORITY' AND teacher_report_id IS NULL");
        if ($unreadCountResult === false) {
            die('Unable to load safety notifications.');
        }
        $unreadSafetyCount = (int) ($unreadCountResult->fetch_assoc()['unread_count'] ?? 0);
        $unreadSafetyAlerts = $conn->query("SELECT n.assessment_id, n.student_name, n.summary, n.created_at, a.risk_flags
            FROM counselor_notifications AS n INNER JOIN intake_assessments AS a ON a.assessment_id = n.assessment_id
            WHERE n.is_read = 0 AND n.alert_level = 'HIGH PRIORITY' AND n.teacher_report_id IS NULL
            ORDER BY n.created_at DESC, n.notif_id DESC LIMIT 5");
        if ($unreadSafetyAlerts === false) {
            die('Unable to load safety notifications.');
        }
    }

    if (!$isTeacher) {
    $assessmentSearch = trim((string) ($_GET['assessment_search'] ?? ''));
    $tabFilter = (string) ($_GET['tab'] ?? 'all');
    if (!in_array($tabFilter, ['all', 'high_risk'], true)) {
        $tabFilter = 'all';
    }
    $actionStatusFilter = (string) ($_GET['follow_up_status'] ?? '');
    if (!in_array($actionStatusFilter, $followUpStatuses, true)) {
        $actionStatusFilter = '';
    }
    $assessmentWhere = "a.status = 'submitted'";
    if ($actionStatusFilter !== '') {
        $safeActionStatus = mysqli_real_escape_string($conn, $actionStatusFilter);
        $assessmentWhere .= " AND a.counselor_action_status = '$safeActionStatus'";
    }
    if ($assessmentSearch !== '') {
        $safeAssessmentSearch = mysqli_real_escape_string($conn, $assessmentSearch);
        $assessmentWhere .= " AND u.name LIKE '%$safeAssessmentSearch%'";
    }
    $visibleAssessmentWhere = $assessmentWhere;
    if ($tabFilter === 'high_risk') {
        $visibleAssessmentWhere .= ' AND a.is_high_risk = 1';
    }
    $assessmentRecords = $conn->query("SELECT a.assessment_id, a.user_id, a.student_name, a.student_age,
        a.assessment_date, a.responses_json, a.submitted_at, a.status, a.is_high_risk, a.risk_flags,
        a.counselor_action_status, a.counselor_notes, a.consent_given, u.name AS current_student_name
        FROM intake_assessments AS a JOIN users AS u ON a.user_id = u.user_id
        WHERE $assessmentWhere ORDER BY a.is_high_risk DESC, a.submitted_at DESC");
    if ($assessmentRecords === false) {
        die('Unable to load assessment records.');
    }
    $assessmentSummaryResult = $conn->query("SELECT COUNT(*) AS submitted_count,
        COALESCE(SUM(a.is_high_risk = 1), 0) AS high_risk_count
        FROM intake_assessments AS a JOIN users AS u ON a.user_id = u.user_id
        WHERE a.status = 'submitted'");
    if ($assessmentSummaryResult === false) {
        die('Unable to load assessment summaries.');
    }
    $assessmentSummary = $assessmentSummaryResult->fetch_assoc();
    $visibleAssessmentCountResult = $conn->query("SELECT COUNT(*) AS visible_count
        FROM intake_assessments AS a JOIN users AS u ON a.user_id = u.user_id
        WHERE $visibleAssessmentWhere");
    if ($visibleAssessmentCountResult === false) {
        die('Unable to count filtered assessment records.');
    }
    $visibleAssessmentCount = (int) ($visibleAssessmentCountResult->fetch_assoc()['visible_count'] ?? 0);

    $selectedAssessmentId = 0;
    $assessmentDetail = null;
    $assessmentDetailResponses = [];
    if ($isCounsellor && isset($_GET['assessment_id'])) {
        $selectedAssessmentId = filter_var($_GET['assessment_id'], FILTER_VALIDATE_INT);
        if ($selectedAssessmentId === false || $selectedAssessmentId < 1) {
            http_response_code(400);
            $selectedAssessmentId = 0;
        } else {
            $markReadStatement = $conn->prepare("UPDATE counselor_notifications SET is_read = 1
                WHERE assessment_id = ? AND alert_level = 'HIGH PRIORITY'");
            if ($markReadStatement === false) {
                die('Unable to prepare the safety alert update.');
            }
            $markReadStatement->bind_param('i', $selectedAssessmentId);
            if (!$markReadStatement->execute()) {
                die('Unable to update the safety alert.');
            }
            $markReadStatement->close();
            $detailStatement = $conn->prepare("SELECT a.assessment_id, a.user_id, a.student_name, a.student_age, a.assessment_date, a.responses_json,
                a.submitted_at, a.status, a.is_high_risk, a.risk_flags, a.counselor_action_status, a.counselor_notes,
                a.consent_given, u.name AS current_student_name, u.age AS current_student_age
                FROM intake_assessments AS a INNER JOIN users AS u ON u.user_id = a.user_id
                WHERE a.assessment_id = ? AND a.status = 'submitted' LIMIT 1");
            if ($detailStatement === false) {
                die('Unable to prepare the assessment record.');
            }
            $detailStatement->bind_param('i', $selectedAssessmentId);
            if (!$detailStatement->execute()) {
                die('Unable to load the assessment record.');
            }
            $assessmentDetail = $detailStatement->get_result()->fetch_assoc();
            $detailStatement->close();
            if ($assessmentDetail) {
                $decodedResponses = json_decode((string) ($assessmentDetail['responses_json'] ?? '{}'), true);
                $assessmentDetailResponses = is_array($decodedResponses) ? $decodedResponses : [];
            }
        }
    }
    }
?>
    <!DOCTYPE html>
    <html lang="en">
    <head>
    <meta charset="UTF-8">
    <meta name="viewport" content="width=device-width, initial-scale=1.0">
    <title>Reports - H.O.P.E.</title>
<link rel="stylesheet" href="../assets/css/reports.css">
</head>
<body class="dashboard-page">
<?php if (!empty($isTeacher)): ?>
    <aside class="sidebar">
        <div class="sidebar-brand"><a href="teacher-homepage.php" class="brand-link"><img src="../images/hope-logo.png" alt="H.O.P.E. Logo" class="sidebar-logo"></a></div>
        <div class="sidebar-user"><div class="user-avatar-sm"><?php if (!empty($has_profilepic)): ?><img src="<?= htmlspecialchars($profilepic_src, ENT_QUOTES) ?>" alt="<?= htmlspecialchars($sidebar_name) ?>"><?php else: ?><span class="avatar-initials"><?= strtoupper(substr($sidebar_name, 0, 1)) ?></span><?php endif; ?></div><div class="user-details"><h4 class="user-name"><?= htmlspecialchars($sidebar_name) ?></h4><span class="user-role">Teacher</span></div></div>
        <nav class="sidebar-nav"><span class="nav-section-title">MAIN NAVIGATION</span><ul class="nav-list">
            <li><a href="teacher-homepage.php" class="nav-item"><svg class="nav-icon" width="18" height="18" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2" stroke-linecap="round" stroke-linejoin="round"><rect x="3" y="3" width="7" height="7"></rect><rect x="14" y="3" width="7" height="7"></rect><rect x="14" y="14" width="7" height="7"></rect><rect x="3" y="14" width="7" height="7"></rect></svg><span>Home</span></a></li>
            <li><a href="students.php" class="nav-item"><svg class="nav-icon" width="18" height="18" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2" stroke-linecap="round" stroke-linejoin="round"><path d="M22 10v6M2 10l10-5 10 5-10 5z"></path><path d="M6 12v5c3 3 9 3 12 0v-5"></path></svg><span>Students</span></a></li>
            <li><a href="reports.php" class="nav-item active"><svg class="nav-icon" width="18" height="18" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2" stroke-linecap="round" stroke-linejoin="round"><line x1="18" y1="20" x2="18" y2="10"></line><line x1="12" y1="20" x2="12" y2="4"></line><line x1="6" y1="20" x2="6" y2="14"></line></svg><span>Reports</span></a></li>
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
            <li><a href="reports.php" class="nav-item active"><svg class="nav-icon" width="18" height="18" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2" stroke-linecap="round" stroke-linejoin="round"><line x1="18" y1="20" x2="18" y2="10"></line><line x1="12" y1="20" x2="12" y2="4"></line><line x1="6" y1="20" x2="6" y2="14"></line></svg><span>Reports</span></a></li>
            <li><a href="appointments.php" class="nav-item"><svg class="nav-icon" width="18" height="18" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2" stroke-linecap="round" stroke-linejoin="round"><rect x="3" y="4" width="18" height="18" rx="2" ry="2"></rect><line x1="16" y1="2" x2="16" y2="6"></line><line x1="8" y1="2" x2="8" y2="6"></line><line x1="3" y1="10" x2="21" y2="10"></line></svg><span>Appointments</span></a></li>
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
                <li><a href="appointments.php" class="nav-item"><span class="nav-icon">▣</span><span>Appointments</span></a></li>
                <li><a href="reports.php" class="nav-item active" aria-current="page"><span class="nav-icon">▤</span><span>Assessment Records</span></a></li>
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
                <?php if ($isTeacher): ?>
                    <span class="header-badge">STUDENT SUPPORT REFERRALS</span>
                    <h1 class="header-title">Report a Student to Guidance Counsellor</h1>
                    <p class="header-subtitle">Share an observed concern securely so the Guidance Counsellor can follow up.</p>
                <?php else: ?>
                    <span class="header-badge">ASSESSMENT RECORDS</span>
                    <h1 class="header-title">Student Assessment Records</h1>
                    <p class="header-subtitle">Review submitted intake assessments, safety indicators, and follow-up status.</p>
                <?php endif; ?>
            </div>
        </header>
        <?php if ($isTeacher): ?>
            <section class="teacher-referral-form-card" id="submit-referral" aria-labelledby="teacher-referral-form-title">
                <div class="teacher-referral-section-heading">
                    <div><span class="card-tag">CONFIDENTIAL REFERRAL</span><h2 id="teacher-referral-form-title">Submit a Student Concern Report</h2></div>
                </div>
                <?php if (is_string($teacherReportMessage) && $teacherReportMessage !== ''): ?>
                    <p class="teacher-referral-feedback" role="status"><?= htmlspecialchars($teacherReportMessage, ENT_QUOTES, 'UTF-8') ?></p>
                <?php endif; ?>
                <?php if ($teacherReportError !== ''): ?>
                    <p class="teacher-referral-error" role="alert"><?= htmlspecialchars($teacherReportError, ENT_QUOTES, 'UTF-8') ?></p>
                <?php endif; ?>
                <form class="teacher-referral-form" method="post" action="reports.php#submit-referral">
                    <input type="hidden" name="csrf_token" value="<?= htmlspecialchars($teacherReportCsrfToken, ENT_QUOTES, 'UTF-8') ?>">
                    <input type="hidden" name="teacher_report_action" value="submit_referral">
                    <label for="referral-student">Student</label>
                    <select id="referral-student" name="student_id" required>
                        <option value="">Select a student</option>
                        <?php while ($studentOption = $teacherStudents->fetch_assoc()): ?>
                            <option value="<?= (int) $studentOption['user_id'] ?>" <?= (int) $teacherReportForm['student_id'] === (int) $studentOption['user_id'] ? 'selected' : '' ?>><?= htmlspecialchars($studentOption['name'], ENT_QUOTES, 'UTF-8') ?></option>
                        <?php endwhile; ?>
                    </select>
                    <label for="referral-category">Concern Category</label>
                    <select id="referral-category" name="concern_category" required>
                        <option value="">Select a concern category</option>
                        <?php foreach ($teacherConcernCategories as $category): ?>
                            <option value="<?= htmlspecialchars($category, ENT_QUOTES, 'UTF-8') ?>" <?= $teacherReportForm['concern_category'] === $category ? 'selected' : '' ?>><?= htmlspecialchars($category, ENT_QUOTES, 'UTF-8') ?></option>
                        <?php endforeach; ?>
                    </select>
                    <label for="referral-urgency">Urgency Level</label>
                    <select id="referral-urgency" name="urgency_level" required>
                        <option value="">Select urgency</option>
                        <?php foreach ($teacherUrgencyLevels as $urgency): ?>
                            <option value="<?= htmlspecialchars($urgency, ENT_QUOTES, 'UTF-8') ?>" <?= $teacherReportForm['urgency_level'] === $urgency ? 'selected' : '' ?>><?= htmlspecialchars($urgency, ENT_QUOTES, 'UTF-8') ?></option>
                        <?php endforeach; ?>
                    </select>
                    <label for="referral-observations">Observed Behavior &amp; Details</label>
                    <textarea id="referral-observations" name="observation_details" rows="6" maxlength="10000" required><?= htmlspecialchars($teacherReportForm['observation_details'], ENT_QUOTES, 'UTF-8') ?></textarea>
                    <button type="submit">Submit Concern Report</button>
                </form>
            </section>

            <section class="teacher-referral-history" aria-labelledby="teacher-referral-history-title">
                <div class="teacher-referral-section-heading">
                    <div><span class="card-tag">REFERRAL HISTORY</span><h2 id="teacher-referral-history-title">My Submitted Student Reports</h2></div>
                </div>
                <?php if ($myTeacherReports->num_rows === 0): ?>
                    <p class="teacher-referral-empty">You have not submitted any student concern reports.</p>
                <?php else: ?>
                    <div class="teacher-referral-table-wrap">
                        <table class="teacher-referral-table">
                            <thead><tr><th>Date</th><th>Student</th><th>Category</th><th>Urgency</th><th>Status</th><th>Counselor Feedback</th></tr></thead>
                            <tbody>
                                <?php while ($report = $myTeacherReports->fetch_assoc()): ?>
                                    <tr>
                                        <td><?= htmlspecialchars((string) $report['created_at'], ENT_QUOTES, 'UTF-8') ?></td>
                                        <td><?= htmlspecialchars($report['student_name'], ENT_QUOTES, 'UTF-8') ?></td>
                                        <td><?= htmlspecialchars($report['concern_category'], ENT_QUOTES, 'UTF-8') ?></td>
                                        <td><span class="teacher-urgency-badge urgency-<?= strtolower(htmlspecialchars($report['urgency_level'], ENT_QUOTES, 'UTF-8')) ?>"><?= htmlspecialchars($report['urgency_level'], ENT_QUOTES, 'UTF-8') ?></span></td>
                                        <td><?= htmlspecialchars($report['status'], ENT_QUOTES, 'UTF-8') ?></td>
                                        <td><?= !empty($report['counselor_notes']) ? nl2br(htmlspecialchars($report['counselor_notes'], ENT_QUOTES, 'UTF-8')) : 'No feedback yet.' ?></td>
                                    </tr>
                                <?php endwhile; ?>
                            </tbody>
                        </table>
                    </div>
                <?php endif; ?>
            </section>
        <?php else: ?>
        <?php if ($isCounsellor && $unreadSafetyCount > 0): ?>
            <section class="safety-alert-banner report-safety-alert" role="alert" aria-labelledby="report-safety-title">
                <div class="safety-alert-heading"><span class="safety-alert-bell" aria-hidden="true">!</span>
                    <div><h2 id="report-safety-title">High-Priority / Alarming Assessments <span><?= $unreadSafetyCount ?> unread</span></h2><p>Review the student's flagged checklist responses and submission time.</p></div>
                </div>
                <ul class="safety-alert-list">
                    <?php while ($safetyAlert = $unreadSafetyAlerts->fetch_assoc()): ?>
                        <li><a href="reports.php?assessment_id=<?= (int) $safetyAlert['assessment_id'] ?>#assessment-detail">
                            <strong><?= htmlspecialchars($safetyAlert['student_name'], ENT_QUOTES, 'UTF-8') ?></strong>
<span>Risk indicators: <?= htmlspecialchars((string) $safetyAlert['risk_flags'], ENT_QUOTES, 'UTF-8') ?></span>
                            <time><?= htmlspecialchars($safetyAlert['created_at'], ENT_QUOTES, 'UTF-8') ?></time>
                        </a></li>
                    <?php endwhile; ?>
                </ul>
            </section>
        <?php endif; ?>
        <?php if (is_string($assessmentRecordMessage) && $assessmentRecordMessage !== ''): ?>
            <p class="assessment-record-feedback" role="status"><?= htmlspecialchars($assessmentRecordMessage, ENT_QUOTES, 'UTF-8') ?></p>
        <?php endif; ?>
        <?php if ($isCounsellor): ?>
            <nav class="counsellor-report-tabs" aria-label="Counsellor reports">
                <a href="#assessment-records">Submitted Assessments</a>
                <a href="#teacher-referrals">Teacher Referrals<?php if ($unreadTeacherReferralCount > 0): ?> <span><?= $unreadTeacherReferralCount ?> new</span><?php endif; ?></a>
            </nav>
        <?php endif; ?>
        <section class="assessment-records-section" id="assessment-records" aria-labelledby="assessment-records-title">
            <div class="assessment-records-heading">
                <div><span class="card-tag">INTAKE INTERVIEWS</span><h2 id="assessment-records-title">Submitted Assessments</h2></div>
                <div class="assessment-record-counts"><span><?= (int) ($assessmentSummary['submitted_count'] ?? 0) ?> submitted</span><strong><?= (int) ($assessmentSummary['high_risk_count'] ?? 0) ?> high risk</strong></div>
            </div>
            <nav class="assessment-risk-tabs" aria-label="Assessment risk filter">
                <a href="reports.php?tab=all<?= $assessmentSearch !== '' ? '&amp;assessment_search=' . urlencode($assessmentSearch) : '' ?><?= $actionStatusFilter !== '' ? '&amp;follow_up_status=' . urlencode($actionStatusFilter) : '' ?>" data-assessment-tab="all" class="<?= $tabFilter === 'all' ? 'active' : '' ?>" <?= $tabFilter === 'all' ? 'aria-current="page"' : '' ?>>All Assessments</a>
                <a href="reports.php?tab=high_risk<?= $assessmentSearch !== '' ? '&amp;assessment_search=' . urlencode($assessmentSearch) : '' ?><?= $actionStatusFilter !== '' ? '&amp;follow_up_status=' . urlencode($actionStatusFilter) : '' ?>" data-assessment-tab="high_risk" class="<?= $tabFilter === 'high_risk' ? 'active' : '' ?>" <?= $tabFilter === 'high_risk' ? 'aria-current="page"' : '' ?>>Alarming / High-Risk Students</a>
            </nav>
            <form class="assessment-record-filters" method="get" action="reports.php">
                <input type="hidden" name="tab" value="<?= htmlspecialchars($tabFilter, ENT_QUOTES, 'UTF-8') ?>">
                <label for="assessment-search">Student name</label>
                <input id="assessment-search" type="search" name="assessment_search" value="<?= htmlspecialchars($assessmentSearch, ENT_QUOTES, 'UTF-8') ?>" placeholder="Search assessments by student">
                <label for="follow-up-status-filter">Follow-up status</label>
                <select id="follow-up-status-filter" name="follow_up_status"><option value="">All statuses</option>
                    <?php foreach ($followUpStatuses as $followUpStatus): ?><option value="<?= htmlspecialchars($followUpStatus, ENT_QUOTES, 'UTF-8') ?>" <?= $actionStatusFilter === $followUpStatus ? 'selected' : '' ?>><?= htmlspecialchars($followUpStatus, ENT_QUOTES, 'UTF-8') ?></option><?php endforeach; ?>
                </select>
                <button type="submit">Search</button>
            </form>
            <div class="assessment-record-grid">
                <p class="assessment-record-empty" data-assessment-empty <?= $visibleAssessmentCount > 0 ? 'hidden' : '' ?>>No submitted assessments match these filters.</p>
                <?php while ($record = $assessmentRecords->fetch_assoc()): ?>
                    <?php
                    $recordIsHighRisk = !empty($record['is_high_risk']);
                    $recordAssessmentDate = trim((string) ($record['assessment_date'] ?? ''));
                    if ($recordAssessmentDate === '' && !empty($record['submitted_at'])) {
                        $recordAssessmentDate = date('Y-m-d', strtotime((string) $record['submitted_at']));
                    }
                    $recordAssessmentDate = $recordAssessmentDate !== '' ? $recordAssessmentDate : 'N/A';
                    $recordSubmittedAt = trim((string) ($record['submitted_at'] ?? '')) ?: 'N/A';
                    $recordRiskFlags = trim((string) ($record['risk_flags'] ?? ''));
                    $recordActionStatus = trim((string) ($record['counselor_action_status'] ?? '')) ?: 'Pending Review';
                    $recordCounselorNotes = trim((string) ($record['counselor_notes'] ?? ''));
                    ?>
                    <article class="assessment-record-card <?= $recordIsHighRisk ? 'is-high-risk' : '' ?>" data-high-risk="<?= $recordIsHighRisk ? 'true' : 'false' ?>" <?= $tabFilter === 'high_risk' && !$recordIsHighRisk ? 'hidden' : '' ?>>
                        <div class="assessment-record-card-top">
                            <h3><?= htmlspecialchars((string) ($record['current_student_name'] ?? $record['student_name'] ?? 'N/A'), ENT_QUOTES, 'UTF-8') ?></h3>
                            <span class="<?= $recordIsHighRisk ? 'risk-status-pill' : 'standard-status-pill' ?>"><?= $recordIsHighRisk ? 'High Risk' : 'Standard' ?></span>
                        </div>
                        <p><strong>Age:</strong> <?= htmlspecialchars((string) ($record['student_age'] ?? 'N/A'), ENT_QUOTES, 'UTF-8') ?></p>
                        <p><strong>Date:</strong> <?= htmlspecialchars($recordAssessmentDate, ENT_QUOTES, 'UTF-8') ?></p>
                        <p><strong>Submitted:</strong> <?= htmlspecialchars($recordSubmittedAt, ENT_QUOTES, 'UTF-8') ?></p>
                        <p><strong>Risk Flags:</strong> <?= $recordRiskFlags !== '' ? htmlspecialchars($recordRiskFlags, ENT_QUOTES, 'UTF-8') : 'None flagged' ?></p>
                        <p><strong>Counsellor Action Status:</strong> <?= htmlspecialchars($recordActionStatus, ENT_QUOTES, 'UTF-8') ?></p>
                        <?php if ($isCounsellor): ?><p><strong>Counsellor Notes:</strong> <?= $recordCounselorNotes !== '' ? nl2br(htmlspecialchars($recordCounselorNotes, ENT_QUOTES, 'UTF-8')) : 'No notes recorded.' ?></p><?php endif; ?>
                        <?php if ($isCounsellor): ?><a class="assessment-open-record" href="reports.php?assessment_id=<?= (int) $record['assessment_id'] ?>#assessment-detail">View Self-Assessment &amp; Respond</a><?php endif; ?>
                    </article>
                <?php endwhile; ?>
            </div>
        </section>

        <?php if ($isCounsellor && $selectedAssessmentId > 0): ?>
            <?php if ($assessmentDetail): ?>
                <?php
                $detailLabels = $assessmentDetailResponses['_labels'] ?? [];
                if (!is_array($detailLabels)) {
                    $detailLabels = [];
                }
                $detailChecklistLabels = is_array($detailLabels['checklists'] ?? null) ? $detailLabels['checklists'] : [];
                $detailChecklistTitles = [
                    'thoughts' => 'Thoughts',
                    'physical_sensations' => 'Physical Sensations',
                    'childhood_adolescence' => 'Childhood / Adolescence',
                    'behaviours' => 'Behaviours',
                    'feelings' => 'Feelings',
                    'images' => 'Images'
                ];
                $reportAssessmentDate = trim((string) ($assessmentDetail['assessment_date'] ?? ''));
                if ($reportAssessmentDate === '' && !empty($assessmentDetail['submitted_at'])) {
                    $reportAssessmentDate = date('Y-m-d', strtotime((string) $assessmentDetail['submitted_at']));
                }
                $reportAssessmentDate = $reportAssessmentDate !== '' ? $reportAssessmentDate : 'N/A';
                ?>
                <section class="assessment-detail-card" id="assessment-detail" aria-labelledby="assessment-detail-title">
                    <div class="assessment-detail-header">
                        <div><span class="card-tag">CONFIDENTIAL STUDENT RECORD</span><h2 id="assessment-detail-title"><?= htmlspecialchars((string) ($assessmentDetail['current_student_name'] ?? 'N/A'), ENT_QUOTES, 'UTF-8') ?></h2></div>
                        <span class="<?= !empty($assessmentDetail['is_high_risk']) ? 'risk-status-pill' : 'standard-status-pill' ?>"><?= !empty($assessmentDetail['is_high_risk']) ? 'HIGH PRIORITY' : 'Standard' ?></span>
                    </div>
                    <div class="assessment-detail-summary">
                        <p><strong>Student:</strong> <?= htmlspecialchars((string) ($assessmentDetail['current_student_name'] ?? 'N/A'), ENT_QUOTES, 'UTF-8') ?></p>
                        <p><strong>Age:</strong> <?= htmlspecialchars((string) ($assessmentDetail['current_student_age'] ?? $assessmentDetail['student_age'] ?? 'N/A'), ENT_QUOTES, 'UTF-8') ?></p>
                        <p><strong>Date:</strong> <?= htmlspecialchars($reportAssessmentDate, ENT_QUOTES, 'UTF-8') ?></p>
                        <p><strong>Submitted:</strong> <?= htmlspecialchars(trim((string) ($assessmentDetail['submitted_at'] ?? '')) ?: 'N/A', ENT_QUOTES, 'UTF-8') ?></p>
                        <p><strong>Risk Status:</strong> <?= !empty($assessmentDetail['is_high_risk']) ? 'High Risk' : 'Standard' ?></p>
                        <p><strong>Risk Flags:</strong> <?= trim((string) ($assessmentDetail['risk_flags'] ?? '')) !== '' ? htmlspecialchars((string) $assessmentDetail['risk_flags'], ENT_QUOTES, 'UTF-8') : 'None flagged' ?></p>
                        <p><strong>Counsellor Action Status:</strong> <?= htmlspecialchars(trim((string) ($assessmentDetail['counselor_action_status'] ?? '')) ?: 'Pending Review', ENT_QUOTES, 'UTF-8') ?></p>
                    </div>
                    <section class="assessment-answer-section">
                        <h3>Self-Assessment Checklists</h3>
                        <div class="assessment-checklist-records">
                            <?php foreach ($detailChecklistTitles as $checklistKey => $checklistTitle): ?>
                                <?php
                                $checklistValue = $assessmentDetailResponses['checklists'][$checklistKey] ?? [];
                                $checklistValue = is_array($checklistValue) ? $checklistValue : [];
                                $selectedItems = is_array($checklistValue['selected'] ?? null) ? $checklistValue['selected'] : [];
                                $selectedItems = array_values(array_filter($selectedItems, 'is_scalar'));
                                $selectedDisplay = implode(', ', array_map('strval', $selectedItems));
                                $otherValue = is_scalar($checklistValue['other'] ?? null) ? trim((string) ($checklistValue['other'] ?? '')) : '';
                                if ($otherValue !== '') {
                                    $selectedDisplay .= ($selectedDisplay !== '' ? ', ' : '') . 'Other: ' . $otherValue;
                                }
                                ?>
                                <div><strong><?= htmlspecialchars($detailChecklistLabels[$checklistKey] ?? $checklistTitle, ENT_QUOTES, 'UTF-8') ?></strong><p><?= $selectedDisplay !== '' ? nl2br(htmlspecialchars($selectedDisplay, ENT_QUOTES, 'UTF-8')) : 'No items selected.' ?></p></div>
                            <?php endforeach; ?>
                        </div>
                    </section>
                    <section class="counselor-follow-up-panel">
                        <h3>Follow-Up Support Actions</h3>
                        <p>Private counsellor support notes and action plan. These notes are visible to Guidance Counsellors only.</p>
                        <p><strong>Current Action Status:</strong> <?= htmlspecialchars(trim((string) ($assessmentDetail['counselor_action_status'] ?? '')) ?: 'Pending Review', ENT_QUOTES, 'UTF-8') ?></p>
                        <p><strong>Current Counsellor Notes:</strong> <?= trim((string) ($assessmentDetail['counselor_notes'] ?? '')) !== '' ? nl2br(htmlspecialchars((string) $assessmentDetail['counselor_notes'], ENT_QUOTES, 'UTF-8')) : 'No notes recorded.' ?></p>
                        <form method="post" action="reports.php?assessment_id=<?= (int) $assessmentDetail['assessment_id'] ?>#assessment-detail">
                            <input type="hidden" name="csrf_token" value="<?= htmlspecialchars($assessmentCsrfToken, ENT_QUOTES, 'UTF-8') ?>">
                            <input type="hidden" name="assessment_id" value="<?= (int) $assessmentDetail['assessment_id'] ?>">
                            <input type="hidden" name="assessment_record_action" value="save_follow_up">
                            <label for="counselor-action-status">Action status</label>
                            <select id="counselor-action-status" name="counselor_action_status"><?php foreach ($followUpStatuses as $followUpStatus): ?><option value="<?= htmlspecialchars($followUpStatus, ENT_QUOTES, 'UTF-8') ?>" <?= ($assessmentDetail['counselor_action_status'] ?? '') === $followUpStatus ? 'selected' : '' ?>><?= htmlspecialchars($followUpStatus, ENT_QUOTES, 'UTF-8') ?></option><?php endforeach; ?></select>
                            <label for="counselor-notes">Counsellor Support Notes &amp; Action Plan</label>
                            <textarea id="counselor-notes" name="counselor_notes" rows="5"><?= htmlspecialchars((string) ($assessmentDetail['counselor_notes'] ?? ''), ENT_QUOTES, 'UTF-8') ?></textarea>
                            <button type="submit">Save Follow-Up Actions</button>
                        </form>
                        <div class="assessment-contact-actions"><button type="button" data-open-chat data-chat-contact-id="<?= (int) $assessmentDetail['user_id'] ?>">Message Student</button></div>
                        <form class="assessment-schedule-form" method="post" action="reports.php?assessment_id=<?= (int) $assessmentDetail['assessment_id'] ?>#assessment-detail">
                            <input type="hidden" name="csrf_token" value="<?= htmlspecialchars($assessmentCsrfToken, ENT_QUOTES, 'UTF-8') ?>">
                            <input type="hidden" name="assessment_id" value="<?= (int) $assessmentDetail['assessment_id'] ?>">
                            <input type="hidden" name="assessment_record_action" value="schedule_appointment">
                            <label for="follow-up-appointment-date">Schedule Appointment</label>
                            <input id="follow-up-appointment-date" type="datetime-local" name="appointmentdate" min="<?= date('Y-m-d\TH:i') ?>" required>
                            <label for="follow-up-appointment-reason">Appointment purpose</label>
                            <input id="follow-up-appointment-reason" type="text" name="appointment_reason" value="Counsellor follow-up" maxlength="2000" required>
                            <button type="submit">Schedule Appointment</button>
                        </form>
                    </section>
                </section>
            <?php else: ?>
                <p class="assessment-record-empty" id="assessment-detail">This submitted assessment is no longer available.</p>
            <?php endif; ?>
        <?php endif; ?>

        <?php if ($isCounsellor): ?>
            <section class="teacher-referrals-section" id="teacher-referrals" aria-labelledby="teacher-referrals-title">
                <div class="teacher-referral-section-heading">
                    <div><span class="card-tag">STUDENT SUPPORT</span><h2 id="teacher-referrals-title">Teacher Referrals</h2></div>
                </div>
                <?php if (is_string($teacherReferralMessage) && $teacherReferralMessage !== ''): ?>
                    <p class="teacher-referral-feedback" role="status"><?= htmlspecialchars($teacherReferralMessage, ENT_QUOTES, 'UTF-8') ?></p>
                <?php endif; ?>
                <?php if ($teacherReferrals->num_rows === 0): ?>
                    <p class="teacher-referral-empty">There are no teacher referrals to review.</p>
                <?php else: ?>
                    <div class="teacher-referral-table-wrap">
                        <table class="teacher-referral-table counsellor-referral-table">
                            <thead><tr><th>Date</th><th>Teacher</th><th>Student</th><th>Category / Urgency</th><th>Observation Details</th><th>Status &amp; Response</th></tr></thead>
                            <tbody>
                                <?php while ($referral = $teacherReferrals->fetch_assoc()): ?>
                                    <tr>
                                        <td><?= htmlspecialchars((string) $referral['created_at'], ENT_QUOTES, 'UTF-8') ?></td>
                                        <td><?= htmlspecialchars($referral['teacher_name'], ENT_QUOTES, 'UTF-8') ?></td>
                                        <td><?= htmlspecialchars($referral['student_name'], ENT_QUOTES, 'UTF-8') ?></td>
                                        <td>
                                            <strong><?= htmlspecialchars($referral['concern_category'], ENT_QUOTES, 'UTF-8') ?></strong>
                                            <span class="teacher-urgency-badge urgency-<?= strtolower(htmlspecialchars($referral['urgency_level'], ENT_QUOTES, 'UTF-8')) ?>"><?= htmlspecialchars($referral['urgency_level'], ENT_QUOTES, 'UTF-8') ?></span>
                                        </td>
                                        <td class="referral-observation"><?= nl2br(htmlspecialchars($referral['observation_details'], ENT_QUOTES, 'UTF-8')) ?></td>
                                        <td>
                                            <form class="teacher-referral-response-form" method="post" action="reports.php?tab=teacher_referrals#teacher-referrals">
                                                <input type="hidden" name="csrf_token" value="<?= htmlspecialchars($teacherReportCsrfToken, ENT_QUOTES, 'UTF-8') ?>">
                                                <input type="hidden" name="teacher_referral_action" value="update_referral">
                                                <input type="hidden" name="report_id" value="<?= (int) $referral['report_id'] ?>">
                                                <label for="referral-status-<?= (int) $referral['report_id'] ?>">Status</label>
                                                <select id="referral-status-<?= (int) $referral['report_id'] ?>" name="status"><?php foreach ($teacherReferralStatuses as $status): ?><option value="<?= htmlspecialchars($status, ENT_QUOTES, 'UTF-8') ?>" <?= $referral['status'] === $status ? 'selected' : '' ?>><?= htmlspecialchars($status, ENT_QUOTES, 'UTF-8') ?></option><?php endforeach; ?></select>
                                                <label for="referral-notes-<?= (int) $referral['report_id'] ?>">Response notes</label>
                                                <textarea id="referral-notes-<?= (int) $referral['report_id'] ?>" name="counselor_notes" rows="3" maxlength="60000"><?= htmlspecialchars((string) $referral['counselor_notes'], ENT_QUOTES, 'UTF-8') ?></textarea>
                                                <button type="submit">Save Response</button>
                                            </form>
                                        </td>
                                    </tr>
                                <?php endwhile; ?>
                            </tbody>
                        </table>
                    </div>
                <?php endif; ?>
            </section>
        <?php endif; ?>

        <section class="page-section">
            <div class="reportcontainer">
<?php
$limit = 9;
$page = isset($_GET['page']) ? (int)$_GET['page'] : 1;
if ($page < 1) {
    $page = 1;
}

$startingrecord = ($page - 1) * $limit;
    if(isset($_POST['search1'])){
        $search1 = $_POST['search1'];
    $searchreports = "SELECT * FROM reports INNER JOIN users ON users.user_id = reports.user_id WHERE name LIKE '%$search1%' LIMIT $limit OFFSET $startingrecord";
    $reports = mysqli_query($conn, $searchreports);
    while($row = mysqli_fetch_assoc($reports)){
        $mime = finfo_buffer(finfo_open(), $row['profilepic'], FILEINFO_MIME_TYPE);
        ?>
    <div class="reportprofile">
        <td><?php echo '<img width="200px" height="200px" class="profilepic3" src="data: '.$mime.';base64,'.base64_encode($row['profilepic']).'">';?></td>
        <div class="infocontainer2">
      <p class="p">Name: <?= $row['name'] ?></p>
      <p class="p">Age: <?= $row['age'] ?></p>
      <p class="p">Sex: <?= $row['sex'] ?></p>
      <p class="p">Behavior: <?= $row['behavior'] ?></p>
      <div class="reportcontainer3">
      <p class="p2">Report: <?= $row['report'] ?></p>
    </div>
      <p class="p">Date: <?= $row['incidentdate'] ?></p>
    </div>
      <?php if ($isTeacher || $isCounsellor): ?><a class="chatreport" href="#" data-open-chat data-chat-contact-id="<?= (int) $row['user_id'] ?>">Chat</a><?php else: ?><a class="chatreport" name="edit" href="report-chat.php?user_id=<?= (int)$row['user_id'] ?>">Chat</a><?php endif; ?>
      <?php if ($isCounsellor): ?><a class="view-intake-link" href="students.php?intake_user_id=<?= (int) $row['user_id'] ?>#student-intake">View Self-Assessment</a><?php endif; ?>
        <div class="pages">
        <?php $count_sql = "SELECT COUNT(*) AS total FROM reports INNER JOIN users ON users.user_id = reports.user_id WHERE users.name LIKE '%$search1%'";
              $count_result = $conn-> query($count_sql);
              $count_row = $count_result->fetch_assoc();
              $total = $count_row['total'];
              $total_pages = ceil($total / $limit);
              for($i = 1; $i <= $total_pages; $i++) {
        ?>
        <a id="pages2" href="?page=<?php echo $i; ?>"><?php echo $i ?></a>
        <?php } ?>
              </div>
    </div>
        <?php } }
        else if(empty($_POST['search1'])){
           $defaultreports = "SELECT * FROM reports INNER JOIN users ON users.user_id = reports.user_id LIMIT $limit OFFSET $startingrecord";
           $reports2 = mysqli_query($conn, $defaultreports);
           while($row = mysqli_fetch_assoc($reports2)){
            $mime = finfo_buffer(finfo_open(), $row['profilepic'], FILEINFO_MIME_TYPE);
            ?>
            <div class="reportprofile">
        <td><?php echo '<img width="200px" height="200px" class="profilepic3" src="data: '.$mime.';base64,'.base64_encode($row['profilepic']).'">';?></td>
        <div class="infocontainer2">
        <p class="p">Name: <?= $row['name'] ?></p>
      <p class="p">Age: <?= $row['age'] ?></p>
      <p class="p">Sex: <?= $row['sex'] ?></p>
      <p class="p">Behavior: <?= $row['behavior'] ?></p>
      <div class="reportcontainer3">
      <p class="p2">Report: <?= $row['report'] ?></p>
           </div>
      <p class="p">Date: <?= $row['incidentdate'] ?></p>
           </div>
           <?php if ($isTeacher || $isCounsellor): ?><a class="chatreport" href="#" data-open-chat data-chat-contact-id="<?= (int) $row['user_id'] ?>">Chat</a><?php else: ?><a class="chatreport" name="edit" href="report-chat.php?user_id=<?= (int)$row['user_id'] ?>">Chat</a><?php endif; ?>
           <?php if ($isCounsellor): ?><a class="view-intake-link" href="students.php?intake_user_id=<?= (int) $row['user_id'] ?>#student-intake">View Self-Assessment</a><?php endif; ?>
        <div class="pages">
        <?php $count_sql = "SELECT COUNT(*) AS total FROM reports";
              $count_result = $conn-> query($count_sql);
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
        <?php endif; ?>
    </main>
    <script src="../assets/js/animations.js" defer></script>
    <script src="../assets/js/sidebar.js" defer></script>
    <?php if (!$isTeacher): ?><script src="../assets/js/assessment-records.js" defer></script><?php endif; ?>
    <?php require_once __DIR__ . '/chat-widget.php'; renderFloatingChatWidget($conn); ?>
</body>
    </html>
