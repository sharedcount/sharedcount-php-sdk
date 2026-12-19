<?php
require_once __DIR__ . '/curl_helper.php';

class SharedcountApi
{
    private $apiToken;
    private $url;
    private $http;

    const DOMAIN = 'sharedcount.com';

    public function __construct($apiToken, $subDomain = 'api')
    {
        $this->http = new CurlHelper();
        $this->setApiToken($apiToken);
        $this->setSubDomain($subDomain);
    }

    public function __clone()
    {
        $this->http = clone $this->http;
    }

    public function setApiToken($apiToken)
    {
        $this->apiToken = $apiToken;
    }

    public function setSubDomain($subDomain)
    {
        $this->url = "https://" . $subDomain . "." . self::DOMAIN . "/v1.0";
    }

    public function setTimeout($seconds)
    {
        $this->http->setTimeout($seconds);
    }

    public function getLastHttpStatus()
    {
        return $this->http->getLastHttpStatus();
    }

    public function get($urlToCheck)
    {
        return $this->request('', ['url' => (string) $urlToCheck]);
    }

    public function quota()
    {
        return $this->request('/quota');
    }

    public function usage()
    {
        return $this->request('/usage');
    }

    public function getWhiteListedDomains()
    {
        return $this->request('/domain_whitelist');
    }

    public function status()
    {
        return $this->http->request($this->url . '/status');
    }

    public function bulkPost($urlArray)
    {
        return $this->request('/bulk', [], implode("\n", $urlArray));
    }

    public function bulkGet($bulkId)
    {
        return $this->request('/bulk', ['bulk_id' => (string) $bulkId]);
    }

    private function request($path, array $params = [], $body = null)
    {
        $query = http_build_query(['apikey' => (string) $this->apiToken] + $params, '', '&', PHP_QUERY_RFC3986);
        return $this->http->request($this->url . $path . '?' . $query, $body);
    }
}
