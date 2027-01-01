# SharedCount PHP SDK

This client calls the SharedCount v1.0 API from your PHP application. It supports PHP 7.4 through 8.4 with the cURL and JSON extensions. The default base URL is `https://api.sharedcount.com/v1.0`.

## Installation

To install the [v1.1.0 release](https://github.com/sharedcount/sharedcount-php-sdk/tree/v1.1.0) from Packagist, run `composer require sharedcount/sharedcount-sdk:1.1.0` in your application and load `vendor/autoload.php`.

For a checkout, load `index.php` by its path. For example, in a script next to the SDK directory use the following line.

```php
require_once __DIR__ . '/sharedcount-php-sdk/index.php';
```

To use this checkout through Composer, run these commands in an application with the SDK in a sibling directory.

```sh
composer config repositories.sharedcount path ../sharedcount-php-sdk
composer require "sharedcount/sharedcount-sdk:@dev"
```

Then load the application's `vendor/autoload.php`. Composer autoloads the global classes `SharedcountApi` and `CurlHelper`.

## Lookup

SharedCount serves Facebook and Pinterest. The SDK returns all response fields unchanged, including unknown or historical fields. Run `php examples/offline.php` from this checkout to see how to distinguish zero counts from unavailable data using local fixtures. The example uses cURL's `file://` support and requires no API key.

This example assumes Composer installation. With a direct checkout, use the include above in place of the Composer autoloader. Supply the key from your application's protected settings. The example reads it from `SHAREDCOUNT_API_KEY`.

```php
<?php
require_once __DIR__ . '/vendor/autoload.php';

$key = getenv('SHAREDCOUNT_API_KEY');
if ($key === false || $key === '') {
    throw new RuntimeException('Missing SharedCount API key.');
}

$client = new SharedcountApi($key);
$client->setTimeout(15); // Optional, in seconds.

try {
    $counts = $client->get('https://example.com/a+b?x=1&name=café%20shop#reviews');
    $status = $client->getLastHttpStatus();
    if ($status >= 400) {
        // $counts contains the decoded API error payload.
        echo "Lookup failed with HTTP $status.\n";
    } else {
        echo "Lookup completed.\n";
    }
} catch (UnexpectedValueException $e) {
    echo "SharedCount returned invalid JSON.\n";
} catch (RuntimeException $e) {
    echo "The request could not be completed.\n";
}
```

Pass the URL exactly as you want SharedCount to receive it. The SDK encodes each query value once using RFC 3986. For example, a literal `+` survives as `+`, spaces survive as spaces, and an existing `%20` in a URL remains the three characters `%20`. **Remove any workaround that encodes the entire URL before calling `get()`.** The SDK never decodes caller input. Keys and bulk IDs follow the same rules.

## Bulk requests and account information

Reuse the client above and the same exception handling. Submit an array of URLs, keep the returned ID and poll with that ID.

```php
$submission = $client->bulkPost([
    'https://example.com/first?x=1&y=2',
    'https://example.com/second#comments',
]);
$bulkId = $submission['bulk_id'] ?? null;
if ($client->getLastHttpStatus() < 400 && is_string($bulkId) && $bulkId !== '') {
    $result = $client->bulkGet($bulkId);
    $pollStatus = $client->getLastHttpStatus();
}
```

Bulk POST sends the URLs unchanged as `text/plain`, separated by a single newline. Supply one URL per element. A partial submission can return both a `bulk_id` for accepted URLs and `error['Failed urls']` for rejected ones. If no URLs are accepted, there is no job to poll. Each poll is one request. If a job is pending, poll again later.

Use `quota()` for the current allocation, `usage()` for usage history, `getWhiteListedDomains()` for the domain allowlist and `status()` for public service status. The allowlist request follows the API redirect. Only `status()` omits the API key. Keep query strings, request URLs and exception traces out of logs.

[examples/index.php](examples/index.php) demonstrates all endpoints. Running it with a configured key makes real API requests and can consume quota.

## Configuration and compatibility

- The constructor remains `new SharedcountApi($apiToken, $subDomain = 'api')`. Use `setApiToken()` or `setSubDomain()` to change either setting. Supply a trusted SharedCount subdomain, such as `api`.
- Requests now have a 30-second total timeout, including redirects. The connection timeout is the smaller of 10 seconds and the total. `setTimeout($seconds)` accepts a positive integer. Invalid values throw `InvalidArgumentException`.
- Valid JSON still returns `json_decode($body, true)` on every HTTP status, including 4xx and 5xx. Objects become associative arrays. JSON scalars and `null` keep their decoded values.
- `getLastHttpStatus()` reports the final status on this client, including on invalid JSON. It returns `null` before the first request and after a transfer failure.
- Transfer failures, including timeouts, now throw `RuntimeException` with the cURL error number as the exception code. Invalid or empty JSON now throws `UnexpectedValueException` instead of silently returning `null`. Catch it first if you need to distinguish it from other runtime exceptions.
- The legacy static methods `CurlHelper::curlGet($url)` and `CurlHelper::curlPost($url, $data)` keep their signatures and use the same defaults and response handling.

## Development

Run the suite from the SDK root with the PHP CLI. It starts a temporary PHP server on `127.0.0.1` using `proc_open`. It requires local socket access and no Composer dependencies or real credentials.

```sh
php tests/run.php
git ls-files -z '*.php' | xargs -0 -n 1 php -l
```

If loopback sockets are unavailable, `php -n tests/run.php --mock` runs the client assertions with simulated cURL and the same response fixtures. This mode needs JSON enabled and cURL disabled under `php -n`. It checks cURL options but cannot verify real transfers or elapsed time.

With Composer installed, run `composer validate --strict`, `composer install` and `composer test`. See [architecture and release notes](docs/architecture.md) for endpoint details, migration guidance and maintainer checks.
