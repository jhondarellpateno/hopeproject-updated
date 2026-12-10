<?php
include 'mental-health-db.php';
session_start();

if (!isset($_SESSION['user_id'])) {
    header('Location: mental-health-login.php');
    exit();
}

$userId = (int) $_SESSION['user_id'];
$roleKey = strtolower(str_replace([' ', '-', '_'], '', (string) ($_SESSION['user_type'] ?? '')));
$homePages = [
    'student' => 'student-homepage.php',
    'guidancecounsellor' => 'guidance-counsellor-homepage.php',
    'guidancecounselor' => 'guidance-counsellor-homepage.php',
    'manager' => 'manager-homepage.php',
    'admin' => 'manager-homepage.php',
    'teacher' => 'teacher-homepage.php'
];
if (in_array($roleKey, ['guidancecounsellor', 'guidancecounselor'], true)) {
    header('Location: reports.php');
    exit();
}
if ($roleKey !== 'student') {
    header('Location: ' . ($homePages[$roleKey] ?? '../index.php'));
    exit();
}

$profileStatement = $conn->prepare("SELECT name, email, age, sex, address, contactno, profilepic, user_status
    FROM users WHERE user_id = ? AND user_type IN ('Student', 'student') LIMIT 1");
if ($profileStatement === false) {
    die('Unable to load your profile.');
}
$profileStatement->bind_param('i', $userId);
if (!$profileStatement->execute()) {
    die('Unable to load your profile.');
}
$profile = $profileStatement->get_result()->fetch_assoc();
$profileStatement->close();
if (!$profile || $profile['user_status'] !== 'Approved') {
    session_unset();
    session_destroy();
    header('Location: mental-health-login.php');
    exit();
}

require_once __DIR__ . '/intake-assessment-schema.php';
ensureIntakeAssessmentsTable($conn);

$name = (string) $profile['name'];
$age = (string) $profile['age'];
$photo = '';
if (!empty($profile['profilepic'])) {
    $fileInfo = finfo_open(FILEINFO_MIME_TYPE);
    if ($fileInfo) {
        $mime = finfo_buffer($fileInfo, $profile['profilepic']);
        if ($mime && strpos($mime, 'image/') === 0) {
            $photo = 'data:' . $mime . ';base64,' . base64_encode($profile['profilepic']);
        }
    }
}

$questionGroups = [];
$checklistGroups = [
    'thoughts' => ['title' => 'Thoughts', 'items' => ['intelligent', 'stupid', 'considerate', 'confused', 'ugly', 'loyal', 'naive', 'trustworthy', 'incomplete', 'unattractive', 'confident', 'suicidal ideas', 'sensitive', 'evil', 'honest', 'full of regrets', 'attractive', 'useless', 'ambitious', 'lazy', 'memory problems', 'dishonest', 'unlovable', 'hardworking']],
    'physical_sensations' => ['title' => 'Physical Sensations', 'items' => ['abdominal pain', 'numbness', 'nausea', 'palpitation', 'excessive sweating', 'hear things', 'flushes', 'fatigue', 'tension', 'sexual disturbance', 'watery eyes', 'headaches', 'dizziness', 'unable to relax', 'visual disturbance', 'hearing problems']],
    'childhood_adolescence' => ['title' => 'Childhood / Adolescence', 'items' => ['happy childhood', 'severely punished', 'school problems', 'severely bullied or teased', 'not enough friends', 'death in family', 'unhappy childhood', 'strong religious conviction', 'drug use', 'financial problems', 'sexually abused', 'medical problems', 'ignored', 'legal troubles', 'use alcohol']],
    'behaviours' => ['title' => 'Behaviours', 'items' => ['overeat', 'suicidal attempts', 'phobic avoidance', 'take too many risks', 'concentration difficulties', 'insomnia', 'loss of control', 'spend too much money', 'crying', 'smoke', 'take drugs', 'aggressive disorder', 'lazy', 'procrastination', 'odd behavior', 'work too hard', 'unassertiveness', 'sleep disturbance']],
    'feelings' => ['title' => 'Feelings', 'items' => ['angry', 'excited', 'relaxed', 'restless', 'hopeful', 'guilty', 'envious', 'energetic', 'shameful', 'fearful', 'contented', 'lonely', 'tense', 'bored', 'hopeless', 'regretful', 'jealous', 'helpless', 'happy', 'anxious', 'depressed', 'sad', 'annoyed', 'unhappy', 'panic']],
    'images' => ['title' => 'Images', 'items' => ['being happy', 'being trapped', 'being in charge', 'being hurt', 'succeeding', 'being aggressive', 'being promiscuous', 'failing', 'being laughed at', 'losing control', 'not coping', 'hurting others', 'being talked about', 'being helpless', 'being followed']]
];
$escape = static function ($value) {
    return htmlspecialchars((string) $value, ENT_QUOTES, 'UTF-8');
};
$readText = static function ($value) {
    return is_scalar($value) ? trim((string) $value) : '';
};

if (empty($_SESSION['intake_assessment_csrf'])) {
    $_SESSION['intake_assessment_csrf'] = bin2hex(random_bytes(32));
}
$csrfToken = $_SESSION['intake_assessment_csrf'];
$existingStatement = $conn->prepare("SELECT a.user_id, a.assessment_id, a.student_name, a.student_age, a.assessment_date,
    a.responses_json, a.submitted_at, a.status, a.is_high_risk, a.risk_flags, a.consent_given,
    a.counselor_action_status, a.counselor_notes, a.reviewed_by, reviewer.name AS reviewed_by_name
    FROM intake_assessments AS a
    LEFT JOIN users AS reviewer ON reviewer.user_id = a.reviewed_by
    WHERE a.user_id = ?
    ORDER BY a.submitted_at DESC, a.assessment_id DESC LIMIT 1");
if ($existingStatement === false) {
    die('Unable to load your questionnaire.');
}
$existingStatement->bind_param('i', $userId);
if (!$existingStatement->execute()) {
    die('Unable to load your questionnaire.');
}
$existingAssessment = $existingStatement->get_result()->fetch_assoc();
$existingStatement->close();
$savedResponses = $existingAssessment ? json_decode((string) ($existingAssessment['responses_json'] ?? '{}'), true) : [];
if (!is_array($savedResponses)) {
    $savedResponses = [];
}
$formResponses = $savedResponses;
$assessmentDate = (string) ($existingAssessment['assessment_date'] ?? date('Y-m-d'));
$consentGiven = (int) ($existingAssessment['consent_given'] ?? 0) === 1;
$errorMessage = '';
$feedback = $_SESSION['intake_assessment_feedback'] ?? null;
unset($_SESSION['intake_assessment_feedback']);
$confirmation = $_SESSION['intake_assessment_confirmation'] ?? null;
unset($_SESSION['intake_assessment_confirmation']);

if ($_SERVER['REQUEST_METHOD'] === 'POST' && isset($_POST['assessment_action'])) {
    $submittedToken = $_POST['csrf_token'] ?? '';
    if (!is_string($submittedToken) || !hash_equals($csrfToken, $submittedToken)) {
        http_response_code(403);
        exit('Invalid request token.');
    }
    $action = (string) $_POST['assessment_action'];
    if (!in_array($action, ['draft', 'submit'], true)) {
        http_response_code(400);
        exit('Invalid questionnaire action.');
    }
    $consentGiven = isset($_POST['consent_given']) && $_POST['consent_given'] === '1';
    $assessmentDate = date('Y-m-d');
    $submittedResponses = $_POST['responses'] ?? [];
    if (!is_array($submittedResponses)) {
        $submittedResponses = [];
        $errorMessage = 'Please submit the checklist fields in the expected format.';
    }

    $formResponses = [];
    foreach ($questionGroups as $groupKey => $group) {
        $submittedGroup = $submittedResponses[$groupKey] ?? [];
        if (!is_array($submittedGroup)) {
            $submittedGroup = [];
        }
        foreach ($group['fields'] as $fieldKey => $field) {
            $value = $submittedGroup[$fieldKey] ?? '';
            if (in_array($field['type'], ['yes_no', 'yes_no_details', 'choices_details'], true)) {
                $answer = is_array($value) ? ($value['answer'] ?? '') : $value;
                $details = is_array($value) ? ($value['details'] ?? '') : '';
                $choices = $field['choices'] ?? ['Yes', 'No'];
                $answer = in_array($answer, $choices, true) ? $answer : '';
                if ($field['type'] === 'yes_no') {
                    $formResponses[$groupKey][$fieldKey] = $answer;
                } else {
                    $formResponses[$groupKey][$fieldKey] = ['answer' => $answer, 'details' => $readText($details)];
                }
            } else {
                $formResponses[$groupKey][$fieldKey] = $readText($value);
            }
        }
    }

    $submittedChecklists = $submittedResponses['checklists'] ?? [];
    if (!is_array($submittedChecklists)) {
        $submittedChecklists = [];
    }
    foreach ($checklistGroups as $checklistKey => $checklist) {
        $submittedChecklist = $submittedChecklists[$checklistKey] ?? [];
        if (!is_array($submittedChecklist)) {
            $submittedChecklist = [];
        }
        $selectedItems = $submittedChecklist['selected'] ?? [];
        if (!is_array($selectedItems)) {
            $selectedItems = [];
        }
        $selectedItems = array_values(array_unique(array_filter($selectedItems, static function ($item) use ($checklist) {
            return is_string($item) && in_array($item, $checklist['items'], true);
        })));
        $formResponses['checklists'][$checklistKey] = [
            'selected' => $selectedItems,
            'other' => $readText($submittedChecklist['other'] ?? '')
        ];
    }

    if (!$consentGiven) {
        $errorMessage = 'Please review the confidentiality notice and provide consent before continuing.';
    }

    if ($errorMessage === '') {
        $labels = ['sections' => [], 'fields' => [], 'checklists' => []];
        foreach ($questionGroups as $groupKey => $group) {
            $labels['sections'][$groupKey] = $group['title'];
            foreach ($group['fields'] as $fieldKey => $field) {
                $labels['fields'][$groupKey][$fieldKey] = $field['label'];
            }
        }
        foreach ($checklistGroups as $checklistKey => $checklist) {
            $labels['checklists'][$checklistKey] = $checklist['title'];
        }
        $formResponses['_labels'] = $labels;
        $formResponses['_consent_given'] = true;
        $responsesJson = json_encode($formResponses, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES);
        if ($responsesJson === false) {
            $errorMessage = 'Unable to save the questionnaire responses.';
        } else {
            $isSubmitted = $action === 'submit';
            $assessmentStatus = $isSubmitted ? 'submitted' : 'draft';
            $riskFlags = [];
            $riskChecks = [
                ['thoughts', 'suicidal ideas'],
                ['behaviours', 'suicidal attempts'],
                ['physical_sensations', 'hear things'],
                ['childhood_adolescence', 'sexually abused'],
                ['images', 'hurting others']
            ];
            foreach ($riskChecks as [$checklistKey, $riskItem]) {
                $selected = $formResponses['checklists'][$checklistKey]['selected'] ?? [];
                if (in_array($riskItem, $selected, true)) {
                    $riskFlags[] = $riskItem;
                }
            }
            $isHighRisk = count($riskFlags) > 0;
            $riskFlagsText = $isHighRisk ? implode(', ', $riskFlags) : null;
            $studentAge = $age;
            $submittedAt = $isSubmitted ? date('Y-m-d H:i:s') : null;
            $saveStatement = $conn->prepare("INSERT INTO intake_assessments
                (user_id, student_name, student_age, assessment_date, responses_json, submitted_at, status, is_high_risk, risk_flags, consent_given)
                VALUES (?, ?, ?, ?, ?, ?, ?, ?, ?, ?)
                ON DUPLICATE KEY UPDATE student_name = VALUES(student_name), student_age = VALUES(student_age),
                 assessment_date = VALUES(assessment_date), responses_json = VALUES(responses_json),
                 submitted_at = VALUES(submitted_at), status = VALUES(status), is_high_risk = VALUES(is_high_risk),
                 risk_flags = VALUES(risk_flags), consent_given = VALUES(consent_given)");
            if ($saveStatement === false) {
                die('Unable to prepare the questionnaire save.');
            }
            $saveStatement->bind_param(
                'issssssisi',
                $userId,
                $name,
                $studentAge,
                $assessmentDate,
                $responsesJson,
                $submittedAt,
                $assessmentStatus,
                $isHighRisk,
                $riskFlagsText,
                $consentGiven
            );
            if (!$saveStatement->execute()) {
                $saveStatement->close();
                die('Unable to save your questionnaire.');
            }
            $saveStatement->close();

            $idStatement = $conn->prepare('SELECT assessment_id FROM intake_assessments WHERE user_id = ? LIMIT 1');
            if ($idStatement === false) {
                die('Unable to load the saved questionnaire record.');
            }
            $idStatement->bind_param('i', $userId);
            if (!$idStatement->execute()) {
                die('Unable to load the saved questionnaire record.');
            }
            $savedAssessmentId = (int) ($idStatement->get_result()->fetch_assoc()['assessment_id'] ?? 0);
            $idStatement->close();

            if ($isSubmitted) {
                require_once __DIR__ . '/activity-log-schema.php';
                logActivity($conn, $userId, $name, 'Student', 'Assessment Submitted', 'Submitted an intake interview assessment.');
                if ($isHighRisk) {
                    $summary = 'Checklist risk indicators: ' . implode(', ', $riskFlags) . '.';
                    $notificationStatement = $conn->prepare("INSERT INTO counselor_notifications
                        (assessment_id, student_id, student_name, alert_level, summary, is_read)
                        VALUES (?, ?, ?, 'HIGH PRIORITY', ?, 0)
                        ON DUPLICATE KEY UPDATE student_name = VALUES(student_name), summary = VALUES(summary),
                        is_read = 0, created_at = CURRENT_TIMESTAMP");
                    if ($notificationStatement === false) {
                        die('Unable to create the counsellor safety alert.');
                    }
                    $notificationStatement->bind_param('iiss', $savedAssessmentId, $userId, $name, $summary);
                    if (!$notificationStatement->execute()) {
                        die('Unable to create the counsellor safety alert.');
                    }
                    $notificationStatement->close();
                    logActivity($conn, $userId, $name, 'Student', 'High-Risk Assessment', 'Safety indicators triggered: ' . implode(', ', $riskFlags) . '.');
                } else {
                    $clearNotification = $conn->prepare("UPDATE counselor_notifications SET is_read = 1
                        WHERE assessment_id = ? AND alert_level = 'HIGH PRIORITY'");
                    if ($clearNotification === false) {
                        die('Unable to update counsellor notifications.');
                    }
                    $clearNotification->bind_param('i', $savedAssessmentId);
                    if (!$clearNotification->execute()) {
                        die('Unable to update counsellor notifications.');
                    }
                    $clearNotification->close();
                }
                $_SESSION['intake_assessment_confirmation'] = [
                    'submitted' => true,
                    'high_risk' => $isHighRisk,
                    'risk_flags' => $riskFlags
                ];
                header('Location: assessments.php?submitted=1');
                exit();
            }

            $_SESSION['intake_assessment_feedback'] = 'Your draft was saved. Your answers will be restored when you return.';
            header('Location: assessments.php?draft=1');
            exit();
        }
    }
}

$escape = static function ($value) {
    return htmlspecialchars((string) $value, ENT_QUOTES, 'UTF-8');
};
$existingStatus = (string) ($existingAssessment['status'] ?? 'draft');
?>
<!DOCTYPE html>
<html lang="en">
<head>
    <meta charset="UTF-8">
    <meta name="viewport" content="width=device-width, initial-scale=1.0">
    <title>Self-Assessment Checklists - H.O.P.E.</title>
    <link rel="stylesheet" href="../assets/css/assessments.css">
</head>
<body class="dashboard-page student-dashboard">
    <aside class="sidebar">
        <div class="sidebar-brand"><a href="student-homepage.php" class="brand-link"><img src="../images/hope-logo.png" alt="H.O.P.E. Logo" class="sidebar-logo"></a></div>
        <div class="sidebar-user">
            <div class="user-avatar-sm">
                <?php if ($photo !== ''): ?><img src="<?= $escape($photo) ?>" alt="<?= $escape($name) ?>">
                <?php else: ?><span class="avatar-initials"><?= $escape(strtoupper(substr($name, 0, 1))) ?></span><?php endif; ?>
            </div>
            <div class="user-details"><h4 class="user-name"><?= $escape($name) ?></h4><span class="user-role">STUDENT</span></div>
        </div>
        <nav class="sidebar-nav">
            <span class="nav-section-title">MAIN NAVIGATION</span>
            <ul class="nav-list">
                <li><a href="student-homepage.php" class="nav-item"><svg class="nav-icon" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2" stroke-linecap="round" stroke-linejoin="round" aria-hidden="true"><rect x="3" y="3" width="7" height="7"></rect><rect x="14" y="3" width="7" height="7"></rect><rect x="14" y="14" width="7" height="7"></rect><rect x="3" y="14" width="7" height="7"></rect></svg><span>Dashboard</span></a></li>
                <li><a href="book-an-appointment.php" class="nav-item"><svg class="nav-icon" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2" stroke-linecap="round" stroke-linejoin="round" aria-hidden="true"><rect x="3" y="4" width="18" height="18" rx="2" ry="2"></rect><line x1="16" y1="2" x2="16" y2="6"></line><line x1="8" y1="2" x2="8" y2="6"></line><line x1="3" y1="10" x2="21" y2="10"></line></svg><span>Book Appointment</span></a></li>
                <li><a href="assessments.php" class="nav-item active" aria-current="page"><svg class="nav-icon" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2" stroke-linecap="round" stroke-linejoin="round" aria-hidden="true"><rect x="5" y="4" width="14" height="18" rx="2"></rect><path d="M9 4V3h6v1M8 11h8M8 15h8"></path></svg><span>Assessments</span></a></li>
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
            <div class="header-titles">
                <span class="header-badge">STUDENT PORTAL</span>
                <h1 class="header-title">SELF-ASSESSMENT CHECKLISTS</h1>
                <p class="header-subtitle">A confidential checklist to help your Guidance Counsellor understand how to support you.</p>
            </div>
        </header>
        <?php if (is_string($feedback) && $feedback !== ''): ?>
            <div class="intake-feedback intake-feedback-success" role="status"><?= $escape($feedback) ?></div>
        <?php endif; ?>
        <?php if ($errorMessage !== ''): ?>
            <div class="intake-feedback intake-feedback-error" role="alert"><?= $escape($errorMessage) ?></div>
        <?php endif; ?>
        <?php if (is_array($confirmation) && !empty($confirmation['submitted'])): ?>
            <div class="intake-feedback intake-feedback-success" role="status">Your Self-Assessment Checklists have been submitted to the Guidance Counsellor.</div>
            <?php if (!empty($confirmation['high_risk'])): ?>
                <section class="crisis-support-banner" role="alert" aria-labelledby="crisis-support-title">
                    <div><span class="crisis-eyebrow">IMMEDIATE SUPPORT</span><h2 id="crisis-support-title">Crisis Support &amp; Campus Emergency</h2></div>
                    <p>Your answers indicate you may need immediate support. Please contact a trusted person and connect with a Guidance Counsellor now. Your safety is important.</p>
                    <ul>
                        <li><strong>Philippines NCMH Crisis Hotline:</strong> 1553</li>
                        <li><strong>NCMH mobile hotline:</strong> 0917-899-8727</li>
                        <li><strong>Emergency:</strong> 911</li>
                        <li><strong>On campus:</strong> Contact the campus Guidance Office or campus emergency personnel.</li>
                    </ul>
                    <div class="crisis-actions">
                        <button type="button" class="crisis-chat-button" data-open-chat>Open Guidance Chat</button>
                        <a href="book-an-appointment.php" class="crisis-appointment-button">Book an Appointment</a>
                    </div>
                </section>
            <?php endif; ?>
        <?php endif; ?>
        <?php
        $counselorActionStatus = trim((string) ($existingAssessment['counselor_action_status'] ?? ''));
        $counselorResponseNotes = trim((string) ($existingAssessment['counselor_notes'] ?? ''));
        $reviewedById = (int) ($existingAssessment['reviewed_by'] ?? 0);
        $reviewedByName = trim((string) ($existingAssessment['reviewed_by_name'] ?? ''));
        ?>
        <?php if ($counselorActionStatus !== '' || $counselorResponseNotes !== ''): ?>
            <section class="intake-section counselor-response-card" aria-labelledby="counselor-response-title">
                <div class="counselor-response-heading">
                    <h2 id="counselor-response-title">Counsellor Response &amp; Follow-Up</h2>
                    <span class="counselor-action-badge"><?= $escape($counselorActionStatus !== '' ? $counselorActionStatus : 'Response added') ?></span>
                </div>
                <h3>Counsellor Notes / Action Plan</h3>
                <p class="counselor-response-notes"><?= $counselorResponseNotes !== '' ? nl2br($escape($counselorResponseNotes)) : 'No notes or action plan have been added yet.' ?></p>
                <p class="counselor-reviewed-by"><strong>Reviewed By:</strong> <?= $escape($reviewedByName !== '' ? $reviewedByName : 'Not assigned') ?></p>
                <button type="button" class="assessment-response-message" data-open-chat <?= $reviewedById > 0 ? 'data-chat-contact-id="' . $reviewedById . '"' : '' ?>>Message Counsellor</button>
            </section>
        <?php endif; ?>

        <form class="intake-form" method="POST" action="assessments.php" data-assessment-form>
            <input type="hidden" name="csrf_token" value="<?= $escape($csrfToken) ?>">
            <div class="assessment-progress">
                <div class="assessment-progress-heading"><strong>Self-Assessment Checklists</strong><span><?= $existingStatus === 'submitted' ? 'Submitted assessment &bull; edits are saved when submitted' : 'Draft status: ' . $escape(ucfirst($existingStatus)) ?></span></div>
                <div class="assessment-progress-track" role="progressbar" aria-label="Questionnaire progress" aria-valuemin="1" aria-valuemax="1" aria-valuenow="1"><span></span></div>
                <ol class="assessment-step-list" aria-label="Questionnaire steps"><li class="is-current"><span aria-current="step" aria-label="Self-Assessment Checklists">1</span></li></ol>
            </div>
            <section class="intake-section privacy-consent-section">
                <h2>Data Privacy &amp; Confidentiality</h2>
                <p>What you share in this intake is strictly confidential and is accessible to authorized Guidance Counsellors for support and care. If there is an immediate risk of self-harm, harm to another person, or another urgent safety concern, the counsellor may need to involve appropriate trusted people or emergency services to help keep you safe.</p>
                <p class="consent-warning" data-consent-warning role="alert" hidden>Please check the consent box before continuing to the questionnaire.</p>
                <label class="privacy-consent-option"><input type="checkbox" name="consent_given" value="1" data-consent-checkbox <?= $consentGiven ? 'checked' : '' ?>> I have read and understand this notice, and I consent to continue.</label>
            </section>
            <section class="intake-section student-header-section">
                <h2>Student Header Info</h2>
                <div class="intake-field-grid">
                    <div class="intake-field"><label for="student-name">Name</label><input id="student-name" type="text" value="<?= $escape($name) ?>" readonly></div>
                    <div class="intake-field"><label for="student-age">Age</label><input id="student-age" type="text" value="<?= $escape($age) ?>" readonly></div>
                </div>
            </section>
            <section class="intake-section">
                <h2>Self-Assessment Checklists</h2>
                <p class="intake-section-intro">Select any items that describe your experiences. You may leave a category blank.</p>
                <div class="intake-checklist-grid">
                    <?php foreach ($checklistGroups as $checklistKey => $checklist): $checkedItems = $formResponses['checklists'][$checklistKey]['selected'] ?? []; if (!is_array($checkedItems)) { $checkedItems = []; } ?>
                        <fieldset class="intake-checklist">
                            <legend><?= $escape($checklist['title']) ?></legend>
                            <div class="intake-checkbox-grid">
                                <?php foreach ($checklist['items'] as $item): ?>
                                    <label class="intake-checkbox-option"><input type="checkbox" name="responses[checklists][<?= $escape($checklistKey) ?>][selected][]" value="<?= $escape($item) ?>" <?= in_array($item, $checkedItems, true) ? 'checked' : '' ?>><span><?= $escape($item) ?></span></label>
                                <?php endforeach; ?>
                            </div>
                            <label class="intake-other-label" for="intake-other-<?= $escape($checklistKey) ?>">Others, please specify</label>
                            <input id="intake-other-<?= $escape($checklistKey) ?>" type="text" name="responses[checklists][<?= $escape($checklistKey) ?>][other]" value="<?= $escape($formResponses['checklists'][$checklistKey]['other'] ?? '') ?>">
                        </fieldset>
                    <?php endforeach; ?>
                </div>
            </section>
            <div class="intake-form-actions assessment-wizard-actions">
                <button type="submit" class="assessment-save-draft" name="assessment_action" value="draft" formnovalidate>Save Draft</button>
                <button type="submit" class="intake-submit" name="assessment_action" value="submit">Submit Assessment</button>
            </div>
        </form>
    </main>
    <script src="../assets/js/animations.js" defer></script>
    <script src="../assets/js/sidebar.js" defer></script>
    <script src="../assets/js/intake-assessment.js" defer></script>
    <?php require_once __DIR__ . '/chat-widget.php'; renderFloatingChatWidget($conn); ?>
</body>
</html>
