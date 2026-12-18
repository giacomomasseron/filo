---
name: filo
description: Profile and debug PHP code with filo (giacomomasseron/filo), the call tracer installed in this project. Use it when a page, an artisan or CLI command, or a test is slow and you need to know where the time goes; to count calls, such as N+1 queries; to write performance tests (toRunUnder, toCall, assertRunsUnder); or to see a function's arguments at runtime with entry breakpoints (filo break, pending, show, continue).
---

# filo

filo records the calls of this project's own PHP code: which function ran,
which function called it, and for how long. It needs no PHP extension: it
instruments each file as PHP includes it, and never changes the source
files. `vendor/` isn't traced unless configured. Run every command below
from the project root.

## Turn tracing on, and off again

- `vendor/bin/filo on` creates `.filo-on` in the project root. From the
  next request on, every HTTP request and CLI run writes a trace. No
  restart needed.
- `vendor/bin/filo off` stops it. **Turn it off when you are done**: traced
  code runs slower, and filo switches opcache off while it traces.
- For one command only, set `FILO_ENABLED=1`:
  `FILO_ENABLED=1 php artisan app:sync`, `FILO_ENABLED=1 vendor/bin/pest`.
- `FILO_ENABLED` in Laravel's `.env` does **not** work: `.env` is read
  after filo starts.
- If no trace appears, `vendor/bin/filo doctor` checks the setup: project
  root, settings, opcache.

Traces land in `.filo/traces/` (the newest 200 are kept), and test traces
in `.filo/traces/tests/`. `.filo/` belongs in `.gitignore`.

## Find where the time goes

1. Turn tracing on and run the slow thing once: request the page
   (`curl -s -o /dev/null http://...`), run the command, or run the test.
2. `vendor/bin/filo export --format=text` prints a summary of the newest
   request trace. For another trace, give its name as it appears under
   `.filo/traces/`:
   `vendor/bin/filo export --format=text tests/Tests_Feature_OrderTest__test_index.json`.
3. Read the summary:
   - The header gives the duration and the share of it the traced calls
     cover. A low share means most of the time went to code filo doesn't
     trace: the framework's boot, `vendor/`, the front controller.
   - **Functions by self time** is time spent in a function's own body.
     That includes untraced code it calls: PHP's own functions, `vendor/`
     (a query run through Eloquent, say) and `fn` arrow functions. A
     repository or service method with high self time is usually waiting
     on the database, an HTTP call or the filesystem.
   - **Call tree** shows where the time goes from the top down. A high
     `calls` count under one caller is a loop; with a query in it, an N+1
     candidate.
   - Each traced call adds about 0.001 ms of filo's own: a function called
     100,000 times carries about 100 ms of it. Compare traced runs with
     traced runs.
4. Change the code, trace it again, and compare the two summaries.

Don't read `.filo/traces/*.json` directly: one request can hold hundreds of
thousands of events. The text summary is made for reading.

To see inside a package, add its folder to `include` in `filo.json` (see
Configuration) and trace again. `vendor/bin/filo serve` starts a local web
viewer with a flame graph, for the user to open at http://127.0.0.1:8090.

## Guard performance in tests

Tests need tracing on: `FILO_ENABLED=1 vendor/bin/pest` (or `.filo-on`).
Without it, the call-counting assertions throw `FiloNotEnabledException`
instead of passing.

Pest:

```php
expect(fn () => $orders->forUser($user))->toRunUnder(50);              // ms
expect(fn () => $orders->forUser($user))->toCall('App\Repo::find')->atMost(1);
expect(fn () => $orders->forUser($user))->toCallOnce('App\Repo::find');
expect(fn () => $orders->forUser($user))->toNotCall('App\Mail\*');    // trailing * = prefix
```

`toCall()` alone asserts nothing: end it with `atMost()`, `atLeast()` or
`times()`.

PHPUnit, with `use Filo\Testing\FiloAssertions;` in the test case:

