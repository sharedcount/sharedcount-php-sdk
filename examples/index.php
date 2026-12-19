<?php
require_once __DIR__ . '/../index.php';

$apiKey = getenv('SHAREDCOUNT_API_KEY');
if ($apiKey === false || $apiKey === '') {
    echo "Set SHAREDCOUNT_API_KEY before running this example.\n";
    exit(1);
}

$client = new SharedcountApi($apiKey);
$client->setTimeout(15);

function checkResponse(SharedcountApi $client, $result)
{
    $status = $client->getLastHttpStatus();
    if ($status >= 400) {
        throw new RuntimeException("SharedCount returned HTTP $status.");
    }
    return $result;
}

try {
    $url = 'https://example.com/article?lang=en&view=full#comments';
    $counts = checkResponse($client, $client->get($url));

    $urls = [$url, 'https://example.com/another-article'];
    $submission = checkResponse($client, $client->bulkPost($urls));
    if (!isset($submission['bulk_id'])) {
        throw new RuntimeException('SharedCount did not return a bulk ID.');
    }

    // Poll once. If the job is pending, keep the ID and poll again later.
    $bulkResponse = checkResponse($client, $client->bulkGet($submission['bulk_id']));
    $usage = checkResponse($client, $client->usage());
    $quota = checkResponse($client, $client->quota());
    $domains = checkResponse($client, $client->getWhiteListedDomains());
    $status = checkResponse($client, $client->status());
    echo "All requests completed.\n";
} catch (RuntimeException $error) {
    echo $error->getMessage(), "\n";
    exit(1);
}
