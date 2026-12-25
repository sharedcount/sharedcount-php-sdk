<?php
require_once __DIR__ . '/fixtures.php';

// Run with "php tests/run.php". Do not rely on zend.assertions being enabled.
function checkSame($expected, $actual, $description)
{
    if ($expected !== $actual) {
        throw new Exception($description);
    }
}

function expectFailure($class, callable $call, $description)
{
    try {
        $call();
    } catch (Throwable $e) {
        checkSame($class, get_class($e), $description . ' exception type');
        return $e;
    }
    throw new Exception($description . ' did not throw');
}

function checkRequest($response, $method, $path, $params)
{
    checkSame($method, $response['method'], "$path method");
    checkSame('/v1.0' . $path, $response['path'], "$path path");
    checkSame($params, $response['params'], "$path decoded parameters");

    $pairs = [];
    foreach ($params as $name => $value) {
        $pairs[] = $name . '=' . rawurlencode($value);
    }
    checkSame(implode('&', $pairs), $response['query'], "$path RFC 3986 query");
    if ($method === 'GET') {
        checkSame('', $response['body'], "$path GET body");
    }
}

function checkTraceContents(Throwable $error, $key, $url, $description)
{
    checkSame(null, $error->getPrevious(), "$description previous exception");
    checkSame(true, isset($error->getTrace()[0]['args']), "$description captured arguments");
    $formats = [
        'message' => $error->getMessage(),
        'trace' => print_r($error->getTrace(), true),
        'trace string' => $error->getTraceAsString(),
        'exception string' => (string) $error,
    ];
    foreach ($formats as $format => $rendered) {
        foreach ([$key, rawurlencode($key), $url, 'apikey='] as $sensitive) {
            checkSame(false, strpos($rendered, $sensitive), "$description leaked in $format");
        }
    }
}

function checkFailureTraces($origin, $refusedOrigin, ReflectionProperty $base)
{
    ini_set('zend.exception_ignore_args', '0');
    checkSame(false, (bool) ini_get('zend.exception_ignore_args'), 'exception argument capture enabled');
    // Older PHP versions have a fixed limit for rendered arguments.
    ini_set('zend.exception_string_param_max_len', '4096');

    $key = bin2hex(random_bytes(16)) . '+/';
    $client = new SharedcountApi($key);
    $cases = [
        [$origin, 'invalid', UnexpectedValueException::class, 0, null],
        [$refusedOrigin, 'invalid', RuntimeException::class, CURLE_COULDNT_CONNECT,
            'cURL request failed: ' . curl_strerror(CURLE_COULDNT_CONNECT)],
    ];
    if (class_exists(ValueError::class, false)) {
        // A null byte in a lookup parameter would be percent-encoded.
        $cases[] = [$origin . "/\0", 'null-byte', ValueError::class, 0, null];
    }
    if (!extension_loaded('curl')) {
        $cases[] = [$origin, 'setup-error', LogicException::class, 42, 'Simulated setup failure'];
        $cases[] = [$origin, 'custom-error', RuntimeException::class, 43, 'Custom failure during setup'];
        $cases[] = [$origin, 'string-code', RuntimeException::class, 0, 'Custom failure with string code'];
        $cases[] = [$origin, 'engine-error', Error::class, 44, 'Simulated error'];
        $cases[] = [$origin, 'type-error', TypeError::class, 0, 'Simulated type error'];
        $cases[] = [$origin, 'custom-engine-error', RuntimeException::class, 44, 'Custom error'];
        if (class_exists(Fiber::class, false)) {
            $cases[] = [$origin, 'fiber-error', RuntimeException::class, 0, null];
        }
        $redacted = 'cURL request failed (sensitive details redacted).';
        $cases[] = [$origin, 'url-in-message', LogicException::class, 45, $redacted];
        $cases[] = [$origin, 'key-in-message', TypeError::class, 46, $redacted];
        $cases[] = [$origin, 'encoded-key-in-message', RuntimeException::class, 47, $redacted];
        foreach ([
            ValueError::class, ArgumentCountError::class, ArithmeticError::class,
            DivisionByZeroError::class, UnhandledMatchError::class,
        ] as $type) {
            if (class_exists($type, false)) {
                $cases[] = [$origin, $type, $type, 48, 'Simulated error'];
            }
        }
    } else {
        // Native cURL converts POST fields to strings during setup.
        // PHP 7.4 cURL does not stringify object POST fields, so this path only throws on PHP 8+.
        if (PHP_VERSION_ID >= 80000) {
        $body = new class {
            public function __toString()
            {
                throw new LogicException('Cannot submit http://127.0.0.1/path?customer=private');
            }
        };
        $error = expectFailure(LogicException::class, fn() => CurlHelper::curlPost($origin, $body), 'POST conversion');
        checkSame(false, strpos($error->getMessage(), 'customer='), 'POST conversion query omitted');
        checkSame(null, $error->getPrevious(), 'POST conversion previous exception');
        }
    }

    foreach ($cases as [$host, $input, $class, $code, $message]) {
        $base->setValue($client, $host . '/v1.0');
        $url = $host . '/v1.0?apikey=' . rawurlencode($key) . '&url=' . $input;
        // Passing these closures to expectFailure would put their captures in its own trace frame.
        foreach ([
            'client' => fn() => $client->get($input),
            'request' => fn() => (new CurlHelper())->request($url),
            'curlGet' => fn() => CurlHelper::curlGet($url),
            'curlPost' => fn() => CurlHelper::curlPost($url, 'one'),
        ] as $name => $call) {
            $description = "$name $input $class";
            try {
                $call();
            } catch (Throwable $error) {
                checkSame($class, get_class($error), "$description exception type");
                checkTraceContents($error, $key, $url, $description);
                checkSame($code, $error->getCode(), "$description code");
                if ($message !== null) {
                    checkSame($message, $error->getMessage(), "$description message");
                }
                continue;
            }
            throw new Exception("$description did not throw");
        }
    }
    echo "PASS authenticated URLs omitted from captured and rendered exceptions\n";
}

