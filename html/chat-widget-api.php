<?php
include 'mental-health-db.php';
if (session_status() === PHP_SESSION_NONE) {
    session_start();
}
require_once __DIR__ . '/chat-widget.php';

header('Content-Type: application/json; charset=utf-8');
header('Cache-Control: no-store, private');

function respondChatWidget($statusCode, $payload)
{
    http_response_code($statusCode);
    echo json_encode($payload, JSON_UNESCAPED_UNICODE | JSON_INVALID_UTF8_SUBSTITUTE);
    exit();
}

if (!isset($_SESSION['user_id'])) {
    respondChatWidget(401, ['ok' => false, 'error' => 'You must be signed in to use chat.']);
}

$userId = (int) $_SESSION['user_id'];
$accountAllowed = chatWidgetAccountAllowed($conn, $userId);
if ($accountAllowed === null) {
    respondChatWidget(500, ['ok' => false, 'error' => 'Your chat access could not be verified.']);
}
if (!$accountAllowed) {
    respondChatWidget(403, ['ok' => false, 'error' => 'Chat is not available for this account.']);
}

ensureChatReadStatus($conn);

$activityStatement = $conn->prepare('UPDATE users SET last_activity = NOW() WHERE user_id = ?');
if ($activityStatement === false || !$activityStatement->bind_param('i', $userId) || !$activityStatement->execute()) {
    error_log('Chat widget activity update failed: ' . $conn->error);
    respondChatWidget(500, ['ok' => false, 'error' => 'Chat status could not be updated.']);
}
$activityStatement->close();

$action = (string) ($_GET['action'] ?? '');

