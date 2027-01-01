# SharedCount PHP SDK architecture

The SDK runs in the caller's PHP process. It has no server deployment step. The legacy baseline is the May 2020 revision `7dc8822`. The [public API reference](https://www.sharedcount.com/api-docs/reference) shows v1.1 examples. This client uses the v1.0 paths below.

## Modules and request flow

1. [index.php](../index.php) loads [lib/api.php](../lib/api.php), which loads [lib/curl_helper.php](../lib/curl_helper.php). Both includes use `__DIR__`. Composer can also load either global class through its `lib/` classmap.
2. `SharedcountApi` stores the key and builds `https://{subDomain}.sharedcount.com/v1.0` from the configured subdomain (default `api`). Each client owns a `CurlHelper`. Clones have independent timeouts and status.
3. Authenticated calls assemble query fields with `http_build_query` and `PHP_QUERY_RFC3986`. Values are converted to strings as in the original client. No caller input is URL-decoded. Public status bypasses the authenticated query builder.
4. `CurlHelper::request()` creates a new cURL handle. A null body selects GET. Any supplied string, including an empty string, selects POST with `Content-Type: text/plain`. The helper enables response decompression, uses HTTP/1.1, follows up to ten redirects and leaves TLS verification enabled. A request has a 30-second total budget by default and at most ten seconds to connect. There are no automatic retries.
5. The helper records the final HTTP status, closes the handle and decodes the body. The original static GET and POST helpers use a fresh helper per call.

## Endpoints

Paths below include the API version. Query values are encoded separately from the path and body.

| Client method | Request | Query | Notes |
| --- | --- | --- | --- |
| `get($urlToCheck)` | GET `/v1.0` | `apikey`, `url` | One URL, including any query and fragment |
| `quota()` | GET `/v1.0/quota` | `apikey` | Daily allocation |
| `usage()` | GET `/v1.0/usage` | `apikey` | Usage history |
| `getWhiteListedDomains()` | GET `/v1.0/domain_whitelist` | `apikey` | Follows the redirect to `/v1.0/user/domain_whitelist` |
| `status()` | GET `/v1.0/status` | None | Public status |
| `bulkPost($urlArray)` | POST `/v1.0/bulk` | `apikey` | Original URLs joined by LF, with no extra trailing LF |
| `bulkGet($bulkId)` | GET `/v1.0/bulk` | `apikey`, `bulk_id` | One poll of a submitted job |

## Response and failure handling

The status is cleared when each transfer starts. Read `getLastHttpStatus()` before calling another endpoint on the same client.

| Outcome | Return or exception | Last HTTP status |
| --- | --- | --- |
| Valid JSON, including an HTTP error | `json_decode($response, true)`, including valid `null` | Final status |
| Invalid JSON or empty body | `UnexpectedValueException` with the status and JSON diagnostic | Final status |
| `curl_init()` or `curl_setopt_array()` returns `false` | `RuntimeException` | `null` |
| `curl_exec()` returns `false`, including a timeout | `RuntimeException` with the cURL error code | `null` |
| PHP throws during setup or transfer | Reconstructed throwable with its supported built-in class, otherwise `RuntimeException` | `null` |

HTTP errors with JSON remain inspectable because cURL does not fail on HTTP status alone. The SDK checks `curl_exec()` strictly against `false` and uses `json_last_error()` to distinguish a JSON null from a failed decode. For an ordinary transfer failure, the helper uses the generic description from `curl_strerror()`.

If PHP throws, the helper preserves the allowlisted built-in `Exception` classes and built-in errors that inherit the standard `Error` constructor. For example, a null byte in the request URL raises `ValueError` on PHP 8. Custom classes and unsupported constructors fall back to `RuntimeException`. Numeric codes are preserved as integers and other codes become zero.

The helper clears URL arguments and reconstructs the throwable without chaining the original, whose trace may contain the authenticated URL and cURL options. User code such as a POST field's `__toString()` can include request data in its diagnostic. The helper replaces messages containing an HTTP URL with a query, an `apikey=` parameter or the request's encoded or decoded key. Avoid logging full traces because caller arguments can still contain sensitive data.

## Testing

Run `php tests/run.php` with PHP CLI, cURL, JSON, `proc_open` and permission to bind loopback ports. [The runner](../tests/run.php) selects an ephemeral port, starts `php -S` on IPv4 loopback, waits for readiness, then stops the server in a `finally` block. Proxy bypass is set for loopback in the test process.

[Client checks](../tests/client.php) load the SDK from another working directory and use reflection to substitute the local base URL after checking HTTPS defaults. [The router](../tests/router.php) echoes the request, redirects the allowlist route and supplies error and scalar responses. Tests compare both the raw query and parsed values, check the exact bulk text and poll ID, and exercise a refused port and a delayed response. Assertions throw even when PHP assertions are disabled.

Both modes run the [shared fixture cases](../tests/fixtures.php) from the [v1 manifest](../tests/fixtures/v1/manifest.json). The router checks each request before returning the recorded status and body. The client checks the full decoded response or the expected JSON exception.

For environments that block sockets, run `php -n tests/run.php --mock` with a CLI build that loads JSON and omits cURL under `-n`. [The mock](../tests/mock_curl.php) reuses the client checks and router fixtures, verifies total and connection timeout options, and simulates cURL errors. The normal runner always requires the real extension and server.

[CI](../.github/workflows/ci.yml) runs on pushes and pull requests with PHP 7.4 and 8.0 through 8.4. It lints tracked PHP files, validates and installs the Composer package, checks both autoloaded classes and runs the server and mock suites separately.

## Maintenance changes in v1.1.0

- Remove any whole-value pre-encoding workaround for lookup URLs, keys or bulk IDs. Existing percent escapes within a URL are preserved. Bulk request bodies retain their original format.
- Previously unbounded requests now have total and connection timeouts. Use `setTimeout()` with a positive integer number of seconds to override the total. The connection limit also shrinks when the total is below ten seconds.
- Handle transport and JSON exceptions where older code tested for a silent `null`. Keep checking decoded API error payloads. The new status getter is optional.
- Existing class names, constructor, endpoint methods and static helper signatures remain available. Includes now work from any working directory. The example reads a configured key, performs a lookup with `get()` and polls only after receiving a bulk ID.
- Composer now declares PHP >=7.4, cURL and JSON, provides classmap autoloading and defines a test script. The supported test range ends at PHP 8.4.

Before a release, review the compatibility notes, run the CI matrix and confirm registry ownership and the release procedure with the maintainers. The repository has no publishing or release automation.
