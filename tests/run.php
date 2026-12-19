<?php
if (PHP_SAPI !== 'cli') {
    exit;
}
require_once __DIR__ . '/client.php';

function bindLoopback()
{
    $socket = stream_socket_server('tcp://127.0.0.1:0', $errno, $message, STREAM_SERVER_BIND);
    if (!$socket) {
        throw new Exception('Cannot reserve a loopback port. For mock-only checks use php -n tests/run.php --mock');
    }
    return $socket;
}

function waitForServer($server, $address)
{
    for ($attempt = 0; $attempt < 100; $attempt++) {
        if (!proc_get_status($server)['running']) {
            break;
        }
        $connection = @stream_socket_client('tcp://' . $address, $errno, $message, 0.1);
        if ($connection) {
            fclose($connection);
            return;
        }
        usleep(50000);
    }
    throw new Exception('PHP stub server did not start.');
}

function runWithServer()
{
    // Never send test traffic to a configured HTTP proxy.
    putenv('no_proxy=127.0.0.1');
    putenv('NO_PROXY=127.0.0.1');
    $socket = bindLoopback();
    $address = stream_socket_get_name($socket, false);
    fclose($socket);

    $server = proc_open(
        [PHP_BINARY, '-S', $address, __DIR__ . '/router.php'],
        [0 => ['pipe', 'r'], 1 => ['pipe', 'w'], 2 => ['redirect', 1]],
        $pipes,
        __DIR__,
        []
    );
    if (!is_resource($server)) {
        throw new Exception('Could not start the PHP stub server.');
    }
    try {
        waitForServer($server, $address);
        // Keeping a bound port without a listener gives a local connection refusal.
        $refused = bindLoopback();
        try {
            runTests('http://' . $address, 'http://' . stream_socket_get_name($refused, false));
        } finally {
            fclose($refused);
        }
    } finally {
        proc_terminate($server);
        foreach ($pipes as $pipe) {
            fclose($pipe);
        }
        proc_close($server);
    }
}

try {
    if (in_array('--mock', $argv, true)) {
        if (extension_loaded('curl')) {
            throw new Exception('Mock mode needs a PHP CLI without ext-curl. Try php -n tests/run.php --mock');
        }
        require __DIR__ . '/mock_curl.php';
        echo "Running with simulated cURL and no sockets.\n";
        runTests('http://127.0.0.1:1', 'http://127.0.0.1:2');
    } else {
        if (!extension_loaded('curl')) {
            throw new Exception('The HTTP suite requires ext-curl.');
        }
        runWithServer();
    }
    echo "All tests passed.\n";
} catch (Throwable $error) {
    fwrite(STDERR, 'FAIL ' . $error->getMessage() . "\n");
    exit(1);
}
