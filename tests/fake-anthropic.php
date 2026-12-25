<?php

// Answers like the Anthropic API, for scripts/check.sh. It writes every request to its log.

$request = (string) file_get_contents('php://input');
file_put_contents('php://stderr', "REQUEST $request\n");

header('Content-Type: application/json');
if ($_SERVER['REQUEST_URI'] !== '/v1/messages' || ($_SERVER['HTTP_X_API_KEY'] ?? '') !== 'fake') {
    http_response_code(401);
    echo '{"type":"error","error":{"type":"authentication_error","message":"invalid x-api-key"}}';
    exit;
}

echo json_encode([
    'id' => 'msg_1',
    'type' => 'message',
    'role' => 'assistant',
    'model' => 'claude-haiku-5-5',
    'content' => [['type' => 'text', 'text' => json_encode([
        'category' => 'billing',
        'priority' => 'P2',
        'language' => 'en',
        'summary' => 'The customer was charged twice.',
        'suggested_reply' => 'Hello, which invoice is it about?',
        'confidence' => 0.9,
    ])]],
    'stop_reason' => 'end_turn',
    'usage' => ['input_tokens' => 1000, 'output_tokens' => 200],
]);
