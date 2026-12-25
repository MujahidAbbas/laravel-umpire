# Umpire for Laravel

[![Latest Version on Packagist](https://img.shields.io/packagist/v/mujahidabbas/laravel-umpire.svg?style=flat-square)](https://packagist.org/packages/mujahidabbas/laravel-umpire)
[![GitHub Tests Action Status](https://img.shields.io/github/actions/workflow/status/MujahidAbbas/laravel-umpire/tests.yml?branch=main&label=tests&style=flat-square)](https://github.com/MujahidAbbas/laravel-umpire/actions?query=workflow%3Atests+branch%3Amain)

Per-tool Gate authorization, tool-call audit events and a safe stale-client purge for
[laravel/mcp](https://github.com/laravel/mcp) servers.

laravel/mcp gives you MCP servers, tools and an OAuth flow on Passport. Umpire adds three things
it leaves to you:

- **Authorization per tool.** Put `#[Authorize('issue-refunds')]` on a tool and users the Gate
  denies no longer see it or call it. A tool that carries the attribute without enforcing it
  stops the server, so it never runs unprotected.
- **An audit trail.** Every tool call dispatches `InvokingTool`, then `ToolInvoked` or
  `ToolFailed`, with the redacted arguments, the user, the OAuth client, the access token and
  the duration. An optional table keeps one row per call.
- **Cleanup of abandoned client registrations.** Every MCP client that connects through dynamic
  client registration creates a Passport client, and failed or abandoned logins leave them
  behind. `mcp:purge-clients` deletes the ones Umpire recorded at registration that have no
  access tokens left and no login in progress, and only lists them until you pass `--force`.

## Requirements

- PHP 8.3 or later
- Laravel 13
- laravel/mcp 1.1 or later
- Laravel Passport, for the registration marker and `mcp:purge-clients`. Authorization and the
  audit work with any guard: Passport, Sanctum or your own.

## Installation

```bash
composer require mujahidabbas/laravel-umpire
```

Publish the migrations and run them:

```bash
php artisan vendor:publish --tag=umpire-migrations
php artisan migrate
```

This creates `mcp_tool_calls`, for the audit table, and `mcp_registered_clients`, on Passport's
database connection, for the registration marker. Run both even if you leave the audit table
off: the marker records every registration by default.

To change a default, publish the config file to `config/umpire.php`:

```bash
php artisan vendor:publish --tag=umpire-config
```

## Authorization per tool

Define the ability with the Gate as usual, then put `#[Authorize]` on the tool and use the
`AuthorizesWithGate` trait:

```php
// app/Providers/AppServiceProvider.php
use App\Models\User;
use Illuminate\Support\Facades\Gate;

public function boot(): void
{
    Gate::define('issue-refunds', fn (User $user): bool => $user->is_supervisor);
}
```

```php
namespace App\Mcp\Tools;

use Illuminate\Contracts\JsonSchema\JsonSchema;
use Laravel\Mcp\Request;
use Laravel\Mcp\Response;
use Laravel\Mcp\Server\Attributes\Description;
use Laravel\Mcp\Server\Tool;
use MujahidAbbas\Umpire\Attributes\Authorize;
use MujahidAbbas\Umpire\Concerns\AuthorizesWithGate;

#[Description('Refund the order behind a ticket. Supervisors only.')]
#[Authorize('issue-refunds')]
class IssueRefundTool extends Tool
{
    use AuthorizesWithGate;

    public function handle(Request $request): Response
    {
        return Response::text('Refund queued for '.$request->string('reference')->value().'.');
    }

    public function schema(JsonSchema $schema): array
    {
        return ['reference' => $schema->string()->required()];
    }
}
```

laravel/mcp asks a tool's `shouldRegister()` before it lists, searches or calls the tool. The
trait's `shouldRegister()` checks every `#[Authorize]` on the tool against the Gate, for the
user of the MCP request. For a user the Gate denies:

- the tool is missing from `tools/list` and from tool search's `search_tools`;
- a direct `tools/call` fails with JSON-RPC error `-32602` (HTTP 400) and the message
  `Tool [issue-refund-tool] not found.`, as if the tool did not exist;
- a call through tool search's `execute_tools` returns an error result with the message
  `Tool [issue-refund-tool] is not available.` laravel/mcp versions after 1.4 say
  `Tool [issue-refund-tool] was not found in the catalog.`, as they do for an unknown tool.

The attribute takes the ability first and then any arguments, which reach the Gate as they do
with the `can` middleware. A class name selects a policy:

```php
#[Authorize('export', Ticket::class)] // TicketPolicy::export($user)
```

- Repeat the attribute to require several abilities. Every one must pass.
- Attributes on parent classes count, so a tool that extends a protected tool stays protected.
- A guest is denied unless the gate or policy method accepts a null user (`?User $user`).

### Resources and prompts

The attribute and the trait protect a resource, a resource template or a prompt the same way:

```php
namespace App\Mcp\Resources;

use Laravel\Mcp\Request;
use Laravel\Mcp\Response;
use Laravel\Mcp\Server\Attributes\Description;
use Laravel\Mcp\Server\Attributes\Uri;
use Laravel\Mcp\Server\Resource;
use MujahidAbbas\Umpire\Attributes\Authorize;
use MujahidAbbas\Umpire\Concerns\AuthorizesWithGate;

#[Description('The refund policy agents follow.')]
#[Uri('helpdesk://policies/refunds')]
#[Authorize('issue-refunds')]
class RefundPolicyResource extends Resource
{
    use AuthorizesWithGate;

    public function handle(Request $request): Response
    {
        return Response::text('Refunds over 30 days need a supervisor.');
    }
}
```

For a user the Gate denies:

- the resource is missing from `resources/list`, a template from `resources/templates/list`, and
  a prompt from `prompts/list`;
- `resources/read` fails with JSON-RPC error `-32602` (HTTP 400) and the message
  `Resource [helpdesk://policies/refunds] not found.`, naming the URI the client asked for (for a
  template, the expanded URI);
- `prompts/get` fails with `-32602` (HTTP 400) and, for a `DraftRefundReplyPrompt`, the message
  `Prompt [draft-refund-reply-prompt] not found.`;
- `completion/complete` for that resource or prompt fails with the same "not found" error.

The tool-call events and the audit table cover tools only: reading a resource or getting a prompt
dispatches no event.

### Skills

laravel/mcp 1.3 added [skills](https://laravel.com/docs/13.x/mcp#skills). The attribute and the trait
protect a skill class too:

```php
namespace App\Mcp\Skills;

use Laravel\Mcp\Server\Skill;
use MujahidAbbas\Umpire\Attributes\Authorize;
use MujahidAbbas\Umpire\Concerns\AuthorizesWithGate;

#[Authorize('issue-refunds')]
class RefundSteps extends Skill
{
    use AuthorizesWithGate;

    public function path(): string
    {
        return 'skills/refund-steps';
    }
}
```

For a user the Gate denies, the skill is missing from `skills/list` and `resources/list`, and
`skills/get` and `resources/read` fail with `-32602` (HTTP 400), for its supporting files too.

A skill registered by its folder (`'skills/refund-steps'`) or built with `Skill::make()` has no
class to put the attribute on, so every user can read it. Write a class to protect one.

### Fail closed

The attribute does nothing without the trait, because laravel/mcp only ever calls
`shouldRegister()`. So on every MCP request Umpire checks the server's tools, resources,
prompts and skills. When one has `#[Authorize]` and its `shouldRegister()` is not the trait's (the trait is
missing, or the class or a subclass defines its own), Umpire throws
`MujahidAbbas\Umpire\Exceptions\AuthorizationNotEnforced`. Every request to that server then
fails with HTTP 500 and the exception is reported, until the class is fixed. With `app.debug`
off the response is JSON-RPC error `-32603`; with it on, laravel/mcp rethrows the exception. laravel/mcp's test helpers throw it too, so a test of anything on the server catches the
mistake.

The same exception covers an `#[Authorize]` the trait would never read. That is one that is not
Umpire's: Laravel's controller attribute `Illuminate\Routing\Attributes\Controllers\Authorize`,
or `#[Authorize]` without its `use MujahidAbbas\Umpire\Attributes\Authorize;` line, which PHP
resolves to a class in the tool's own namespace. It is also one on a method such as `handle()`,
or on a trait the class uses, since PHP gives a class neither. PHP checks none of these until
something instantiates the attribute, and a tool call never does.

If you want your own `shouldRegister()` logic, leave `#[Authorize]` off that class and call the
Gate yourself.

## Tool-call events

Every call to a tool on your servers dispatches `InvokingTool` before `handle()` runs, then
`ToolInvoked` when it returns or `ToolFailed` when it throws. All three live in
`MujahidAbbas\Umpire\Events`.

| Property     | Type               | Events                   | Holds                                                                     |
|--------------|--------------------|--------------------------|---------------------------------------------------------------------------|
| `id`         | `string`           | all                      | A ULID shared by the events of one call                                   |
| `tool`       | `string`           | all                      | The tool's name                                                           |
| `arguments`  | `array`            | all                      | The tool arguments, redacted (see [Redaction](#redaction))                |
| `user`       | `?Authenticatable` | all                      | The user of the MCP request                                               |
| `clientId`   | `?string`          | all                      | Passport: the OAuth client id. Sanctum: the personal access token id      |
| `tokenId`    | `?string`          | all                      | Passport: the access token id. Sanctum: the personal access token id      |
| `durationMs` | `float`            | `ToolInvoked`, `ToolFailed` | Milliseconds from the start of `handle()` until the call settled       |
| `isError`    | `bool`             | `ToolInvoked`            | Whether the tool returned an error response                               |
| `exception`  | `Throwable`        | `ToolFailed`             | What `handle()` threw, or `ToolStreamAbandoned`                           |

```php
use Illuminate\Support\Facades\Event;
use Illuminate\Support\Facades\Log;
use MujahidAbbas\Umpire\Events\ToolFailed;

Event::listen(function (ToolFailed $event): void {
    Log::warning('MCP tool failed', [
        'call' => $event->id,
        'tool' => $event->tool,
        'client' => $event->clientId,
        'exception' => $event->exception::class,
    ]);
});
```

- Direct `tools/call` requests and calls through tool search's `execute_tools` are both
  covered. `search_tools` and `execute_tools` themselves are not reported, only the tools they
  run.
- An exception from `handle()`, a validation exception included, is a `ToolFailed`. Umpire
  rethrows it, so laravel/mcp handles it exactly as it would without Umpire.
- Do not queue a listener on `ToolFailed` (a listener class that implements `ShouldQueue`). The
  event carries the exception, and with `zend.exception_ignore_args` off, which is PHP's
  default, its stack trace holds closures that Laravel cannot serialize. The job is never
  queued, and "Serialization of 'Closure' is not allowed" is reported in place of the tool's own
  exception. Listen synchronously and dispatch your own job with the values it needs, such as
  `$event->exception::class`. A queued `ToolInvoked` listener works.
- A streamed tool, one whose `handle()` returns a generator, settles when the stream ends. If
  the client goes away first, `ToolFailed` carries
  `MujahidAbbas\Umpire\Exceptions\ToolStreamAbandoned`, which is never thrown or reported.
- laravel/mcp's server has no MCP session id, so the access token id is the closest thing to
  one.

## Audit table

Turn the table on in `config/umpire.php`:

```php
'audit' => [
    'enabled' => true,
    'table' => 'mcp_tool_calls',
    'retention_days' => 90,
],
```

Each call then writes one row when it settles: the call's ULID as `id`, `tool`, the redacted
`arguments`, `user_type`, `user_id`, `client_id`, `token_id`, `tenant_id`, `is_error`,
`exception`, `duration_ms` and `created_at`. `exception` holds the class name only, never the
message, because a message cannot be redacted. A failed insert is reported and never changes
the tool's result.

Rows are `MujahidAbbas\Umpire\Models\ToolCall` models:

```php
use MujahidAbbas\Umpire\Models\ToolCall;

$refunds = ToolCall::query()
    ->where('tool', 'issue-refund-tool')
    ->where('created_at', '>=', now()->subDay())
    ->get();
```

### Redaction

The values of the keys in `umpire.redact` become `[redacted]` before any event is dispatched,
so listeners and the audit table never see them. The default list covers passwords, secrets,
tokens, API keys and `authorization`. A tool adds its own keys with `#[Redact]`:

```php
use MujahidAbbas\Umpire\Attributes\Redact;

#[Redact('security_answer')]
class VerifyCustomerTool extends Tool
{
    // ...
}
```

Keys match at any depth and ignore case. `#[Redact]` on a parent class applies to its
subclasses.

### Retention

`model:prune` only looks in `app/Models`, so name the model when you schedule it:

```php
// routes/console.php
use Illuminate\Support\Facades\Schedule;
use MujahidAbbas\Umpire\Models\ToolCall;

Schedule::command('model:prune', ['--model' => [ToolCall::class]])->daily();
```

`--model` limits pruning to the classes you list, so if you already schedule `model:prune` for
your own models, add them to the same array. Rows older than `retention_days` are deleted; set
it to `null` to keep every row. It takes an integer of zero or more, or a string of digits, so it
can come from `env()`; `0` deletes every row already written. With any other value, a negative
number such as `-1` included, `model:prune` fails and deletes nothing.

### Tenant

To store a tenant id with each row, register a resolver in a service provider's `boot()`. It
receives the `ToolInvoked` or `ToolFailed` event and returns an id or `null`:

```php
use MujahidAbbas\Umpire\Events\ToolFailed;
use MujahidAbbas\Umpire\Events\ToolInvoked;
use MujahidAbbas\Umpire\Umpire;

Umpire::resolveTenantUsing(fn (ToolInvoked|ToolFailed $event) => $event->user?->team_id);
```

## Registration marker and `mcp:purge-clients`

`Mcp::oauthRoutes()` registers laravel/mcp's dynamic client registration endpoint,
`POST /oauth/register`. laravel/mcp registers it without authentication, and every successful
call creates a Passport client. A client that abandons the login, or retries after a failure,
leaves its registration behind, and nothing in Passport's `oauth_clients` row tells it apart
from a public client you created with `passport:client --public`.

So Umpire records the id of every client created through that route (each `201` response from
the `mcp.oauth.register` route) in `mcp_registered_clients`. It records by default; set
`umpire.clients.record` to `false` to stop. A failed insert is reported and never breaks the
registration.

laravel/mcp versions after 1.4, with Passport 13.13 or later, store no client at registration
unless you set `mcp.stateless_clients` to `false`. Passport stores the client when a user approves
it. Umpire records the id that client will get, so the purge finds it once it exists. Approved
clients still pile up: each new registration that a user approves adds one, and it stays after its
tokens are gone. Clients that ask for a secret are stored at registration, as before.

Umpire's record is one small row for each registration, approved or not. Once a registration can
no longer be approved (30 days, or `Passport::statelessClientsExpireIn()`), `--force` also
deletes its row if no client exists for it, and prints how many it deleted.

List what a purge would delete:

```bash
php artisan mcp:purge-clients --unused
```

```
+--------------------------------------+-----------------+---------------------+
| Client ID                            | Name            | Registered at       |
+--------------------------------------+-----------------+---------------------+
| 01a178a7-3297-702f-afd1-6d7af2fc1f8c | Stale assistant | 2026-10-24 14:39:45 |
| 01a178a7-55ab-72d3-b6b6-65838a3b8e45 | Stale assistant | 2026-10-24 14:39:54 |
+--------------------------------------+-----------------+---------------------+
2 clients would be deleted. Run with --force to delete them.
```

Anyone can register a client under any name, so the Name column prints it as plain text:
control characters are removed and console tags such as `<fg=red>` are shown as typed.

Then delete them:

```bash
php artisan mcp:purge-clients --unused --force
```

| Option         | Meaning                                                                                       |
|----------------|-----------------------------------------------------------------------------------------------|
| `--unused`     | Required. Selects recorded clients with no access tokens left and no login in progress. A revoked token keeps its client off the list until `passport:purge` removes it. |
| `--older-than` | Only clients registered longer ago than this. Digits followed by `m`, `h` or `d`, at least `1h`. Default `24h`. |
| `--dry-run`    | List without deleting. This is already the default; it cannot be combined with `--force`.    |
| `--force`      | Delete the listed clients. In production it asks first, but only in a terminal.               |

A login is in progress while the client holds an authorization code that is neither revoked nor
expired: the user has approved the client, and it has not yet exchanged the code for a token.
Passport's codes expire after ten minutes, so such a client is skipped now and listed by a later
run if the login was abandoned.

Each client is deleted in its own transaction, together with its authorization codes and its
marker. If a user can still approve that registration again, the marker stays until it
expires, so a client that comes back is still recorded. The delete checks for tokens and for a
login in progress again, so a client that receives a token or starts a login after the listing
is kept. The purge never touches a client Umpire did not record: clients made with
`passport:client`, Passport's personal access client, and anything registered before you
installed Umpire. It refuses to run unless Passport's clients, tokens and authorization codes
and the marker table share one database connection.

"No access tokens left" is not the same as "never logged in". `passport:purge` deletes revoked
tokens and tokens that expired more than a week ago, so a client whose tokens it removed is
listed too. Deleting it costs its user one more login, which a revoked token forces anyway:
Claude Code then registers a new client on its own (seen with 2.1.312). On Passport before 13.10, `passport:purge`
also deletes an expired access token whose refresh token is still valid. If your access tokens
expire sooner than your refresh tokens, upgrade Passport before you schedule the purge, or it can
delete a client that could still refresh.

In production, `--force` asks `Delete N clients from production? This cannot be undone.` when
it runs in a terminal. With `-n`, or without a terminal, as under the scheduler, it deletes
without asking. So the scheduled line is:

```php
// routes/console.php
use Illuminate\Support\Facades\Schedule;

Schedule::command('mcp:purge-clients --unused --force')
    ->daily()
    ->appendOutputTo(storage_path('logs/mcp-purge-clients.log'));
```

Without `appendOutputTo()` (or `sendOutputTo()`), the scheduler sends the command's output to
`/dev/null`, and the list of deleted clients is lost.

## Limitations

- **Where Umpire looks for tools, resources, prompts and skills.** Umpire finds them in the
  server's `$tools`, `$resources`, `$prompts` and `$skills` properties, including those added in `boot()`. It does
  not see any supplied by an overridden `createContext()`, or calls handled by a custom
  `tools/call` method that does not extend laravel/mcp's `CallTool`. Both the audit and the
  `#[Authorize]` check share this limit.
- **Servers built outside the container.** Umpire attaches to a server when Laravel's container
  resolves it, which is how `Mcp::web()` and `Mcp::local()` build one. A server you construct
  yourself with `new` gets neither the fail-closed check nor the tool-call events and audit
  rows.
- **Local servers have no user.** A server registered with `Mcp::local()` runs over stdio with
  no authenticated user unless your app sets one. Every tool, resource, prompt and skill with
  `#[Authorize]` is hidden there, unless its gate or policy accepts a guest (a nullable user).
- **Your own binding on `handle()`.** Umpire audits a tool through a container method binding
  on its `handle()`. If a tool already has one when Umpire binds, Umpire refuses every tool call
  on that server with `ToolCannotBeAudited` (HTTP 500, reported) rather than run it unaudited. A binding your app makes after Umpire's replaces it silently,
  and that tool goes unaudited. This is not supported.
- **A template can answer for a hidden resource.** laravel/mcp looks for a static resource first
  and then tries the templates. When `#[Authorize]` hides a resource whose URI also matches a
  template the user may read, `resources/read` returns the template's response instead of "not
  found". Give a protected resource a URI that no template matches.
- **Refused calls are never audited.** A call `#[Authorize]` refuses never reaches `handle()`,
  so it dispatches no events and writes no row.
- **Two refusal shapes.** A refused direct call is JSON-RPC `-32602` "not found"; inside
  `execute_tools` it is an error result. Clients and tests see different shapes.
- **Recording is on by default.** An app that never migrates `mcp_registered_clients` gets a
  reported `QueryException` on every registration (the registration itself still succeeds).
  Migrate, or set `umpire.clients.record` to `false`.
- **Integer Passport client ids on PostgreSQL.** `mcp_registered_clients.client_id` is a `uuid`
  column, like Passport 13's client ids. An app that keeps integer ids
  (`Passport::$clientUuids = false`) on PostgreSQL gets a reported `QueryException` on every
  registration and records no client, and `mcp:purge-clients` fails with
  `operator does not exist: bigint = uuid`. Nothing is deleted. Set `umpire.clients.record` to
  `false` there and do not schedule the purge. On MySQL and SQLite integer ids work.
- **MySQL reorders argument keys.** MySQL's `json` column does not keep the order of an
  object's keys, so `arguments` can come back in a different order than the tool received.
- **Published migrations are copies.** An app that published the migrations keeps its copies
  when a later release changes them, until it publishes again with `--force`.

## Notes from laravel/mcp and Claude Code

These come from laravel/mcp and from Claude Code, not from Umpire, but you will meet them while
setting up OAuth for an MCP server:

- laravel/mcp's consent screen (`resources/views/mcp/authorize.blade.php`, published with
  `php artisan vendor:publish --tag=mcp-views`) calls `@vite(['resources/css/app.css'])`. An
  app without built assets gets a 500 on the consent screen. Build the assets, or remove that
  line from the published view.
- Claude Code refuses OAuth token requests over plain `http` except on `localhost`. To test
  locally, serve the app on `localhost` (`php artisan serve`) or over https (`herd secure`).

## Support

Report bugs in [Issues](https://github.com/MujahidAbbas/laravel-umpire/issues), and take
questions and ideas to [GitHub Discussions](https://github.com/MujahidAbbas/laravel-umpire/discussions).
Read [CONTRIBUTING](.github/CONTRIBUTING.md) before opening a pull request, and report
vulnerabilities as described in [SECURITY](.github/SECURITY.md).

## Changelog

See [CHANGELOG](CHANGELOG.md).

## License

The MIT License (MIT). See [LICENSE](LICENSE.md).
