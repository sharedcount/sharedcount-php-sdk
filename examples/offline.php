<?php
require_once __DIR__ . '/../index.php';

// Decode local responses with the same helper used by SharedcountApi::get().
$directory = __DIR__ . '/../tests/fixtures/v1/';
foreach (['facebook_pinterest', 'zero_counts', 'unavailable_provider'] as $example) {
    $counts = CurlHelper::curlGet('file://' . $directory . 'lookup_' . $example . '.json');
    $facebook = $counts['Facebook']['total_count'] ?? 'unavailable';
    $pinterest = $counts['Pinterest'] ?? 'unavailable';
    echo "Facebook $facebook, Pinterest $pinterest\n";
}
