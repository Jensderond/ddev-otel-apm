<?php
// A stand-in for Jaeger's query API: gives the traces that analyze-test.php wrote to /tmp/traces.

$id = basename((string) parse_url($_SERVER['REQUEST_URI'], PHP_URL_PATH));
$file = "/tmp/traces/{$id}.json";
header('Content-Type: application/json');
if (!is_file($file)) {
    http_response_code(404);
    echo '{"error":{"message":"trace not found"}}';

    return;
}
// Like the real one now and then, when a trace is read while its spans come in: once an empty 500.
if (is_file("{$file}.fails")) {
    unlink("{$file}.fails");
    http_response_code(500);

    return;
}
readfile($file);
