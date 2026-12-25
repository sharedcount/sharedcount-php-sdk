<?php
class CurlHelper
{
    private $timeout = 30;
    private $lastHttpStatus;

    public static function curlGet($url)
    {
        return (new self())->request(self::takeUrl($url));
    }

    public static function curlPost($url, $data)
    {
        return (new self())->request(self::takeUrl($url), $data ?? '');
    }

    // PHP captures the current parameter values in exception traces. Clear each
    // public method's local argument before any operation that can fail.
    private static function takeUrl(&$url)
    {
        $target = $url;
        $url = null;
        return $target;
    }

    public function setTimeout($seconds)
    {
        if (!is_int($seconds) || $seconds < 1) {
            throw new InvalidArgumentException('Timeout must be a positive integer in seconds.');
        }
        $this->timeout = $seconds;
    }

    public function getLastHttpStatus()
    {
        return $this->lastHttpStatus;
    }

    // A null body selects GET. An empty string still submits a POST.
    public function request($url, $body = null)
    {
        $this->lastHttpStatus = null;
        $target = self::takeUrl($url);
        try {
            $response = $this->transfer($target, $body);
        } catch (Throwable $error) {
            // The transfer and native cURL frames can contain the URL and
            // options array. Recreate the failure without chaining those frames.
            $message = self::safeMessage($error->getMessage(), $target);
            $code = $error->getCode();
            $code = is_numeric($code) ? (int) $code : 0;
            $type = self::canRecreate($error) ? get_class($error) : RuntimeException::class;
            throw new $type($message, $code);
        }

        // Preserve JSON payloads even on HTTP errors.
        $result = json_decode($response, true);
        if (json_last_error() !== JSON_ERROR_NONE) {
            throw new UnexpectedValueException(
                'Invalid JSON response (HTTP ' . $this->lastHttpStatus . '): ' . json_last_error_msg()
            );
        }
        return $result;
    }

    private static function canRecreate(Throwable $error)
    {
        // Only use the standard Error constructor on built-in classes present
        // in this PHP version. Some built-ins (e.g. FiberError) override it.
        if ($error instanceof Error) {
            $class = new ReflectionClass($error);
            return $class->isInternal()
                && $class->getConstructor()->getDeclaringClass()->getName() === Error::class;
        }

        // Custom subclasses can require extra arguments or have side effects.
        return in_array(get_class($error), [
            Exception::class, JsonException::class,
            LogicException::class, BadFunctionCallException::class, BadMethodCallException::class,
            DomainException::class, InvalidArgumentException::class, LengthException::class,
            OutOfRangeException::class, RuntimeException::class, OutOfBoundsException::class,
            OverflowException::class, RangeException::class, UnderflowException::class,
            UnexpectedValueException::class,
        ], true);
    }

    private static function safeMessage($message, $url)
    {
        // User code can throw during option conversion. Discard the whole
        // diagnostic if it quotes a query or a key, even without its label.
        $redacted = 'cURL request failed (sensitive details redacted).';
        if (stripos($message, 'apikey=') !== false || preg_match('~https?://[^?\s]*\?~i', $message)) {
            return $redacted;
        }
        if (is_string($url) && preg_match_all('/[?&]apikey=([^&#]+)/i', $url, $matches)) {
            foreach ($matches[1] as $key) {
                if (strpos($message, $key) !== false || strpos($message, urldecode($key)) !== false) {
                    return $redacted;
                }
            }
        }
        return $message;
    }

    private function transfer($url, $body)
    {
        $curl = curl_init();
        if ($curl === false) {
            throw new RuntimeException('Failed to initialize cURL.');
        }

        $options = [
            CURLOPT_URL => $url,
            CURLOPT_RETURNTRANSFER => true,
            CURLOPT_ENCODING => '',
            CURLOPT_MAXREDIRS => 10,
            CURLOPT_TIMEOUT => $this->timeout,
            CURLOPT_CONNECTTIMEOUT => min(10, $this->timeout),
            CURLOPT_FOLLOWLOCATION => true,
            CURLOPT_HTTP_VERSION => CURL_HTTP_VERSION_1_1,
        ];
        if ($body !== null) {
            $options[CURLOPT_CUSTOMREQUEST] = 'POST';
            $options[CURLOPT_POSTFIELDS] = $body;
            $options[CURLOPT_HTTPHEADER] = ['Content-Type: text/plain'];
        }

        try {
            if (!curl_setopt_array($curl, $options)) {
                throw new RuntimeException('Failed to configure cURL.');
            }
            $response = curl_exec($curl);
            if ($response === false) {
                // The URL can contain credentials. Use only the generic cURL error.
                $code = curl_errno($curl);
                throw new RuntimeException('cURL request failed: ' . curl_strerror($code), $code);
            }
            $this->lastHttpStatus = curl_getinfo($curl, CURLINFO_HTTP_CODE);
            return $response;
        } finally {
            curl_close($curl);
        }
    }
}
