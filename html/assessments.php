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

$questionGroups = [
    'personal_psychosocial' => [
        'title' => '1. Personal / Psycho-Social',
        'fields' => [
            'father_name' => ['label' => "Father's Name", 'type' => 'text'],
            'father_age' => ['label' => "Father's Age", 'type' => 'text'],
            'father_occupation' => ['label' => "Father's Occupation", 'type' => 'text'],
            'father_personality_attitude' => ['label' => "Father's personality & attitude towards you", 'type' => 'textarea'],
            'mother_name' => ['label' => "Mother's Name", 'type' => 'text'],
            'mother_age' => ['label' => "Mother's Age", 'type' => 'text'],
            'mother_occupation' => ['label' => "Mother's Occupation", 'type' => 'text'],
            'mother_personality_attitude' => ['label' => "Mother's personality & attitude towards you", 'type' => 'textarea'],
            'siblings_count' => ['label' => 'No. of siblings', 'type' => 'text'],
            'siblings_significant_details' => ['label' => 'Significant detail about siblings', 'type' => 'textarea'],
            'parents_loved_and_respected' => ['label' => 'Did you feel loved and respected by your parents?', 'type' => 'choices_details', 'choices' => ['Yes', 'Sometimes', 'No', 'Prefer not to say']],
            'special_talents_skills' => ['label' => 'Special talents/skills you are proud of', 'type' => 'textarea'],
            'would_like_to_start' => ['label' => 'What would you like to start doing?', 'type' => 'textarea'],
            'would_like_to_stop' => ['label' => 'What would you like to stop doing?', 'type' => 'textarea'],
            'free_time' => ['label' => 'How is your free time spent?', 'type' => 'textarea'],
            'hobbies_leisure' => ['label' => 'Hobbies/leisure activities enjoyed', 'type' => 'textarea'],
            'wishes' => ['label' => 'Wishes', 'type' => 'textarea']
        ]
    ],
    'mental_intellectual' => [
        'title' => '2. Mental / Intellectual',
        'fields' => [
            'scholastic_strengths' => ['label' => 'Scholastic strengths (favorite subjects)', 'type' => 'textarea'],
            'scholastic_weaknesses' => ['label' => 'Scholastic weaknesses (difficult subjects)', 'type' => 'textarea'],
            'craziest_thoughts_ideas' => ['label' => 'Unusual, racing, or hard-to-control thoughts', 'type' => 'textarea'],
            'repeated_thoughts' => ['label' => 'Bothered by repeated thoughts?', 'type' => 'yes_no_details', 'choices' => ['Yes', 'No']],
            'worries_affecting_mood_behavior' => ['label' => 'Worries negatively affecting mood or behavior', 'type' => 'textarea']
        ]
    ],
    'physical' => [
        'title' => '3. Physical',
        'fields' => [
            'physical_health_concerns' => ['label' => 'Current physical health concerns', 'type' => 'textarea'],
            'weight_problems' => ['label' => 'Problems with weight', 'type' => 'yes_no_details', 'choices' => ['Yes', 'No']],
            'physical_exercise' => ['label' => 'Regular physical exercise (type & frequency)', 'type' => 'textarea'],
            'health_problems_self_or_family' => ['label' => 'Significant health problems in self or family', 'type' => 'textarea'],
            'surgery_history' => ['label' => 'Physical surgery history (include dates)', 'type' => 'textarea']
        ]
    ],
    'interpersonal_relationships' => [
        'title' => '4. Interpersonal Relationships',
        'fields' => [
            'make_and_keep_friends' => ['label' => 'Do you make & keep friends easily?', 'type' => 'yes_no', 'choices' => ['Yes', 'No']],
            'dating_in_school' => ['label' => 'Did you date much in high school / college?', 'type' => 'yes_no', 'choices' => ['Yes', 'No']],
            'bullied_or_teased' => ['label' => 'Were you ever bullied or severely teased?', 'type' => 'yes_no', 'choices' => ['Yes', 'No']],
            'private_thoughts_friends' => ['label' => 'Do you have one or more friends to share private thoughts with?', 'type' => 'yes_no', 'choices' => ['Yes', 'No']],
            'intimate_relationship' => ['label' => 'Have you experienced an intimate relationship?', 'type' => 'yes_no', 'choices' => ['Yes', 'No']]
        ]
    ],
    'spiritual_moral' => [
        'title' => '5. Spiritual / Moral',
        'fields' => [
            'distinguish_right_wrong' => ['label' => 'Can you distinguish between right and wrong action?', 'type' => 'choices_details', 'choices' => ['Yes', 'Sometimes', 'No', 'Prefer not to say']],
            'who_taught_right_wrong' => ['label' => 'Who taught you right vs. wrong?', 'type' => 'textarea'],
            'family_code_of_conduct' => ['label' => 'Family code of conduct', 'type' => 'textarea'],
            'pause_meditate_reflect' => ['label' => 'Do you regularly pause, meditate, and reflect?', 'type' => 'choices_details', 'choices' => ['Yes', 'Sometimes', 'No', 'Prefer not to say']],
            'aware_of_gods_presence' => ['label' => "Are you aware of God's presence in your life?", 'type' => 'choices_details', 'choices' => ['Yes', 'Sometimes', 'No', 'Prefer not to say']],
            'nurture_relationship' => ['label' => 'Activities to nurture this relationship', 'type' => 'textarea'],
            'music_enjoyed' => ['label' => 'Music enjoyed', 'type' => 'textarea'],
            'reading_materials_subjects' => ['label' => 'Reading materials/subjects enjoyed', 'type' => 'textarea']
        ]
    ]
];
$checklistGroups = [
    'thoughts' => ['title' => 'Thoughts', 'items' => ['intelligent', 'stupid', 'considerate', 'confused', 'ugly', 'loyal', 'naive', 'trustworthy', 'incomplete', 'unattractive', 'confident', 'suicidal ideas', 'sensitive', 'evil', 'honest', 'full of regrets', 'attractive', 'useless', 'ambitious', 'lazy', 'memory problems', 'dishonest', 'unlovable', 'hardworking']],
    'physical_sensations' => ['title' => 'Physical Sensations', 'items' => ['abdominal pain', 'numbness', 'nausea', 'palpitation', 'excessive sweating', 'hear things', 'flushes', 'fatigue', 'tension', 'sexual disturbance', 'watery eyes', 'headaches', 'dizziness', 'unable to relax', 'visual disturbance', 'hearing problems']],
    'childhood_adolescence' => ['title' => 'Childhood / Adolescence', 'items' => ['happy childhood', 'severely punished', 'school problems', 'severely bullied or teased', 'not enough friends', 'death in family', 'unhappy childhood', 'strong religious conviction', 'drug use', 'financial problems', 'sexually abused', 'medical problems', 'ignored', 'legal troubles', 'use alcohol']],
    'behaviours' => ['title' => 'Behaviours', 'items' => ['overeat', 'suicidal attempts', 'phobic avoidance', 'take too many risks', 'concentration difficulties', 'insomnia', 'loss of control', 'spend too much money', 'crying', 'smoke', 'take drugs', 'aggressive disorder', 'lazy', 'procrastination', 'odd behavior', 'work too hard', 'unassertiveness', 'sleep disturbance']],
    'feelings' => ['title' => 'Feelings', 'items' => ['angry', 'excited', 'relaxed', 'restless', 'hopeful', 'guilty', 'envious', 'energetic', 'shameful', 'fearful', 'contented', 'lonely', 'tense', 'bored', 'hopeless', 'regretful', 'jealous', 'helpless', 'happy', 'anxious', 'depressed', 'sad', 'annoyed', 'unhappy', 'panic']],
    'images' => ['title' => 'Images', 'items' => ['being happy', 'being trapped', 'being in charge', 'being hurt', 'succeeding', 'being aggressive', 'being promiscuous', 'failing', 'being laughed at', 'losing control', 'not coping', 'hurting others', 'being talked about', 'being helpless', 'being followed']]
];
$preferredDays = ['Monday', 'Tuesday', 'Wednesday', 'Thursday', 'Friday'];
$preferredTimeSlots = ['8:30 am', '9:30 am', '10:30 am', '1:30 pm', '2:30 pm', '3:30 pm', '4:30 pm'];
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
$existingStatement = $conn->prepare('SELECT * FROM intake_assessments WHERE user_id = ? LIMIT 1');
if ($existingStatement === false) {
    die('Unable to load your questionnaire.');
}
$existingStatement->bind_param('i', $userId);
if (!$existingStatement->execute()) {
    die('Unable to load your questionnaire.');
}
$existingAssessment = $existingStatement->get_result()->fetch_assoc();
$existingStatement->close();
$savedResponses = $existingAssessment ? json_decode((string) $existingAssessment['responses_json'], true) : [];
if (!is_array($savedResponses)) {
    $savedResponses = [];
}
$formResponses = $savedResponses;
$courseYear = (string) ($existingAssessment['course_year'] ?? '');
$assessmentDate = (string) ($existingAssessment['assessment_date'] ?? date('Y-m-d'));
$presentingConcern = (string) ($existingAssessment['presenting_concern'] ?? '');
$baselineScore = (int) ($existingAssessment['baseline_score'] ?? 5);
$preferredDay = (string) ($existingAssessment['preferred_day'] ?? '');
$preferredTimeSlot = (string) ($existingAssessment['preferred_time_slot'] ?? '');
$consentGiven = (int) ($existingAssessment['consent_given'] ?? 0) === 1;
$currentStep = filter_var($_GET['step'] ?? 1, FILTER_VALIDATE_INT);
$currentStep = $currentStep !== false ? max(1, min(6, $currentStep)) : 1;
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
    $currentStep = filter_var($_POST['current_step'] ?? 1, FILTER_VALIDATE_INT);
    $currentStep = $currentStep !== false ? max(1, min(6, $currentStep)) : 1;
    $consentGiven = isset($_POST['consent_given']) && $_POST['consent_given'] === '1';
    $courseYear = $readText($_POST['course_year'] ?? '');
    $assessmentDate = $readText($_POST['assessment_date'] ?? '');
    $assessmentDate = $assessmentDate !== '' ? $assessmentDate : date('Y-m-d');
    $presentingConcern = $readText($_POST['presenting_concern'] ?? '');
    $baselineInput = $readText($_POST['baseline_score'] ?? '');
    $baselineScore = $baselineInput === '' ? 0 : (int) $baselineInput;
    $preferredDay = $readText($_POST['preferred_day'] ?? '');
    $preferredTimeSlot = $readText($_POST['preferred_time_slot'] ?? '');
    $submittedResponses = $_POST['responses'] ?? [];
    if (!is_array($submittedResponses)) {
        $submittedResponses = [];
        $errorMessage = 'Please submit the questionnaire fields in the expected format.';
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

    $dateValue = DateTime::createFromFormat('!Y-m-d', $assessmentDate);
    if (!$consentGiven) {
        $errorMessage = 'Please review the confidentiality notice and provide consent before continuing.';
    } elseif ($courseYear !== '' && strlen($courseYear) > 255) {
        $errorMessage = 'Course and Year must be 255 characters or fewer.';
    } elseif (!$dateValue || $dateValue->format('Y-m-d') !== $assessmentDate) {
        $errorMessage = 'Choose a valid assessment date.';
    } elseif ($baselineInput !== '' && ($baselineScore < 1 || $baselineScore > 10)) {
        $errorMessage = 'Choose a baseline rating from 1 to 10.';
    } elseif ($action === 'submit' && ($courseYear === '' || $presentingConcern === '' || $baselineInput === '' || $baselineScore < 1 || $baselineScore > 10 || !in_array($preferredDay, $preferredDays, true) || !in_array($preferredTimeSlot, $preferredTimeSlots, true))) {
        $errorMessage = 'Complete your course and year, presenting concern, baseline rating, and preferred appointment schedule before submitting.';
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
            if ($isSubmitted) {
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
                if ($baselineScore >= 9) {
                    $riskFlags[] = 'Baseline rating ' . $baselineScore . '/10';
                }
            }
            $isHighRisk = count($riskFlags) > 0;
            $riskFlagsText = $isHighRisk ? implode(', ', $riskFlags) : null;
            $studentAge = $age;
            $baselineForDb = $baselineInput === '' ? null : $baselineScore;
            $saveStatement = $conn->prepare("INSERT INTO intake_assessments
                (user_id, student_name, student_age, course_year, assessment_date, presenting_concern, baseline_score,
                 responses_json, preferred_day, preferred_time_slot, status, is_high_risk, risk_flags, consent_given)
                VALUES (?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?)
                ON DUPLICATE KEY UPDATE student_name = VALUES(student_name), student_age = VALUES(student_age),
                 course_year = VALUES(course_year), assessment_date = VALUES(assessment_date),
                 presenting_concern = VALUES(presenting_concern), baseline_score = VALUES(baseline_score),
                 responses_json = VALUES(responses_json), preferred_day = VALUES(preferred_day),
                 preferred_time_slot = VALUES(preferred_time_slot), status = VALUES(status),
                 is_high_risk = VALUES(is_high_risk), risk_flags = VALUES(risk_flags),
                 consent_given = VALUES(consent_given),
                 submitted_at = IF(VALUES(status) = 'submitted', CURRENT_TIMESTAMP, NULL)");
            if ($saveStatement === false) {
                die('Unable to prepare the questionnaire save.');
            }
            $saveStatement->bind_param(
                'isssssissssisi',
                $userId,
                $name,
                $studentAge,
                $courseYear,
                $assessmentDate,
                $presentingConcern,
                $baselineForDb,
                $responsesJson,
                $preferredDay,
                $preferredTimeSlot,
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
                    $summary = 'Baseline rating: ' . $baselineScore . '/10. Risk indicators: ' . implode(', ', $riskFlags) . '.';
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
            header('Location: assessments.php?step=' . $currentStep . '&draft=1');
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
    <title>Intake Interview - H.O.P.E.</title>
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
                <h1 class="header-title">INTAKE INTERVIEW QUESTIONNAIRE</h1>
                <p class="header-subtitle">A confidential questionnaire to help your Guidance Counsellor understand how to support you.</p>
            </div>
        </header>
        <?php if (is_string($feedback) && $feedback !== ''): ?>
            <div class="intake-feedback intake-feedback-success" role="status"><?= $escape($feedback) ?></div>
        <?php endif; ?>
        <?php if ($errorMessage !== ''): ?>
            <div class="intake-feedback intake-feedback-error" role="alert"><?= $escape($errorMessage) ?></div>
        <?php endif; ?>
        <?php if (is_array($confirmation) && !empty($confirmation['submitted'])): ?>
            <div class="intake-feedback intake-feedback-success" role="status">Your Intake Interview Questionnaire has been submitted to the Guidance Counsellor.</div>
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

        <form class="intake-form" method="POST" action="assessments.php" data-intake-wizard data-current-step="<?= $currentStep ?>">
            <input type="hidden" name="csrf_token" value="<?= $escape($csrfToken) ?>">
            <input type="hidden" name="current_step" value="<?= $currentStep ?>" data-current-step-input>
            <div class="assessment-progress">
                <div class="assessment-progress-heading"><strong data-step-label>Step <?= $currentStep ?> of 6</strong><span><?= $existingStatus === 'submitted' ? 'Submitted assessment · edits are saved when submitted' : 'Draft status: ' . $escape(ucfirst($existingStatus)) ?></span></div>
                <div class="assessment-progress-track" role="progressbar" aria-label="Questionnaire progress" aria-valuemin="1" aria-valuemax="6" aria-valuenow="<?= $currentStep ?>" data-progress-track><span data-progress-fill></span></div>
                <ol class="assessment-step-list" aria-label="Questionnaire steps">
                    <?php for ($step = 1; $step <= 6; $step++): ?><li><button type="button" data-step-indicator="<?= $step ?>" aria-label="Go to step <?= $step ?>"><?= $step ?></button></li><?php endfor; ?>
                </ol>
            </div>

            <section class="assessment-step-panel" data-assessment-step="1">
                <div class="intake-section privacy-consent-section">
                    <h2>Data Privacy &amp; Confidentiality</h2>
                    <p>What you share in this intake is strictly confidential and is accessible to authorized Guidance Counsellors for support and care. If there is an immediate risk of self-harm, harm to another person, or another urgent safety concern, the counsellor may need to involve appropriate trusted people or emergency services to help keep you safe.</p>
                    <p class="consent-warning" data-consent-warning role="alert" hidden>Please check the consent box before continuing to the questionnaire.</p>
                    <label class="privacy-consent-option"><input type="checkbox" name="consent_given" value="1" data-consent-checkbox <?= $consentGiven ? 'checked' : '' ?>> I have read and understand this notice, and I consent to continue.</label>
                </div>
                <section class="intake-section">
                    <h2>Student Header Info</h2>
                    <div class="intake-field-grid">
                        <div class="intake-field"><label for="student-name">Name</label><input id="student-name" type="text" value="<?= $escape($name) ?>" readonly></div>
                        <div class="intake-field"><label for="student-age">Age</label><input id="student-age" type="text" value="<?= $escape($age) ?>" readonly></div>
                        <div class="intake-field"><label for="course-year">Course &amp; Year</label><input id="course-year" type="text" name="course_year" maxlength="255" value="<?= $escape($courseYear) ?>" data-final-required="Course & Year"></div>
                        <div class="intake-field"><label for="assessment-date">Date</label><input id="assessment-date" type="date" name="assessment_date" value="<?= $escape($assessmentDate) ?>" data-final-required="Date"></div>
                    </div>
                    <div class="intake-field-grid">
                        <div class="intake-field intake-field-full"><label for="presenting-concern">Presenting Concern: What is your main reason for seeking counseling today?</label><textarea id="presenting-concern" name="presenting_concern" rows="4" data-final-required="Presenting Concern"><?= $escape($presentingConcern) ?></textarea></div>
                        <div class="intake-field intake-field-full baseline-rating-field">
                            <label for="baseline-score">1–10 Baseline Stress/Mood Rating</label>
                            <div class="baseline-rating-caption"><span>1 = Very Calm</span><output for="baseline-score" data-baseline-output><?= $baselineScore ?></output><span>10 = Overwhelmed / Severe Distress</span></div>
                            <input id="baseline-score" type="range" name="baseline_score" min="1" max="10" step="1" value="<?= max(1, min(10, $baselineScore)) ?>" data-baseline-slider data-final-required="Baseline rating">
                        </div>
                    </div>
                </section>
            </section>

            <section class="assessment-step-panel" data-assessment-step="2" hidden>
                <?php foreach (['personal_psychosocial', 'mental_intellectual'] as $groupKey): $group = $questionGroups[$groupKey]; ?>
                    <section class="intake-section">
                        <h2><?= $escape($group['title']) ?></h2>
                        <div class="intake-field-grid">
                            <?php foreach ($group['fields'] as $fieldKey => $field): ?>
                                <?php $fieldValue = $formResponses[$groupKey][$fieldKey] ?? ''; $fieldId = 'intake-' . $groupKey . '-' . $fieldKey; ?>
                                <div class="intake-field <?= in_array($field['type'], ['textarea', 'yes_no_details', 'choices_details'], true) ? 'intake-field-full' : '' ?>">
                                    <?php if (in_array($field['type'], ['yes_no', 'yes_no_details', 'choices_details'], true)): ?>
                                        <?php $fieldValue = is_array($fieldValue) ? $fieldValue : ['answer' => (string) $fieldValue, 'details' => '']; ?>
                                        <fieldset class="intake-choice-group"><legend><?= $escape($field['label']) ?></legend><div class="intake-choice-options">
                                            <?php foreach ($field['choices'] as $choice): $choiceId = $fieldId . '-' . strtolower(str_replace(' ', '-', $choice)); ?>
                                                <label for="<?= $escape($choiceId) ?>"><input id="<?= $escape($choiceId) ?>" type="radio" name="responses[<?= $escape($groupKey) ?>][<?= $escape($fieldKey) ?>]<?= $field['type'] === 'yes_no' ? '' : '[answer]' ?>" value="<?= $escape($choice) ?>" <?= ($field['type'] === 'yes_no' ? $fieldValue : ($fieldValue['answer'] ?? '')) === $choice ? 'checked' : '' ?>><?= $escape($choice) ?></label>
                                            <?php endforeach; ?>
                                        </div>
                                        <?php if ($field['type'] !== 'yes_no'): ?><label class="intake-details-label" for="<?= $escape($fieldId) ?>-details">Details (optional)</label><textarea id="<?= $escape($fieldId) ?>-details" name="responses[<?= $escape($groupKey) ?>][<?= $escape($fieldKey) ?>][details]" rows="3"><?= $escape($fieldValue['details'] ?? '') ?></textarea><?php endif; ?>
                                        </fieldset>
                                    <?php elseif ($field['type'] === 'textarea'): ?>
                                        <label for="<?= $escape($fieldId) ?>"><?= $escape($field['label']) ?></label><textarea id="<?= $escape($fieldId) ?>" name="responses[<?= $escape($groupKey) ?>][<?= $escape($fieldKey) ?>]" rows="3"><?= $escape($fieldValue) ?></textarea>
                                    <?php else: ?>
                                        <label for="<?= $escape($fieldId) ?>"><?= $escape($field['label']) ?></label><input id="<?= $escape($fieldId) ?>" type="text" name="responses[<?= $escape($groupKey) ?>][<?= $escape($fieldKey) ?>]" value="<?= $escape($fieldValue) ?>">
                                    <?php endif; ?>
                                </div>
                            <?php endforeach; ?>
                        </div>
                    </section>
                <?php endforeach; ?>
            </section>

            <section class="assessment-step-panel" data-assessment-step="3" hidden>
                <?php foreach (['physical', 'interpersonal_relationships'] as $groupKey): $group = $questionGroups[$groupKey]; ?>
                    <section class="intake-section">
                        <h2><?= $escape($group['title']) ?></h2>
                        <div class="intake-field-grid">
                            <?php foreach ($group['fields'] as $fieldKey => $field): ?>
                                <?php $fieldValue = $formResponses[$groupKey][$fieldKey] ?? ''; $fieldId = 'intake-' . $groupKey . '-' . $fieldKey; ?>
                                <div class="intake-field <?= in_array($field['type'], ['textarea', 'yes_no_details', 'choices_details'], true) ? 'intake-field-full' : '' ?>">
                                    <?php if (in_array($field['type'], ['yes_no', 'yes_no_details', 'choices_details'], true)): ?>
                                        <?php $fieldValue = is_array($fieldValue) ? $fieldValue : ['answer' => (string) $fieldValue, 'details' => '']; ?>
                                        <fieldset class="intake-choice-group"><legend><?= $escape($field['label']) ?></legend><div class="intake-choice-options">
                                            <?php foreach ($field['choices'] as $choice): $choiceId = $fieldId . '-' . strtolower(str_replace(' ', '-', $choice)); ?>
                                                <label for="<?= $escape($choiceId) ?>"><input id="<?= $escape($choiceId) ?>" type="radio" name="responses[<?= $escape($groupKey) ?>][<?= $escape($fieldKey) ?>]<?= $field['type'] === 'yes_no' ? '' : '[answer]' ?>" value="<?= $escape($choice) ?>" <?= ($field['type'] === 'yes_no' ? $fieldValue : ($fieldValue['answer'] ?? '')) === $choice ? 'checked' : '' ?>><?= $escape($choice) ?></label>
                                            <?php endforeach; ?>
                                        </div>
                                        <?php if ($field['type'] !== 'yes_no'): ?><label class="intake-details-label" for="<?= $escape($fieldId) ?>-details">Details (optional)</label><textarea id="<?= $escape($fieldId) ?>-details" name="responses[<?= $escape($groupKey) ?>][<?= $escape($fieldKey) ?>][details]" rows="3"><?= $escape($fieldValue['details'] ?? '') ?></textarea><?php endif; ?>
                                        </fieldset>
                                    <?php elseif ($field['type'] === 'textarea'): ?>
                                        <label for="<?= $escape($fieldId) ?>"><?= $escape($field['label']) ?></label><textarea id="<?= $escape($fieldId) ?>" name="responses[<?= $escape($groupKey) ?>][<?= $escape($fieldKey) ?>]" rows="3"><?= $escape($fieldValue) ?></textarea>
                                    <?php else: ?>
                                        <label for="<?= $escape($fieldId) ?>"><?= $escape($field['label']) ?></label><input id="<?= $escape($fieldId) ?>" type="text" name="responses[<?= $escape($groupKey) ?>][<?= $escape($fieldKey) ?>]" value="<?= $escape($fieldValue) ?>">
                                    <?php endif; ?>
                                </div>
                            <?php endforeach; ?>
                        </div>
                    </section>
                <?php endforeach; ?>
            </section>

            <section class="assessment-step-panel" data-assessment-step="4" hidden>
                <?php $groupKey = 'spiritual_moral'; $group = $questionGroups[$groupKey]; ?>
                <section class="intake-section">
                    <h2><?= $escape($group['title']) ?></h2>
                    <div class="intake-field-grid">
                        <?php foreach ($group['fields'] as $fieldKey => $field): ?>
                            <?php $fieldValue = $formResponses[$groupKey][$fieldKey] ?? ''; $fieldId = 'intake-' . $groupKey . '-' . $fieldKey; ?>
                            <div class="intake-field <?= in_array($field['type'], ['textarea', 'choices_details'], true) ? 'intake-field-full' : '' ?>">
                                <?php if ($field['type'] === 'choices_details'): ?>
                                    <?php $fieldValue = is_array($fieldValue) ? $fieldValue : ['answer' => (string) $fieldValue, 'details' => '']; ?>
                                    <fieldset class="intake-choice-group"><legend><?= $escape($field['label']) ?></legend><div class="intake-choice-options">
                                        <?php foreach ($field['choices'] as $choice): $choiceId = $fieldId . '-' . strtolower(str_replace(' ', '-', $choice)); ?>
                                            <label for="<?= $escape($choiceId) ?>"><input id="<?= $escape($choiceId) ?>" type="radio" name="responses[<?= $escape($groupKey) ?>][<?= $escape($fieldKey) ?>][answer]" value="<?= $escape($choice) ?>" <?= ($fieldValue['answer'] ?? '') === $choice ? 'checked' : '' ?>><?= $escape($choice) ?></label>
                                        <?php endforeach; ?>
                                    </div><label class="intake-details-label" for="<?= $escape($fieldId) ?>-details">Details (optional)</label><textarea id="<?= $escape($fieldId) ?>-details" name="responses[<?= $escape($groupKey) ?>][<?= $escape($fieldKey) ?>][details]" rows="3"><?= $escape($fieldValue['details'] ?? '') ?></textarea></fieldset>
                                <?php elseif ($field['type'] === 'textarea'): ?>
                                    <label for="<?= $escape($fieldId) ?>"><?= $escape($field['label']) ?></label><textarea id="<?= $escape($fieldId) ?>" name="responses[<?= $escape($groupKey) ?>][<?= $escape($fieldKey) ?>]" rows="3"><?= $escape($fieldValue) ?></textarea>
                                <?php endif; ?>
                            </div>
                        <?php endforeach; ?>
                    </div>
                </section>
            </section>

            <section class="assessment-step-panel" data-assessment-step="5" hidden>
                <section class="intake-section">
                    <h2>6. Self-Assessment Checklists</h2>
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
            </section>

            <section class="assessment-step-panel" data-assessment-step="6" hidden>
                <section class="intake-section">
                    <h2>7. Preferred Appointment Schedule</h2>
                    <div class="intake-field-grid">
                        <div class="intake-field"><label for="preferred-day">Preferred Day</label><select id="preferred-day" name="preferred_day" data-final-required="Preferred day"><option value="">Select a day</option><?php foreach ($preferredDays as $day): ?><option value="<?= $escape($day) ?>" <?= $preferredDay === $day ? 'selected' : '' ?>><?= $escape($day) ?></option><?php endforeach; ?></select></div>
                        <div class="intake-field"><label for="preferred-time-slot">1-hour Time Slot</label><select id="preferred-time-slot" name="preferred_time_slot" data-final-required="Preferred time"><option value="">Select a time slot</option><?php foreach ($preferredTimeSlots as $timeSlot): ?><option value="<?= $escape($timeSlot) ?>" <?= $preferredTimeSlot === $timeSlot ? 'selected' : '' ?>><?= $escape($timeSlot) ?></option><?php endforeach; ?></select></div>
                    </div>
                    <p class="intake-section-intro">Review your answers before submitting. You can save a draft now and continue later.</p>
                </section>
            </section>

            <div class="intake-form-actions assessment-wizard-actions">
                <button type="button" class="assessment-previous" data-previous-step>Previous</button>
                <button type="button" class="assessment-next" data-next-step>Next</button>
                <button type="submit" class="assessment-save-draft" name="assessment_action" value="draft" formnovalidate>Save Draft</button>
                <button type="submit" class="intake-submit" name="assessment_action" value="submit" data-submit-assessment hidden>Submit Assessment</button>
            </div>
        </form>
    </main>
    <script src="../assets/js/animations.js" defer></script>
    <script src="../assets/js/sidebar.js" defer></script>
    <script src="../assets/js/intake-assessment.js" defer></script>
    <?php require_once __DIR__ . '/chat-widget.php'; renderFloatingChatWidget($conn); ?>
</body>
</html>
