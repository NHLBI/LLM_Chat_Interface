<?php
// Include the database connection file
require_once 'bootstrap.php';
require_once 'db.php';

if (empty($_SESSION['user_data']['userid']) || empty($_SESSION['authorized'])) {
    http_response_code(401);
    exit('User not authenticated');
}

$user = $_SESSION['user_data']['userid'];

// Check if the 'chat_id' and 'title' variables are set in the $_POST array
if(isset($_POST['chat_id']) && isset($_POST['title'])) {
    $chat_id = filter_input(INPUT_POST, 'chat_id', FILTER_SANITIZE_STRING);
    $new_title = filter_input(INPUT_POST, 'title', FILTER_SANITIZE_STRING);

    if (!$chat_id || !$new_title) {
        die("invalid input");
    }

    if (!verify_user_chat($user, $chat_id)) {
        http_response_code(403);
        exit('Not authorized to edit this chat');
    }

    // Use the existing update_chat_title function
    update_chat_title($user, $chat_id, $new_title);
}