```php
$this->assertRunsUnder(50, fn () => $orders->forUser($user));
$this->assertCallCount('App\Repo::find', atMost: 1, callable: fn () => $orders->forUser($user));
$this->assertNoCalls('App\Mail\*', fn () => $orders->forUser($user));
```

- Functions are named as `__METHOD__` names them: `App\Repo::find`,
  `my_function`. A closure is named after where it is declared:
  `{closure:App\Repo::find():12}`. `{closure*` matches every closure.
- To count framework calls, include their package folder first:
  `toCall('Illuminate\Database\Connection::select')->atMost(1)` needs
  `vendor/laravel/framework/src/Illuminate/Database` in `include`.
- Leave headroom in time limits: filo's per-call cost counts toward them.
- With `Filo\Testing\PHPUnit\TraceExtension` registered in `phpunit.xml`,
  a failing test writes its trace to `.filo/traces/tests/`: summarize it
  with `vendor/bin/filo export --format=text tests/<name>.json`.

## See a function's arguments at runtime

A breakpoint pauses a traced run at a function's entry and saves its
arguments and `$this` for you to read. Breakpoints are plain files, so they
need no IDE:

1. `vendor/bin/filo break 'App\Services\OrderService::listForUser'`: single
   quotes, one backslash between namespace parts, no leading backslash. Or
   a file and line, `vendor/bin/filo break app/Services/OrderService.php:42`,
   which pauses at the entry of the innermost function containing line 42.
2. With tracing on, start the code path **in the background**, because it
   blocks at the breakpoint: in a POSIX shell, `curl -s -o /dev/null http://... &`
   or `php artisan app:sync &`.
3. `vendor/bin/filo pending` lists paused runs with their ids.
   `vendor/bin/filo show <id>` prints the function, its file and line, and
   its variables as JSON.
4. `vendor/bin/filo continue <id>` releases it (`continue --all` releases
   every paused run).
5. When done, `vendor/bin/filo unbreak 'App\Services\OrderService::listForUser'`.
   `vendor/bin/filo breaks` lists the breakpoints still set.

- Entry only: no stepping, no evaluating expressions.
- A breakpoint pauses once per request. A paused run continues on its own
  after 120 s (`breakTimeout`), so a forgotten breakpoint stalls every
  request that long: always unbreak.
- Only traced code pauses: not `vendor/` unless it is included.
- Arguments marked `#[\SensitiveParameter]` show as `[SensitiveParameter]`.

## Configuration

`filo.json` in the project root sets these; an env var overrides its line:

| `filo.json`    | Env var              | Default        | Meaning                                                      |
|----------------|----------------------|----------------|--------------------------------------------------------------|
| `include`      | `FILO_INCLUDE`       | `[]`           | Paths to trace even though `exclude` matches them             |
| `exclude`      | `FILO_EXCLUDE`       | `["/vendor/"]` | Path substrings not to trace (env var: comma-separated)      |
| `keep`         | `FILO_KEEP`          | `200`          | Request traces to keep, older ones are deleted (0 = all)     |
| `breakTimeout` | `FILO_BREAK_TIMEOUT` | `120`          | Seconds before a paused run continues on its own             |

```json
{ "include": ["vendor/laravel/framework/src/Illuminate/Database"] }
```

`include` paths are relative to the project root or absolute, a folder or
one file. A value filo can't use is ignored, never fatal;
`vendor/bin/filo doctor` shows every setting, where it comes from, and any
problem.

## Limits

- The front controller (`public/index.php`), and anything else loaded
  before `vendor/autoload.php`, isn't traced.
- Arrow functions (`fn`), PHP's own functions and `eval`'d code get no line
  of their own: their time is their caller's self time.
- Long-running workers (Octane, RoadRunner, FrankenPHP): call
  `\Filo\Tracer::cycle()` at the end of each request, or the worker's
  requests end up in one trace.
- Traces and breakpoint snapshots hold file paths and argument values:
  don't commit or share them. `vendor/bin/filo clear` deletes them.

Full documentation: https://github.com/giacomomasseron/filo#readme