if ($action === 'contacts') {
    $unreadStatement = $conn->prepare("SELECT m.sender_id, COUNT(*)
        FROM messages AS m
        INNER JOIN users AS sender ON sender.user_id = m.sender_id
        WHERE m.receiver_id = ? AND m.is_read = 0
        AND LOWER(REPLACE(REPLACE(REPLACE(sender.user_type, ' ', ''), '-', ''), '_', '')) IN ('guidancecounsellor', 'guidancecounselor', 'teacher', 'student', 'member')
        AND (sender.user_status = 'Approved' OR sender.user_status = '' OR sender.user_status IS NULL)
        GROUP BY m.sender_id");
    if ($unreadStatement === false) {
        error_log('Chat widget unread count prepare failed: ' . $conn->error);
        respondChatWidget(500, ['ok' => false, 'error' => 'Unread messages could not be loaded.']);
    }
    $unreadStatement->bind_param('i', $userId);
    if (!$unreadStatement->execute()) {
        error_log('Chat widget unread count failed: ' . $unreadStatement->error);
        respondChatWidget(500, ['ok' => false, 'error' => 'Unread messages could not be loaded.']);
    }
    $unreadStatement->bind_result($senderId, $senderUnreadCount);
    $unreadBySender = [];
    while ($unreadStatement->fetch()) {
        $unreadBySender[(int) $senderId] = (int) $senderUnreadCount;
    }
    $unreadStatement->close();
    $unreadTotal = array_sum($unreadBySender);

    $contactsSql = "SELECT user_id, name, user_type, profilepic, CASE WHEN last_activity >= DATE_SUB(NOW(), INTERVAL 15 MINUTE) THEN 1 ELSE 0 END AS is_online
        FROM users
        WHERE user_id <> ? AND (user_status = 'Approved' OR user_status = '' OR user_status IS NULL)
        AND LOWER(REPLACE(REPLACE(REPLACE(user_type, ' ', ''), '-', ''), '_', '')) IN ('guidancecounsellor', 'guidancecounselor', 'teacher', 'student', 'member')";
    $contactsSql .= ' ORDER BY name ASC';

    $contactStatement = $conn->prepare($contactsSql);
    if ($contactStatement === false) {
        error_log('Chat widget contacts prepare failed: ' . $conn->error);
        respondChatWidget(500, ['ok' => false, 'error' => 'Contacts could not be loaded.']);
    }
    $contactStatement->bind_param('i', $userId);
    if (!$contactStatement->execute()) {
        error_log('Chat widget contacts query failed: ' . $contactStatement->error);
        respondChatWidget(500, ['ok' => false, 'error' => 'Contacts could not be loaded.']);
    }
    $contactStatement->bind_result($contactId, $contactName, $contactRole, $profilePic, $isOnline);

    $contacts = [];
    $finfo = function_exists('finfo_open') ? finfo_open(FILEINFO_MIME_TYPE) : false;
    while ($contactStatement->fetch()) {
        $avatar = null;
        if ($finfo && !empty($profilePic)) {
            $mime = @finfo_buffer($finfo, $profilePic);
            if ($mime && strpos($mime, 'image/') === 0) {
                $avatar = 'data:' . $mime . ';base64,' . base64_encode($profilePic);
            }
        }
        $contactId = (int) $contactId;
        $contacts[] = [
            'user_id' => $contactId,
            'name' => (string) $contactName,
            'user_type' => (string) $contactRole,
            'online' => (bool) $isOnline,
            'unread_count' => $unreadBySender[$contactId] ?? 0,
            'avatar' => $avatar,
        ];
    }
    $contactStatement->close();
    respondChatWidget(200, ['ok' => true, 'unread_total' => $unreadTotal, 'contacts' => $contacts]);
}

if ($action === 'messages') {
    $contactId = filter_var($_GET['user_id'] ?? '', FILTER_VALIDATE_INT);
    if ($contactId === false || $contactId < 1) {
        respondChatWidget(400, ['ok' => false, 'error' => 'Choose a valid contact.']);
    }
    $allowed = chatWidgetContactAllowed($conn, $userId, $contactId);
    if ($allowed === null) {
        respondChatWidget(500, ['ok' => false, 'error' => 'The contact could not be verified.']);
    }
    if (!$allowed) {
        respondChatWidget(404, ['ok' => false, 'error' => 'That contact is not available.']);
    }

    $readStatement = $conn->prepare('UPDATE messages SET is_read = 1 WHERE receiver_id = ? AND sender_id = ? AND is_read = 0');
    if ($readStatement === false) {
        error_log('Chat widget mark-read prepare failed: ' . $conn->error);
        respondChatWidget(500, ['ok' => false, 'error' => 'Messages could not be marked as read.']);
    }
    $readStatement->bind_param('ii', $userId, $contactId);
    if (!$readStatement->execute()) {
        error_log('Chat widget mark-read failed: ' . $readStatement->error);
        respondChatWidget(500, ['ok' => false, 'error' => 'Messages could not be marked as read.']);
    }
    $readStatement->close();

    $messageStatement = $conn->prepare('SELECT message_id, sender_id, receiver_id, message, sent_at
        FROM messages
        WHERE (sender_id = ? AND receiver_id = ?) OR (sender_id = ? AND receiver_id = ?)
        ORDER BY message_id DESC
        LIMIT 100');
    if ($messageStatement === false) {
        error_log('Chat widget messages prepare failed: ' . $conn->error);
        respondChatWidget(500, ['ok' => false, 'error' => 'Messages could not be loaded.']);
    }
    $messageStatement->bind_param('iiii', $userId, $contactId, $contactId, $userId);
    if (!$messageStatement->execute()) {
        error_log('Chat widget messages query failed: ' . $messageStatement->error);
        respondChatWidget(500, ['ok' => false, 'error' => 'Messages could not be loaded.']);
    }
    $messageStatement->bind_result($messageId, $senderId, $receiverId, $messageText, $sentAt);
    $messages = [];
    while ($messageStatement->fetch()) {
        $messages[] = [
            'message_id' => (int) $messageId,
            'sender_id' => (int) $senderId,
            'receiver_id' => (int) $receiverId,
            'message' => (string) $messageText,
            'sent_at' => (string) $sentAt,
        ];
    }
    $messageStatement->close();

    respondChatWidget(200, ['ok' => true, 'messages' => array_reverse($messages)]);
}

if ($action === 'send') {
    if ($_SERVER['REQUEST_METHOD'] !== 'POST') {
        respondChatWidget(405, ['ok' => false, 'error' => 'Use POST to send a message.']);
    }
    $sessionToken = (string) ($_SESSION['chat_widget_csrf'] ?? '');
    $requestToken = (string) ($_POST['csrf_token'] ?? '');
    if ($sessionToken === '' || $requestToken === '' || !hash_equals($sessionToken, $requestToken)) {
        respondChatWidget(403, ['ok' => false, 'error' => 'Your chat session expired. Reload the page and try again.']);
    }

    $contactId = filter_var($_POST['user_id'] ?? '', FILTER_VALIDATE_INT);
    $messageText = trim((string) ($_POST['message'] ?? ''));
    $messageLength = function_exists('mb_strlen') ? mb_strlen($messageText, 'UTF-8') : strlen($messageText);
    if ($contactId === false || $contactId < 1 || $messageText === '' || $messageLength > 5000) {
        respondChatWidget(422, ['ok' => false, 'error' => 'Enter a message of 1 to 5,000 characters.']);
    }
    $allowed = chatWidgetContactAllowed($conn, $userId, $contactId);
    if ($allowed === null) {
        respondChatWidget(500, ['ok' => false, 'error' => 'The contact could not be verified.']);
    }
    if (!$allowed) {
        respondChatWidget(404, ['ok' => false, 'error' => 'That contact is not available.']);
    }

    $insertStatement = $conn->prepare('INSERT INTO messages (sender_id, receiver_id, message, is_read) VALUES (?, ?, ?, 0)');
    if ($insertStatement === false) {
        error_log('Chat widget send prepare failed: ' . $conn->error);
        respondChatWidget(500, ['ok' => false, 'error' => 'The message could not be sent.']);
    }
    $insertStatement->bind_param('iis', $userId, $contactId, $messageText);
    if (!$insertStatement->execute()) {
        error_log('Chat widget send failed: ' . $insertStatement->error);
        respondChatWidget(500, ['ok' => false, 'error' => 'The message could not be sent.']);
    }
    $insertStatement->close();

    respondChatWidget(201, ['ok' => true]);
}

respondChatWidget(400, ['ok' => false, 'error' => 'Unknown chat action.']);
