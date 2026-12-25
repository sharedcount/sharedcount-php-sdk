<?php
require_once __DIR__ . '/fixtures.php';

function stubResponse(array $request)
{
    if (preg_match('~^/fixtures/([^/]+)(/.*)$~', $request['path'], $matches)) {
        $request['path'] = $matches[2];
        return fixtureResponse($matches[1], $request);
    }

    if ($request['path'] === '/overages/v1.0/usage') {
        return [200, '{"2026-12-26":{"allow_overages":1,"date":"2026-12-26","queries":1,"quota":1000}}'];
    }

    if ($request['path'] === '/v1.0/domain_whitelist' && $request['method'] === 'GET') {
        return [302, '/v1.0/user/domain_whitelist?' . $request['query'] . '&redirected=1'];
    }

    // Test-only lookup values select responses without changing the client.
    $url = $request['params']['url'] ?? '';
    switch ($url) {
        case 'rate-limit':
            return [429, '{"error":{"message":"Slow down","retry":true}}'];
        case 'invalid':
            return [200, '{broken'];
        case 'empty':
            return [502, ''];
        case 'null':
        case 'false':
        case '0':
            return [200, $url];
        case 'slow':
            sleep(4);
            break;
    }

    if ($request['body'] === 'reject-bulk') {
        return [400, '{"error":"Invalid batch"}'];
    }
    if ($request['path'] === '/v1.0/bulk' && $request['method'] === 'POST') {
        $request['bulk_id'] = 'job +/%2B?x=a&y=#ü';
    }
    return [200, json_encode($request)];
}

if (PHP_SAPI === 'cli-server') {
    [$status, $response] = stubResponse([
        'method' => $_SERVER['REQUEST_METHOD'],
        'path' => parse_url($_SERVER['REQUEST_URI'], PHP_URL_PATH),
        'params' => $_GET,
        'query' => $_SERVER['QUERY_STRING'] ?? '',
        'body' => file_get_contents('php://input'),
        'contentType' => $_SERVER['CONTENT_TYPE'] ?? null,
    ]);
    if ($status === 302) {
        header('Location: ' . $response, true, 302);
    } else {
        http_response_code($status);
        header('Content-Type: application/json');
        echo $response;
    }
}
