# Host and Origin

The MCP route checks the `Host` header and the `Origin` header of every request, before auth. This stops DNS
rebinding and a malicious web page in a developer's browser. It is the only check of the package that lives in HTTP
middleware, because it is about the whole request, not one tool. No environment turns it off.

A refused request gets HTTP 403, writes one `warning` audit entry (`bad_host` or `bad_origin`) and dispatches
`AuthFailed`. Its credential is never read.

## `allowed_hosts`

```php
'allowed_hosts' => null, // null = the host of config('app.url')
```

- The default (`null`) is the host of `APP_URL`, with no port, so `php artisan serve` on `:8000` still works.
  **`APP_URL` must be the public URL of the server.** An empty or scheme-less `APP_URL` has no host, so every request
  is refused (`doctor` says so).
- A list: each entry is `host` or `host:port`, for example `mcp.example.com` or `mcp.example.com:8443`. An IPv6
  address goes in brackets (`[::1]`). No scheme, no path, no wildcards.
- An entry without a port matches any port.
- A malformed value refuses every request. It never means "any host".

## `allowed_origins`

```php
'allowed_origins' => [], // a request with an Origin header must match one of these
```

- A request **without** an `Origin` header (a CLI agent, a server-side client) is not a browser request, so it
  passes this check.
- A request **with** an `Origin` header must match an entry: `scheme://host[:port]`, for example
  `https://admin.example.com`. The default port of `http` and `https` is dropped, and one trailing slash is dropped.
  No path, no wildcards.
- The default, `[]`, allows no browser at all. Keep it empty unless a browser-based client must connect.
- **Never list `null`.** A sandboxed page sends `Origin: null`; listing it lets any such page in. `doctor` warns.
- A malformed value refuses every browser request.

`laravel/mcp` adds its own `ValidateOrigin` middleware to its web routes from v1.2.0. The package removes it from its
own route, so `allowed_origins` is the only Origin rule for this endpoint.

## Behind a load balancer or a proxy

The Host check reads the host through your app's `TrustProxies` settings. Behind a load balancer, configure them, or
the forwarded host is ignored and every request is refused:

```php
// bootstrap/app.php
->withMiddleware(function (Middleware $middleware) {
    $middleware->trustProxies(at: ['10.0.0.0/8']);
})
```

The audit entry of a refused request shows the checked name in `details.forwarded_host`.

**Trust-all proxies.** With `trustProxies(at: '*')`, Laravel trusts every peer (`0.0.0.0/0`, `::/0`). Laravel Cloud
sets `'*'` by default and keeps `X-Forwarded-Host` (Forge and Vapor hosts remove that header). Then a client, also a
DNS-rebinding page, can set `X-Forwarded-Host` to an allowed name and pass the Host check. The `Origin` check still
holds, because a browser sends `Origin` on every non-GET request, also a same-origin one. So behind trust-all proxies:

- make the proxy overwrite `X-Forwarded-Host`, or list the exact proxy addresses in `trustProxies(at: …)`;
- keep `allowed_origins` empty.

**An empty `X-Forwarded-Host` and `cors.paths`.** With Laravel's default `cors.paths` (`api/*`,
`sanctum/csrf-cookie`), Laravel's global `HandleCors` middleware reads the port before the route runs, and fails on an
empty forwarded host from a trusted proxy (a PHP warning). The app answers 500 and the package writes no audit entry.
Access is still denied. With `cors.paths = []` the request reaches the package, which answers 403 `bad_host` and
audits it.

## Your own network rules: `middleware`

Extra route middleware, for example an IP allow-list or a VPN-only check. The package has no IP or domain options of
its own. Your middleware runs after the Host and Origin check and before auth, so a request it refuses is not
audited by the package.

```php
'middleware' => [App\Http\Middleware\OnlyOfficeNetwork::class],
```

An IP allow-list (it reads the client IP through `TrustProxies`, as the Host check does):

```php
namespace App\Http\Middleware;

use Closure;
use Illuminate\Http\Request;
use Symfony\Component\HttpFoundation\IpUtils;

class OnlyOfficeNetwork
{
    public function handle(Request $request, Closure $next)
    {
        abort_unless(IpUtils::checkIp((string) $request->ip(), ['10.20.0.0/16', '203.0.113.7']), 403);

        return $next($request);
    }
}
```

A VPN-only check, on a header that your VPN gateway sets and that clients cannot set (the gateway must remove the
header from incoming requests):

```php
namespace App\Http\Middleware;

use Closure;
use Illuminate\Http\Request;

class OnlyThroughVpn
{
    public function handle(Request $request, Closure $next)
    {
        abort_unless(hash_equals((string) config('services.vpn.secret'), (string) $request->header('X-Vpn-Gateway')), 403);

        return $next($request);
    }
}
```

Both are your app's code, not the package's. `middleware` must be a list of class names or aliases; any other value
registers no route at all (the endpoint stays off, and `doctor` fails).

## `OPTIONS /mcp`

Laravel's router answers `OPTIONS /mcp` itself, with 200 and `Allow: GET,HEAD,POST,DELETE`, before the route's
middleware: so with no auth, no Host check and no audit entry. It returns no data. With `route:cache` and the
endpoint off, `OPTIONS` still answers 200 while every other method answers 404, so a caller can learn that the path
exists. To hide it, block `OPTIONS` for the MCP path at your web server.