function runTests($origin, $refusedOrigin)
{
    // Verify the legacy entry point without the repository root on the include path.
    chdir(__DIR__);
    set_include_path('.');
    require __DIR__ . '/../index.php';
    require_once __DIR__ . '/../lib/api.php';
    checkSame(true, class_exists('SharedcountApi', false), 'API included');
    checkSame(true, class_exists('CurlHelper', false), 'helper included');

    // Override only the private base URL. Production callers still use HTTPS.
    $client = new SharedcountApi('initial');
    $base = new ReflectionProperty(SharedcountApi::class, 'url');
    if (PHP_VERSION_ID < 80100) {
        $base->setAccessible(true);
    }
    checkSame('https://api.sharedcount.com/v1.0', $base->getValue($client), 'default base');
    $client->setSubDomain('custom');
    checkSame('https://custom.sharedcount.com/v1.0', $base->getValue($client), 'subdomain setter');
    $client = new SharedcountApi('initial', 'other');
    checkSame('https://other.sharedcount.com/v1.0', $base->getValue($client), 'constructor subdomain');
    $base->setValue($client, $origin . '/v1.0');
    checkSame(null, $client->getLastHttpStatus(), 'initial status');
    echo "PASS includes and legacy constructor\n";

    checkRequest($client->quota(), 'GET', '/quota', ['apikey' => 'initial']);
    $auth = ['apikey' => 'test &+=#?%2F/雪'];
    $client->setApiToken($auth['apikey']);
    $urls = [
        'https://example.test/?x=a=b&apikey=extra&url=other#more?x=1',
        'https://example.test/a+b c?q=one+two&escaped=%26%3D%2B%20%25%23%2F',
        'https://例え.test/雪/é?q=قهوة&lang=日本語#☕',
        'https%3A%2F%2Fexample.test%2F%3Fa%3Db',
    ];
    foreach ($urls as $url) {
        checkRequest($client->get($url), 'GET', '', $auth + ['url' => $url]);
        checkSame(200, $client->getLastHttpStatus(), 'lookup status');
    }
    $uri = new class {
        public function __toString()
        {
            return 'https://example.test/?q=1+2';
        }
    };
    checkRequest($client->get($uri), 'GET', '', $auth + ['url' => (string) $uri]);
    checkRequest($client->quota(), 'GET', '/quota', $auth);
    checkRequest($client->usage(), 'GET', '/usage', $auth);
    checkRequest($client->status(), 'GET', '/status', []);
    checkRequest($client->getWhiteListedDomains(), 'GET', '/user/domain_whitelist', $auth + ['redirected' => '1']);
    checkSame(200, $client->getLastHttpStatus(), 'final status after redirect');
    echo "PASS lookup encoding, quota, usage, public status and allowlist redirect\n";

    $post = $client->bulkPost($urls);
    checkRequest($post, 'POST', '/bulk', $auth);
    checkSame('text/plain', $post['contentType'], 'bulk content type');
    checkSame(implode("\n", $urls), $post['body'], 'exact newline-delimited bulk body');
    checkRequest($client->bulkGet($post['bulk_id']), 'GET', '/bulk', $auth + ['bulk_id' => $post['bulk_id']]);
    checkRequest($client->bulkGet(42), 'GET', '/bulk', $auth + ['bulk_id' => '42']);
    checkRequest($client->bulkPost([]), 'POST', '/bulk', $auth);
    echo "PASS bulk submission and polling\n";

    checkRequest(CurlHelper::curlGet($origin . '/v1.0/status'), 'GET', '/status', []);
    $post = CurlHelper::curlPost($origin . '/v1.0/bulk', 'one');
    checkRequest($post, 'POST', '/bulk', []);
    checkSame('one', $post['body'], 'static curlPost body');
    checkSame(null, $client->get('null'), 'valid JSON null');
    checkSame(false, $client->get('false'), 'valid JSON false');
    checkSame(0, $client->get('0'), 'valid JSON zero');
    echo "PASS static helpers and scalar JSON compatibility\n";

    $copy = clone $client;
    checkSame(['error' => ['message' => 'Slow down', 'retry' => true]], $client->get('rate-limit'), 'GET error payload');
    checkSame(429, $client->getLastHttpStatus(), 'GET error status');
    checkSame(['error' => 'Invalid batch'], $client->bulkPost(['reject-bulk']), 'POST error payload');
    checkSame(400, $client->getLastHttpStatus(), 'POST error status');
    checkSame(200, $copy->getLastHttpStatus(), 'independent client status');

    foreach (['invalid' => 200, 'empty' => 502] as $input => $status) {
        $error = expectFailure(UnexpectedValueException::class, fn() => $client->get($input), $input);
        checkSame($status, $client->getLastHttpStatus(), "$input JSON status");
        checkSame(false, strpos($error->getMessage(), '{broken'), 'response omitted from exception');
    }
    echo "PASS HTTP error payloads, malformed JSON and empty responses\n";

    checkFixtures($origin, $base);
    checkFailureTraces($origin, $refusedOrigin, $base);

    foreach ([0, -1, 0.5, '1', true, null] as $badTimeout) {
        expectFailure(InvalidArgumentException::class, fn() => $client->setTimeout($badTimeout), 'invalid timeout');
    }
    $client->setTimeout(1);
    $base->setValue($client, $refusedOrigin . '/v1.0');
    $error = expectFailure(RuntimeException::class, fn() => $client->bulkPost($urls), 'connection refused');
    checkSame(CURLE_COULDNT_CONNECT, $error->getCode(), 'connection error code');
    checkSame(false, strpos($error->getMessage(), 'apikey'), 'query omitted from exception');
    checkSame(null, $client->getLastHttpStatus(), 'status cleared after transport failure');
    $base->setValue($client, $origin . '/v1.0');
    $error = expectFailure(RuntimeException::class, fn() => $client->get('slow'), 'timeout');
    checkSame(CURLE_OPERATION_TIMEDOUT, $error->getCode(), 'timeout error code');
    checkSame(null, $client->getLastHttpStatus(), 'timeout status');
    echo "PASS transport failures and configurable timeout\n";
}
