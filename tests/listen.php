<?php

// A small WebSocket client for scripts/check.sh. Prints the events of the channel of a team.
//   php tests/listen.php <token> <team> <seconds>

/** @var list<string> $argv */
[, $token, $team, $seconds] = $argv;
$channel = "private-teams.$team";

$socket = stream_socket_client('tcp://reverb:8080', timeout: 5) ?: exit("no connection\n");
fwrite($socket, "GET /app/triagedesk?protocol=7 HTTP/1.1\r\nHost: reverb\r\nUpgrade: websocket\r\nConnection: Upgrade\r\n"
    .'Sec-WebSocket-Key: '.base64_encode(random_bytes(16))."\r\nSec-WebSocket-Version: 13\r\n\r\n");
while (trim((string) fgets($socket)) !== '') {
    // The headers of the answer.
}

/** @return array{event?: string, data?: string}|null The next message, or null when there is none in time */
$read = function () use ($socket): ?array {
    $head = (string) fread($socket, 2);
    if (strlen($head) < 2) {
        return null;
    }
    $length = ord($head[1]) & 127;
    if ($length === 126) {
        $length = hexdec(bin2hex((string) stream_get_contents($socket, 2)));
    }
    $message = json_decode((string) stream_get_contents($socket, (int) $length), true);

    /** @var array{event?: string, data?: string} */
    return is_array($message) ? $message : [];
};

$hello = json_decode($read()['data'] ?? '', true);
$socketId = is_array($hello) && is_string($hello['socket_id'] ?? null) ? $hello['socket_id'] : exit("no greeting\n");

$answer = (string) file_get_contents('http://api:8080/api/broadcasting/auth', false, stream_context_create(['http' => [
    'method' => 'POST',
    'header' => "Authorization: Bearer $token\r\nContent-Type: application/json",
    'content' => json_encode(['socket_id' => $socketId, 'channel_name' => $channel]),
    'ignore_errors' => true,
]]));
$auth = json_decode($answer, true);
if (! is_array($auth) || ! isset($auth['auth'])) {
    exit("refused\n");
}

$frame = (string) json_encode(['event' => 'pusher:subscribe', 'data' => ['channel' => $channel, 'auth' => $auth['auth']]]);
$mask = random_bytes(4);
fwrite($socket, "\x81".chr(0x80 | 126).pack('n', strlen($frame)).$mask.($frame ^ str_repeat($mask, intdiv(strlen($frame), 4) + 1)));

$end = microtime(true) + (float) $seconds;
while (($left = $end - microtime(true)) > 0) {
    stream_set_timeout($socket, (int) $left + 1);
    $message = $read();
    if ($message === null) {
        break;
    }
    echo ($message['event'] ?? '?').' '.($message['data'] ?? '')."\n";
}
