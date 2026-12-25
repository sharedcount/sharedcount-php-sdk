<?php
// Only loaded for --mock. Keep declarations conditional so lint works with ext-curl.
if (PHP_SAPI === 'cli' && !extension_loaded('curl')) {
    require_once __DIR__ . '/router.php';

    foreach ([
        'CURLOPT_URL', 'CURLOPT_RETURNTRANSFER', 'CURLOPT_ENCODING', 'CURLOPT_MAXREDIRS',
        'CURLOPT_TIMEOUT', 'CURLOPT_CONNECTTIMEOUT', 'CURLOPT_FOLLOWLOCATION',
        'CURLOPT_HTTP_VERSION', 'CURL_HTTP_VERSION_1_1', 'CURLOPT_CUSTOMREQUEST',
        'CURLOPT_POSTFIELDS', 'CURLOPT_HTTPHEADER', 'CURLINFO_HTTP_CODE',
    ] as $option) {
        define($option, $option);
    }
    define('CURLE_COULDNT_CONNECT', 7);
    define('CURLE_OPERATION_TIMEDOUT', 28);

    class MockSetupException extends RuntimeException
    {
        public function __construct($message, $code, $detail)
        {
            parent::__construct($message . $detail);
            $this->code = $code;
        }
    }

    class MockSetupError extends Error
    {
    }

    function curl_init()
    {
        return new stdClass();
    }

    function curl_setopt_array($handle, $options)
    {
        if (class_exists(ValueError::class, false) && strpos($options[CURLOPT_URL], "\0") !== false) {
            throw new ValueError('cURL option must not contain any null bytes');
        }
        parse_str(parse_url($options[CURLOPT_URL], PHP_URL_QUERY) ?? '', $params);
        switch ($params['url'] ?? '') {
            case 'setup-error':
                throw new LogicException('Simulated setup failure', 42, new Exception('Previous failure'));
            case 'custom-error':
                throw new MockSetupException('Custom failure', 43, ' during setup');
            case 'string-code':
                throw new MockSetupException('Custom failure', 'E_SETUP', ' with string code');
            case 'engine-error':
                throw new Error('Simulated error', 44);
            case 'type-error':
                throw new TypeError('Simulated type error');
            case 'custom-engine-error':
                throw new MockSetupError('Custom error', 44);
            case 'fiber-error':
                // Suspending outside a fiber raises the internal-only FiberError.
                Fiber::suspend();
                break;
            case 'url-in-message':
                throw new LogicException('Failed setting ' . $options[CURLOPT_URL], 45);
            case 'key-in-message':
                throw new TypeError('Invalid key ' . $params['apikey'], 46);
            case 'encoded-key-in-message':
                throw new MockSetupException('Invalid key ', 47, rawurlencode($params['apikey']));
            case ValueError::class:
            case ArgumentCountError::class:
            case ArithmeticError::class:
            case DivisionByZeroError::class:
            case UnhandledMatchError::class:
                $type = $params['url'];
                throw new $type('Simulated error', 48, new Exception('Previous failure'));
        }
        $handle->options = $options;
        return true;
    }

    function curl_exec($handle)
    {
        $options = $handle->options;
        $url = parse_url($options[CURLOPT_URL]);
        checkSame('127.0.0.1', $url['host'], 'mock host');
        $query = $url['query'] ?? '';
        parse_str($query, $params);
        $refused = $url['port'] === 2;
        $slow = ($params['url'] ?? '') === 'slow';
        $timeout = ($refused && $url['path'] === '/v1.0/bulk') || $slow ? 1 : 30;
        checkSame($timeout, $options[CURLOPT_TIMEOUT], 'total timeout');
        checkSame(min(10, $timeout), $options[CURLOPT_CONNECTTIMEOUT], 'connection timeout');
        checkSame(true, $options[CURLOPT_RETURNTRANSFER], 'return response');
        checkSame(true, $options[CURLOPT_FOLLOWLOCATION], 'follow redirects');
        checkSame(10, $options[CURLOPT_MAXREDIRS], 'redirect limit');

        if ($refused || $slow) {
            $handle->error = $refused ? CURLE_COULDNT_CONNECT : CURLE_OPERATION_TIMEDOUT;
            return false;
        }

        [$handle->status, $response] = stubResponse([
            'method' => $options[CURLOPT_CUSTOMREQUEST] ?? 'GET',
            'path' => $url['path'],
            'params' => $params,
            'query' => $query,
            'body' => $options[CURLOPT_POSTFIELDS] ?? '',
            'contentType' => isset($options[CURLOPT_HTTPHEADER])
                ? str_replace('Content-Type: ', '', $options[CURLOPT_HTTPHEADER][0]) : null,
        ]);
        if ($handle->status === 302) {
            $handle->options[CURLOPT_URL] = 'http://127.0.0.1:1' . $response;
            return curl_exec($handle);
        }
        return $response;
    }

    function curl_getinfo($handle, $option)
    {
        checkSame(CURLINFO_HTTP_CODE, $option, 'HTTP status selection');
        return $handle->status;
    }

    function curl_errno($handle)
    {
        return $handle->error;
    }

    function curl_strerror($code)
    {
        return 'Simulated transfer failure';
    }

    function curl_close($handle)
    {
    }
}
