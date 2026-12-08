<?php
include "mental-health-db.php";
require_once __DIR__ . '/chat-widget.php';
ensureChatReadStatus($conn);
$sender_id = $_POST['sender_id'];
$receiver_id = $_POST['receiver_id'];
$typemessage = $_POST['typemessage'];
$messageinsert2 = "INSERT INTO messages(sender_id,receiver_id,message,is_read)
VALUES('$sender_id','$receiver_id','$typemessage',0);";
mysqli_query($conn, $messageinsert2);
if (strtolower($_SERVER['HTTP_X_REQUESTED_WITH'] ?? '') === 'xmlhttprequest') {
    header('Content-Type: application/json; charset=utf-8');
    echo json_encode(['ok' => mysqli_affected_rows($conn) > 0]);
    exit();
}
header("Location: chat.php?user_id=$receiver_id");
?>
