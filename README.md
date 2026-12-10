# SharedCount PHP SDK

**Legacy client, unarchived on GitHub.** The default branch ends at `7dc8822` (May 2020). This library runs in customer PHP processes and has no documented SharedCount server role. Present registry publication and the supported PHP version range are unverified.

[index.php](index.php) includes [lib/api.php](lib/api.php), which defines `SharedcountApi`. [lib/curl_helper.php](lib/curl_helper.php) performs cURL GET/POST and decodes JSON to associative arrays. Methods cover lookup, usage, quota, domain allowlist, status, and newline-delimited bulk requests on `https://api.sharedcount.com/v1.0` by default. The implementation depends on PHP cURL and the [SharedCount API](https://github.com/sharedcount/sharedcount-hetzner).

## Local validation and release

```sh
php -l lib/api.php
php -l lib/curl_helper.php
php -r 'require "index.php"; echo class_exists("SharedcountApi") ? "loaded\n" : "missing\n";'
```

Use the repository root as working directory because the entry point uses a relative include. [composer.json](composer.json) is a package manifest with no autoload rules. [examples/index.php](examples/index.php) shows direct inclusion. No separate build, automated test suite or publication workflow is tracked. Registry ownership and a current release method need verification.

Supply the key as a constructor argument from the caller's protected settings. The cURL helpers have no transfer timeout and return decoded output without exposing the HTTP status. Encode lookup URLs before passing them because the library concatenates them into the query. Keep query credentials out of logs.
