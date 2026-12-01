# Testing

`SinaSaeedi\RuntimeMcp\Testing\RuntimeMcp` lets a team test its own tools, wrapped tools and prompts through the real
server, in a few lines. Every call runs through the real `tools/call` and `prompts/get` handlers and the full guard
pipeline. It skips only the HTTP middleware (the Host check and auth): it sets the principal directly.

**It works only while the app runs its tests** (`app()->runningUnitTests()`, which is `APP_ENV=testing`). Anywhere else
it throws, so it can never open a server, and the service provider registers nothing for it.

## A Pest example

```php
use App\RuntimeMcp\Tools\OrderStatusFromErp;
use Illuminate\Support\Facades\Gate;
use SinaSaeedi\RuntimeMcp\Principal;
use SinaSaeedi\RuntimeMcp\Testing\RuntimeMcp;

beforeEach(function () {
    config(['runtime-mcp.tools' => [OrderStatusFromErp::class]]);
    Gate::define('runtime-mcp.order_status_from_erp', fn (Principal $who) => $who->name === 'sina');
});

it('keeps the tool contract', function () {
    RuntimeMcp::assertToolContract(OrderStatusFromErp::class);
});

it('shows the order state', function () {
    RuntimeMcp::test()
        ->as('sina')
        ->call('order_status_from_erp', ['order' => 'A-1'])
        ->assertStatus('ok')
        ->assertData(fn (array $data) => $data['state'] === 'shipped')
        ->assertMatchesOutputSchema()
        ->assertAudited('allowed');
});

it('is hidden and denied for another key', function () {
    RuntimeMcp::test()->as('dana')->assertNotListed('order_status_from_erp');
    RuntimeMcp::test()->as('dana')->call('order_status_from_erp', ['order' => 'A-1'])->assertDenied('gate_denied');
});
```

## A PHPUnit example

```php
namespace Tests\Feature\RuntimeMcp;

use App\RuntimeMcp\Tools\OrderStatusFromErp;
use Illuminate\Support\Facades\Gate;
use SinaSaeedi\RuntimeMcp\Testing\RuntimeMcp;
use Tests\TestCase;

class OrderStatusFromErpTest extends TestCase
{
    protected function setUp(): void
    {
        parent::setUp();
        config(['runtime-mcp.tools' => [OrderStatusFromErp::class]]);
    }

    public function test_it_shows_the_order_state(): void
    {
        Gate::define('runtime-mcp.order_status_from_erp', fn () => true);

        RuntimeMcp::test()->as('sina')
            ->call('order_status_from_erp', ['order' => 'A-1'])
            ->assertOk()
            ->assertAudited();
    }
}
```

## The API

`RuntimeMcp::test()` starts a chain. Set the principal with `as('<key name>')` (an unlinked key, or a linked one:
`auth.link_users` applies as in production) or `asUser($user)` (a `User`, as a Sanctum token's owner; no token is
made). A chain with no principal gets the real `no_principal` denial. `withProgress()` makes the next calls carry a
`progressToken`, with a clock that keeps every report.

| Method | Passes when |
|---|---|
| `call($tool, $arguments)` | (runs the call; gives a result) |
| `prompt($name, $arguments)` | (runs `prompts/get`; gives a prompt result) |
| `listedTools()` | (the tools whose Gate allows the principal and that are available) |
| `assertListed(...$tools)` / `assertNotListed(...$tools)` | each name is (is not) in `listedTools()` |
| `envelope()` | gives the result's envelope; a call with no envelope (a JSON-RPC error, for example an unknown tool) fails |
| `assertStatus($status)` | `status` is `$status`; the failure message shows the note |
| `assertOk()` | `status` is `ok`, and the result is not an error |
| `assertNote($text)` | `note` contains `$text` |
| `assertData(array)` | `data` is exactly the array (after a JSON round trip): no subset, types count (`1` is not `'1'`) |
| `assertData(Closure)` | the closure, called with `data`, returns exactly `true`. `data` is `null` in an `unavailable` result, so a closure typed `array $data` throws a `TypeError` there |
| `assertTruncated(int\|false)` | `truncated` is that value |
| `assertDenied(?$reason)` | the call's audit entry is denied (with that reason, when given), and the answer is an error |
| `assertFailed(?$class)` | the call was allowed and failed (an exception, or refused input), with that exception class when given |
| `assertMatchesOutputSchema()` | the envelope matches the declared `outputSchema` |
| `assertAudited(?$decision)` | exactly one audit entry for this call (with that decision, when given) |
| `assertProgress($count)` | exactly `$count` progress notifications came before the result (needs `withProgress()`) |
| prompt result `assertSee($text)` | some message text contains `$text` |
| prompt result `assertHidden()` | the prompt was refused as not found, with one denied `prompt_get` audit entry |
| `RuntimeMcp::assertToolContract($class)` | the class keeps the tool contract: a valid name, description, tier and schema (a `RuntimeTool` only) |

**The denial tests.** `assertDenied()` takes the audit reason: `no_principal` (no `as()`), `no_gate` (no Gate for the
tool), `gate_denied`, `unknown_tool` (no such tool), `not_available` (a wrapped tool's own `shouldRegister()` said no).
A `no_gate` test holds only while your app defines no Gate for that tool.

## The test that `make-tool` writes

`php artisan runtime-mcp:make-tool <Name>` also writes `tests/Feature/RuntimeMcp/<Name>Test.php` (`--no-test` skips
it): a Pest file when your app has `tests/Pest.php`, else a PHPUnit class. It:

- registers its own tool in `runtime-mcp.tools`, so it passes before you add the tool to your config;
- checks the tool contract;
- defines its own refusing Gate for its deny case and expects `gate_denied`, so your app's Gate does not break it;
- expects `unavailable` until you write `execute()` (a `TODO` line tells you to change it to `assertOk()` and
  `assertData()`).

Run it with `php artisan test --filter=<Name>Test`.

## Traps

- **Do not use `RefreshDatabase`** in a test that calls a tool: it holds a transaction, so the tool's read-only
  transaction cannot open, and the call fails. Use `DatabaseMigrations` or `DatabaseTruncation`.
- **`Event::fake([YourEvent::class])`, not a bare `Event::fake()`.** The kit reads the audit through the package's
  events; a bare fake swallows them, and `assertAudited()` says so.
- **A kit call writes a real audit entry**, and the rate limits apply.
- **With the catalog on**, `tools/list` shows only `search_tools` and `execute_tools`, so `assertNotListed()` passes
  for every name: a "stays hidden" test proves nothing there.
- The kit's audit entries have `auth_method: testing`, with the test request's IP.
- The package's own security suite lists the package's tools only; your tools are tested with this kit, not added
  there.
