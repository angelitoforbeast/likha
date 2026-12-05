<?php

/**
 * Spec 355, amendment 355-1: a local web server for TableStepsReviewTest (php -S 127.0.0.1:<port> this-file), so the API
 * limits are checked on a real HTTP transfer. Local only; it reads nothing and writes nothing.
 */
if (($_SERVER['REMOTE_ADDR'] ?? '') !== '127.0.0.1') exit;
$path = (string) parse_url($_SERVER['REQUEST_URI'], PHP_URL_PATH);
$stream = function (int $bytes) {
    $chunk = str_repeat('a', 65536);
    for ($sent = 0; $sent < $bytes && !connection_aborted(); $sent += 65536) {
        echo $chunk;
        @ob_flush();
        flush();
    }
};

switch ($path) {
    case '/ok':
        header('Content-Type: application/json');
        echo json_encode(['data' => [['waybill' => 'JT9', 'status' => 'Delivered']]]);
        break;
    case '/gzip':
        // About 50 KB on the wire, 50 MB once decompressed.
        header('Content-Type: application/json');
        header('Content-Encoding: gzip');
        echo gzencode(str_repeat('a', 50 * 1048576), 9);
        break;
    case '/length':
        header('Content-Type: application/json');
        header('Content-Length: 5000000');
        $stream(5000000);
        break;
    case '/long':
        // No Content-Length: 30 MB that only stops when the client goes.
        header('Content-Type: application/json');
        $stream(30 * 1048576);
        break;
    case '/missing-html':
        http_response_code(404);
        header('Content-Type: text/html');
        echo '<html><body>Not Found</body></html>';
        break;
    default:
        http_response_code(404);
}
