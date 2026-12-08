<?php

function ensureTeacherReportsTable($conn)
{
    static $ready = false;
    if ($ready) {
        return;
    }

    $sql = "CREATE TABLE IF NOT EXISTS teacher_reports (
        report_id INT AUTO_INCREMENT PRIMARY KEY,
        teacher_id INT NOT NULL,
        teacher_name VARCHAR(150) NOT NULL,
        student_id INT NOT NULL,
        student_name VARCHAR(150) NOT NULL,
        concern_category VARCHAR(100) NOT NULL,
        urgency_level VARCHAR(50) NOT NULL,
        observation_details TEXT NOT NULL,
        status VARCHAR(50) DEFAULT 'Pending Review',
        counselor_notes TEXT,
        created_at TIMESTAMP DEFAULT CURRENT_TIMESTAMP
    ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_general_ci";
    if (!$conn->query($sql)) {
        die('Unable to initialize teacher referrals.');
    }

    $notificationColumn = $conn->query("SHOW COLUMNS FROM counselor_notifications LIKE 'teacher_report_id'");
    if ($notificationColumn === false) {
        die('Unable to inspect teacher referral notifications.');
    }
    if ($notificationColumn->num_rows === 0
        && !$conn->query('ALTER TABLE counselor_notifications ADD COLUMN teacher_report_id INT(11) NULL AFTER assessment_id')) {
        die('Unable to add teacher referral notification references.');
    }

    $ready = true;
}
