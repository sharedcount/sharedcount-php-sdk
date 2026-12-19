<?php
class CurlHelper
{
    private $timeout = 30;
    private $lastHttpStatus;

    public static function curlGet($url)
    {
        return (new self())->request($url);
    }

    public static function curlPost($url, $data)
    {
        return (new self())->request($url, $data ?? '');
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
        } finally {
            curl_close($curl);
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
}
