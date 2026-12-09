<?php
function ensureIntakeAssessmentsTable($conn)
{
    static $ready = false;
    if ($ready) {
        return;
    }

    $createSql = "CREATE TABLE IF NOT EXISTS intake_assessments (
        assessment_id INT(11) NOT NULL AUTO_INCREMENT,
        user_id INT(11) NOT NULL,
        student_name VARCHAR(255) NOT NULL DEFAULT '',
        student_age VARCHAR(32) NOT NULL DEFAULT '',
        course_year VARCHAR(255) NOT NULL DEFAULT '',
        assessment_date DATE NOT NULL,
        presenting_concern TEXT NULL,
        baseline_score INT NULL,
        responses_json LONGTEXT NOT NULL,
        preferred_day VARCHAR(16) NOT NULL DEFAULT '',
        preferred_time_slot VARCHAR(16) NOT NULL DEFAULT '',
        status ENUM('draft', 'submitted') NOT NULL DEFAULT 'draft',
        is_high_risk TINYINT(1) NOT NULL DEFAULT 0,
        risk_flags TEXT NULL,
        counselor_action_status VARCHAR(50) NOT NULL DEFAULT 'Pending Review',
        counselor_notes TEXT NULL,
        reviewed_by INT(11) NULL,
        consent_given TINYINT(1) NOT NULL DEFAULT 0,
        submitted_at TIMESTAMP NULL DEFAULT NULL,
        created_at TIMESTAMP NOT NULL DEFAULT CURRENT_TIMESTAMP,
        PRIMARY KEY (assessment_id),
        UNIQUE KEY unique_intake_assessment_user (user_id),
        CONSTRAINT fk_intake_assessments_user FOREIGN KEY (user_id)
            REFERENCES users (user_id) ON DELETE CASCADE
    ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_general_ci";
    if (!$conn->query($createSql)) {
        die('Unable to initialize the intake questionnaire.');
    }

    $columns = [];
    $columnResult = $conn->query('SHOW COLUMNS FROM intake_assessments');
    if ($columnResult === false) {
        die('Unable to inspect the intake questionnaire schema.');
    }
    while ($column = $columnResult->fetch_assoc()) {
        $columns[$column['Field']] = $column;
    }

    if (!isset($columns['assessment_id']) && isset($columns['intake_id'])) {
        if (!$conn->query('ALTER TABLE intake_assessments CHANGE COLUMN intake_id assessment_id INT(11) NOT NULL AUTO_INCREMENT')) {
            die('Unable to migrate the intake questionnaire identifier.');
        }
        $columns['assessment_id'] = $columns['intake_id'];
        unset($columns['intake_id']);
    } elseif (!isset($columns['assessment_id'])) {
        if (!$conn->query('ALTER TABLE intake_assessments ADD COLUMN assessment_id INT(11) NOT NULL AUTO_INCREMENT PRIMARY KEY FIRST')) {
            die('Unable to add the intake questionnaire identifier.');
        }
        $columns['assessment_id'] = ['Field' => 'assessment_id', 'Type' => 'int(11)'];
    }

    if (!isset($columns['assessment_date']) && isset($columns['interview_date'])) {
        if (!$conn->query('ALTER TABLE intake_assessments CHANGE COLUMN interview_date assessment_date DATE NOT NULL')) {
            die('Unable to migrate the intake assessment date.');
        }
        $columns['assessment_date'] = $columns['interview_date'];
        unset($columns['interview_date']);
    }

    $addColumns = [
        'student_name' => "VARCHAR(255) NOT NULL DEFAULT ''",
        'student_age' => "VARCHAR(32) NOT NULL DEFAULT ''",
        'course_year' => "VARCHAR(255) NOT NULL DEFAULT ''",
        'assessment_date' => 'DATE NULL',
        'presenting_concern' => 'TEXT NULL',
        'baseline_score' => 'INT NULL',
        'responses_json' => 'LONGTEXT NULL',
        'preferred_day' => "VARCHAR(16) NOT NULL DEFAULT ''",
        'preferred_time_slot' => "VARCHAR(16) NOT NULL DEFAULT ''",
        'status' => "ENUM('draft', 'submitted') NOT NULL DEFAULT 'submitted'",
        'is_high_risk' => 'TINYINT(1) NOT NULL DEFAULT 0',
        'risk_flags' => 'TEXT NULL',
        'counselor_action_status' => "VARCHAR(50) NOT NULL DEFAULT 'Pending Review'",
        'counselor_notes' => 'TEXT NULL',
        'reviewed_by' => 'INT(11) NULL',
        'consent_given' => 'TINYINT(1) NOT NULL DEFAULT 0',
        'submitted_at' => 'TIMESTAMP NULL DEFAULT NULL',
        'created_at' => 'TIMESTAMP NOT NULL DEFAULT CURRENT_TIMESTAMP'
    ];
    foreach ($addColumns as $columnName => $definition) {
        if (!isset($columns[$columnName])) {
            if (!$conn->query("ALTER TABLE intake_assessments ADD COLUMN `$columnName` $definition")) {
                die('Unable to update the intake questionnaire schema.');
            }
            $columns[$columnName] = ['Field' => $columnName, 'Type' => $definition];
        }
    }
    $legacyInsertDefaults = ['course_year', 'preferred_day', 'preferred_time_slot'];
    foreach ($legacyInsertDefaults as $columnName) {
        if (isset($columns[$columnName]) && $columns[$columnName]['Default'] === null) {
            if (!$conn->query("ALTER TABLE intake_assessments ALTER COLUMN `$columnName` SET DEFAULT ''")) {
                die('Unable to make legacy questionnaire fields optional.');
            }
            $columns[$columnName]['Default'] = '';
        }
    }




    if (isset($columns['interview_date']) && isset($columns['assessment_date'])) {
        if (!$conn->query('UPDATE intake_assessments SET assessment_date = interview_date WHERE assessment_date IS NULL')) {
            die('Unable to preserve existing intake interview dates.');
        }
    }
    if (isset($columns['submitted_at']) && stripos((string) $columns['submitted_at']['Type'], 'datetime') === 0) {
        if (!$conn->query('ALTER TABLE intake_assessments MODIFY COLUMN submitted_at TIMESTAMP NULL DEFAULT NULL')) {
            die('Unable to update intake submission timestamps.');
        }
    }
    if (isset($columns['baseline_score']) && stripos((string) $columns['baseline_score']['Type'], 'int') !== 0) {
        if (!$conn->query('ALTER TABLE intake_assessments MODIFY COLUMN baseline_score INT NULL')) {
            die('Unable to update baseline rating storage.');
        }
    }
    if (isset($columns['responses_json'])) {
        if (!$conn->query("UPDATE intake_assessments SET responses_json = '{}' WHERE responses_json IS NULL")) {
            die('Unable to migrate saved questionnaire answers.');
        }
    }

    $notificationSql = "CREATE TABLE IF NOT EXISTS counselor_notifications (
        notif_id INT(11) NOT NULL AUTO_INCREMENT,
        assessment_id INT(11) NULL,
        teacher_report_id INT(11) NULL,
        student_id INT(11) NOT NULL,
        student_name VARCHAR(255) NOT NULL,
        alert_level ENUM('HIGH PRIORITY', 'Standard') NOT NULL DEFAULT 'Standard',
        summary TEXT NOT NULL,
        is_read TINYINT(1) NOT NULL DEFAULT 0,
        created_at TIMESTAMP NOT NULL DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP,
        PRIMARY KEY (notif_id),
        UNIQUE KEY unique_assessment_alert (assessment_id, alert_level),
        KEY idx_counselor_notifications_unread (is_read, alert_level),
        CONSTRAINT fk_counselor_notifications_assessment FOREIGN KEY (assessment_id)
            REFERENCES intake_assessments (assessment_id) ON DELETE CASCADE,
        CONSTRAINT fk_counselor_notifications_student FOREIGN KEY (student_id)
            REFERENCES users (user_id) ON DELETE CASCADE
    ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_general_ci";
    if (!$conn->query($notificationSql)) {
        die('Unable to initialize counsellor notifications.');
    }
    $notificationColumns = $conn->query('SHOW COLUMNS FROM counselor_notifications');
    if ($notificationColumns === false) {
        die('Unable to inspect counsellor notifications.');
    }
    $hasAssessmentId = false;
    $hasTeacherReportId = false;
    while ($notificationColumn = $notificationColumns->fetch_assoc()) {
        if ($notificationColumn['Field'] === 'assessment_id') {
            $hasAssessmentId = true;
            if (stripos((string) $notificationColumn['Null'], 'YES') !== 0
                && !$conn->query('ALTER TABLE counselor_notifications MODIFY COLUMN assessment_id INT(11) NULL')) {
                die('Unable to support non-assessment counsellor notifications.');
            }
        }
        if ($notificationColumn['Field'] === 'teacher_report_id') {
            $hasTeacherReportId = true;
        }
        if ($notificationColumn['Field'] === 'created_at' && stripos((string) $notificationColumn['Extra'], 'on update') !== false) {
            if (!$conn->query('ALTER TABLE counselor_notifications MODIFY COLUMN created_at TIMESTAMP NOT NULL DEFAULT CURRENT_TIMESTAMP')) {
                die('Unable to update counsellor notification timestamps.');
            }
        }
    }
    if (!$hasAssessmentId) {
        die('The counsellor notification assessment reference is missing.');
    }
    if (!$hasTeacherReportId && !$conn->query('ALTER TABLE counselor_notifications ADD COLUMN teacher_report_id INT(11) NULL AFTER assessment_id')) {
        die('Unable to add teacher referral notification references.');
    }

    $ready = true;
}
