<?php
function ensureActivityLogsTable($conn)
{
    static $ready = false;
    if ($ready) {
        return;
    }

    $sql = "CREATE TABLE IF NOT EXISTS activity_logs (
        log_id INT(11) NOT NULL AUTO_INCREMENT,
        user_id INT(11) NULL,
        user_name VARCHAR(255) NOT NULL,
        role VARCHAR(100) NOT NULL,
        action VARCHAR(150) NOT NULL,
        details TEXT NULL,
        created_at TIMESTAMP NOT NULL DEFAULT CURRENT_TIMESTAMP,
        PRIMARY KEY (log_id),
        KEY idx_activity_logs_created (created_at),
        KEY idx_activity_logs_action (action)
    ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_general_ci";
    if (!$conn->query($sql)) {
        die('Unable to initialize activity logs.');
    }

    $columnResult = $conn->query('SHOW COLUMNS FROM activity_logs');
    if ($columnResult === false) {
        die('Unable to inspect activity log columns.');
    }
    $columns = [];
    while ($column = $columnResult->fetch_assoc()) {
        $columns[$column['Field']] = true;
    }

    $addColumns = [
        'user_id' => 'INT(11) NULL',
        'user_name' => "VARCHAR(255) NOT NULL DEFAULT 'System'",
        'role' => "VARCHAR(100) NOT NULL DEFAULT 'System'",
        'action' => "VARCHAR(150) NOT NULL DEFAULT 'System Activity'",
        'details' => 'TEXT NULL'
    ];
    foreach ($addColumns as $columnName => $definition) {
        if (!isset($columns[$columnName])) {
            if (!$conn->query("ALTER TABLE activity_logs ADD COLUMN `$columnName` $definition")) {
                die('Unable to update the activity log schema.');
            }
            $columns[$columnName] = true;
        }
    }

    if (isset($columns['actor_id'])) {
        if (!$conn->query('UPDATE activity_logs SET user_id = actor_id WHERE user_id IS NULL AND actor_id IS NOT NULL')) {
            die('Unable to migrate activity log user identifiers.');
        }
    }
    if (isset($columns['user_role'])) {
        if (!$conn->query("UPDATE activity_logs SET role = user_role WHERE (role = 'System' OR role = '') AND user_role IS NOT NULL AND user_role <> ''")) {
            die('Unable to migrate activity log roles.');
        }
    }

    $ready = true;
}

function logActivity($conn, $userId, $userName, $role, $action, $details = '')
{
    ensureActivityLogsTable($conn);

    $statement = $conn->prepare('INSERT INTO activity_logs (user_id, user_name, role, action, details) VALUES (?, ?, ?, ?, ?)');
    if ($statement === false) {
        error_log('Activity log prepare failed: ' . $conn->error);
        return false;
    }

    $normalizedUserId = $userId !== null ? (int) $userId : null;
    $normalizedUserName = trim((string) $userName);
    $normalizedRole = trim((string) $role);
    $normalizedAction = trim((string) $action);
    $normalizedDetails = trim((string) $details);
    $statement->bind_param('issss', $normalizedUserId, $normalizedUserName, $normalizedRole, $normalizedAction, $normalizedDetails);
    if (!$statement->execute()) {
        error_log('Activity log insert failed: ' . $statement->error);
        $statement->close();
        return false;
    }

    $statement->close();
    return true;
}
