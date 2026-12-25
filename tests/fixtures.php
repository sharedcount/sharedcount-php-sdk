<?php
function fixtureCases()
{
    $manifest = file_get_contents(__DIR__ . '/fixtures/v1/manifest.json');
    $corpus = json_decode($manifest, true, 512, JSON_THROW_ON_ERROR);
    if (($corpus['revision'] ?? null) !== 2) {
        throw new Exception('Expected revision 2 of the v1 fixture corpus');
    }
    // Some error cases specify only a response. Supply the required method arguments.
    $defaults = [
        'lookup' => ['query' => ['url' => 'https://example.org/']],
        'bulk_submit' => ['body_lines' => [], 'content_type' => 'text/plain'],
        'bulk_poll' => ['query' => ['bulk_id' => '']],
    ];
    $cases = [];
    foreach ($corpus['cases'] as $case) {
        $case['request'] = ($case['request'] ?? []) + ($defaults[$case['endpoint']] ?? []);
        $cases[$case['id']] = $case;
    }
    return $cases;
}

function fixtureBody(array $case)
{
    $body = file_get_contents(__DIR__ . '/fixtures/v1/' . $case['file']);
    if ($body === false) {
        throw new Exception('Cannot read fixture ' . $case['id']);
    }
    return $body;
}

// The case prefix selects the response even when two polls send identical requests.
function fixtureResponse($id, array $request)
{
    $cases = fixtureCases();
    if (!isset($cases[$id])) {
        return [404, '{"error":"Unknown fixture"}'];
    }
    $case = $cases[$id];
    $input = $case['request'];
    $params = $case['endpoint'] === 'status' ? [] : ['apikey' => ''];
    $params += $input['query'] ?? [];

    // The PHP client has always sent the lookup root without a trailing slash.
    $expected = [
        'method' => $case['method'],
        'path' => $case['endpoint'] === 'lookup' ? rtrim($case['path'], '/') : $case['path'],
        'params' => $params,
        'query' => http_build_query($params, '', '&', PHP_QUERY_RFC3986),
        'body' => implode("\n", $input['body_lines'] ?? []),
        'contentType' => $input['content_type'] ?? null,
    ];
    foreach ($expected as $field => $value) {
        if ($request[$field] !== $value) {
            return [500, json_encode(['mismatch' => $field])];
        }
    }
    return [$case['status'], fixtureBody($case)];
}

function callFixture(SharedcountApi $client, array $case)
{
    $input = $case['request'];
    switch ($case['endpoint']) {
        case 'lookup':
            return $client->get($input['query']['url']);
        case 'quota':
            return $client->quota();
        case 'usage':
            return $client->usage();
        case 'domain_whitelist':
            return $client->getWhiteListedDomains();
        case 'status':
            return $client->status();
        case 'bulk_submit':
            return $client->bulkPost($input['body_lines']);
        case 'bulk_poll':
            return $client->bulkGet($input['query']['bulk_id']);
        default:
            throw new Exception('Unknown fixture endpoint ' . $case['endpoint']);
    }
}

// Pin the corrected contract independently of the router's fixture data.
function checkRevisionTwoResponse($id, array $result, $status)
{
    switch ($id) {
        case 'error_expired_bulk_id':
            checkSame(410, $status, 'expired bulk ID status');
            break;
        case 'domain_whitelist':
            checkSame(['example.org', 'blog.example.org'], $result['domains'], 'whitelist domains');
            checkSame(true, $result['whitelist_domains_enabled'], 'whitelist enabled flag');
            break;
        case 'usage':
            checkSame([0, null], array_column($result, 'allow_overages'), 'integer and null overage flags');
            break;
        case 'bulk_submit_invalid_urls':
            checkSame('not a url, ', $result['error']['Failed urls'], 'failed URL trailing delimiter');
            break;
    }
}

function checkFixtures($origin, ReflectionProperty $base)
{
    $client = new SharedcountApi('');
    $cases = fixtureCases();
    checkSame(22, count($cases), 'v1 fixture count');
    foreach ($cases as $id => $case) {
        $base->setValue($client, $origin . '/fixtures/' . $id . '/v1.0');
        if ($id === 'malformed_json' || $id === 'empty_body') {
            $error = expectFailure(UnexpectedValueException::class, fn() => callFixture($client, $case), $id);
            checkSame(true, strpos($error->getMessage(), 'Invalid JSON') !== false, "$id message");
        } else {
            $result = callFixture($client, $case);
            if ($client->getLastHttpStatus() === 500 && isset($result['mismatch'])) {
                throw new Exception("$id request mismatch in " . $result['mismatch']);
            }
            $expected = json_decode(fixtureBody($case), true, 512, JSON_THROW_ON_ERROR);
            checkSame(true, is_array($result), "$id array response");
            checkSame($expected, $result, "$id complete JSON response");
            checkRevisionTwoResponse($id, $result, $client->getLastHttpStatus());
        }
        checkSame($case['status'], $client->getLastHttpStatus(), "$id HTTP status");
    }
    // Revision 2 supplies 0 and null. Exercise the other valid integer separately.
    $base->setValue($client, $origin . '/overages/v1.0');
    checkSame(1, $client->usage()['2026-12-26']['allow_overages'], 'integer overages enabled');
    echo 'PASS ' . count($cases) . " shared v1 revision 2 fixtures and enabled overages\n";
}
