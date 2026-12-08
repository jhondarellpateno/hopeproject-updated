<?php
function ensureChatReadStatus($conn)
{
    static $ready = false;
    if ($ready) {
        return;
    }

    $columnResult = $conn->query("SHOW COLUMNS FROM messages LIKE 'is_read'");
    if ($columnResult === false) {
        die('Unable to check message read status.');
    }
    if ($columnResult->num_rows === 0) {
        if (!$conn->query('ALTER TABLE messages ADD COLUMN is_read TINYINT(1) NOT NULL DEFAULT 1')) {
            $columnResult = $conn->query("SHOW COLUMNS FROM messages LIKE 'is_read'");
            if ($columnResult === false || $columnResult->num_rows === 0) {
                die('Unable to enable message read tracking.');
            }
        }
    }

    $ready = true;
}

function chatWidgetRoleKey($role)
{
    return strtolower(str_replace([' ', '-', '_'], '', (string) $role));
}

function chatWidgetRoleAllowed($role)
{
    return in_array(chatWidgetRoleKey($role), ['guidancecounsellor', 'guidancecounselor', 'teacher', 'student', 'member'], true);
}

function chatWidgetAccountAllowed($conn, $userId)
{
    $statement = $conn->prepare('SELECT user_type, user_status FROM users WHERE user_id = ? LIMIT 1');
    if ($statement === false) {
        error_log('Chat widget account check prepare failed: ' . $conn->error);
        return null;
    }
    $statement->bind_param('i', $userId);
    if (!$statement->execute()) {
        error_log('Chat widget account check failed: ' . $statement->error);
        $statement->close();
        return null;
    }
    $accountRole = '';
    $accountStatus = '';
    $statement->bind_result($accountRole, $accountStatus);
    $found = $statement->fetch();
    $statement->close();
    if (!$found) {
        return false;
    }

    $status = strtolower(trim((string) $accountStatus));
    return in_array($status, ['', 'approved'], true) && chatWidgetRoleAllowed($accountRole);
}

function chatWidgetContactAllowed($conn, $userId, $contactId)
{
    if ($contactId === $userId) {
        return false;
    }

    $statement = $conn->prepare('SELECT user_type, user_status FROM users WHERE user_id = ? LIMIT 1');
    if ($statement === false) {
        error_log('Chat widget contact check prepare failed: ' . $conn->error);
        return null;
    }
    $statement->bind_param('i', $contactId);
    if (!$statement->execute()) {
        error_log('Chat widget contact check failed: ' . $statement->error);
        $statement->close();
        return null;
    }
    $contactRole = '';
    $contactStatus = '';
    $statement->bind_result($contactRole, $contactStatus);
    $found = $statement->fetch();
    $statement->close();
    if (!$found) {
        return false;
    }

    $status = strtolower(trim((string) $contactStatus));
    return in_array($status, ['', 'approved'], true) && chatWidgetRoleAllowed($contactRole);
}

function renderFloatingChatWidget($conn)
{
    if (!isset($_SESSION['user_id'])) {
        return;
    }

    $userId = (int) $_SESSION['user_id'];
    $accountAllowed = chatWidgetAccountAllowed($conn, $userId);
    if ($accountAllowed === null) {
        die('Unable to verify chat access.');
    }
    if (!$accountAllowed) {
        return;
    }

    ensureChatReadStatus($conn);
    if (empty($_SESSION['chat_widget_csrf'])) {
        $_SESSION['chat_widget_csrf'] = bin2hex(random_bytes(32));
    }

    $countStatement = $conn->prepare("SELECT COUNT(*)
        FROM messages AS m
        INNER JOIN users AS sender ON sender.user_id = m.sender_id
        WHERE m.receiver_id = ? AND m.is_read = 0
        AND LOWER(REPLACE(REPLACE(REPLACE(sender.user_type, ' ', ''), '-', ''), '_', '')) IN ('guidancecounsellor', 'guidancecounselor', 'teacher', 'student', 'member')
        AND (sender.user_status = 'Approved' OR sender.user_status = '' OR sender.user_status IS NULL)");
    if ($countStatement === false) {
        die('Unable to prepare the unread message count.');
    }
    $countStatement->bind_param('i', $userId);
    if (!$countStatement->execute()) {
        die('Unable to load the unread message count.');
    }
    $unreadCount = 0;
    $countStatement->bind_result($unreadCount);
    if (!$countStatement->fetch()) {
        die('Unable to fetch the unread message count.');
    }
    $countStatement->close();
    $unreadCount = (int) $unreadCount;
    $badgeCount = $unreadCount > 99 ? '99+' : (string) $unreadCount;
    ?>
    <div class="floating-chat-widget" data-chat-widget data-api="chat-widget-api.php" data-user-id="<?= $userId ?>" data-csrf-token="<?= htmlspecialchars($_SESSION['chat_widget_csrf'], ENT_QUOTES, 'UTF-8') ?>">
        <button type="button" class="floating-chat-button" data-chat-toggle aria-label="Open messages" title="Open messages" aria-expanded="false" aria-controls="floating-chat-panel">
            <svg viewBox="0 0 24 24" width="26" height="26" fill="none" stroke="#fcfbf7" stroke-width="2" stroke-linecap="round" stroke-linejoin="round" aria-hidden="true">
                <path d="M21 15a2 2 0 0 1-2 2H7l-4 4V5a2 2 0 0 1 2-2h14a2 2 0 0 1 2 2z"></path>
            </svg>
            <span class="floating-chat-badge" data-chat-unread-badge <?= $unreadCount > 0 ? '' : 'hidden' ?>><?= htmlspecialchars($badgeCount, ENT_QUOTES, 'UTF-8') ?></span>
        </button>

        <section class="floating-chat-panel" id="floating-chat-panel" data-chat-panel role="dialog" aria-label="Messages — H.O.P.E. Support Chat" hidden>
            <header class="floating-chat-header">
                <button type="button" class="floating-chat-back" data-chat-back aria-label="Back to contacts" hidden>←</button>
                <div class="floating-chat-heading">
                    <h2 class="floating-chat-title" data-chat-title>Messages</h2>
                    <p class="floating-chat-subtitle" data-chat-subtitle>H.O.P.E. Support Chat</p>
                </div>
                <button type="button" class="floating-chat-close" data-chat-close aria-label="Close messages">×</button>
            </header>

            <div class="floating-chat-contacts-view" data-chat-contacts-view>
                <p class="floating-chat-feedback" data-chat-contacts-status role="status">Loading contacts...</p>
                <div class="floating-chat-contacts" data-chat-contacts></div>
            </div>

            <div class="floating-chat-conversation" data-chat-conversation hidden>
                <div class="floating-chat-messages" data-chat-messages aria-live="polite"></div>
                <p class="floating-chat-feedback" data-chat-conversation-status role="status" aria-live="polite"></p>
                <form class="floating-chat-form" data-chat-form>
                    <textarea name="message" data-chat-message maxlength="5000" placeholder="Type a message..." aria-label="Message" required></textarea>
                    <button type="submit" class="floating-chat-send" data-chat-send>Send</button>
                </form>
            </div>
        </section>
    </div>
    <script src="../assets/js/floating-chat-widget.js" defer></script>
    <?php
}
