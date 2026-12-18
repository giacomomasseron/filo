# Changelog

All notable changes to filo are documented here. The format follows
[Keep a Changelog](https://keepachangelog.com/en/1.1.0/). From 1.0.0 on,
filo follows [Semantic Versioning](https://semver.org/spec/v2.0.0.html);
the README's "Public API" section says what that covers.

## [Unreleased]

## [1.3.0] - 2026-12-18

### Added

- `filo export --format=text` prints a short summary of a trace, to read
  in the terminal or hand to a coding agent: what ran and how much of it
  filo traced, the functions with the most self time, and the call tree
  with repeated calls merged and the smallest left out.
- A skill for coding agents ships with the package,
  `resources/boost/skills/filo/SKILL.md`: how to trace, read a trace,
  guard performance in tests and use breakpoints. Laravel Boost offers it
  on `boost:install`/`boost:update`; the README's "Using filo with AI
  agents" shows how to give it to other agents. The website serves an
  `llms.txt`.

## [1.2.0] - 2026-09-15

### Added

- `filo export` writes a trace for other tools: cachegrind, which PhpStorm,
  KCachegrind and QCachegrind open, or speedscope, e.g.
  `filo export --format=speedscope`.

## [1.1.0] - 2026-09-15

### Added

- `filo break` and `filo unbreak` take a file and line too, e.g.
  `filo break app/Services/OrderService.php:42`.
- An `include` setting (`FILO_INCLUDE`) traces chosen paths that `exclude`
  would skip, e.g. `"include": ["vendor/acme/billing"]`: their calls show
  up in traces, breakpoints in them pause, and tests can count them.

### Changed

- `exclude` compares paths with `/` separators, and ignores case on Windows.

### Fixed

- Breakpoints on a file and line, which the web viewer lets you add, now
  pause the request: at the entry of the innermost function or closure
  containing that line. They used to never fire.
- The default `exclude` is now `["/vendor/"]`. The old `"vendor"` matched
  any path containing the word, so a project in a folder such as
  `vendor-portal/` wasn't traced at all.

## [1.0.0] - 2026-09-15

The first stable release. From here on, the public API in the README's
"Public API" section follows semantic versioning.

### Upgrading from 0.2

- **Closure names changed on PHP 8.1–8.3.** They used to be `{closure}`
  there; closures are now named the PHP 8.4 way on every version, e.g.
  `{closure:App\Repo::find():12}`. Replace `{closure}` in `toCall()`-style
  patterns and breakpoints with `{closure*`, or with the closure's full name.
- **Long-running runtimes** (Octane, RoadRunner, FrankenPHP workers): call
  `\Filo\Tracer::cycle()` instead of `\Filo\Collector::cycle($dir)`.
- **Restart PHP once** (PHP-FPM, Herd, Valet) if you traced with opcache
  enabled on 0.2: older versions could leave instrumented code in the opcache.
- **Scripts that read `GET /api/traces`**: it now returns summaries, without
  `events`. Fetch `GET /api/traces/{name}` for a trace's events.

### Added

- `Filo\Tracer::cycle()`, the public per-request boundary for long-running
  runtimes. It does nothing while tracing is off.
- A JSON Schema for the trace format, `docs/trace-v1.schema.json`, published
  at <https://giacomomasseron.github.io/filo/trace-v1.schema.json>.
- Breakpoints can target a single closure by its name.
- Support for Pest 4 and 5 and PHPUnit 12 and 13. CI runs every Pest major
  from 2 to 5 on PHP 8.2 to 8.5, on Windows and macOS too, and serves a
  fresh Laravel app over `php -S` with tracing turned on and off.
- `filo.json` in the project root for settings (`exclude`, `keep`,
  `breakTimeout`), so people who turn filo on with `.filo-on` can configure
  it and a team can share one configuration. Env vars still win.
- Trace retention: only the newest 200 request traces are kept (`keep`,
  `FILO_KEEP`; 0 keeps them all). Per-test artifacts are never pruned.
- `filo on`, `filo off`, `filo clear`, `filo doctor` and `filo --version`.
- `examples/bench.php`, which measures what tracing costs, and an "Overhead"
  section in the README with its numbers. CI publishes those numbers, with
  the times of a traced and an untraced Laravel request, on every run's
  summary page.
- A "Public API" section in the README, and `SECURITY.md`.

### Changed

- Hooks are spliced into the original source instead of re-printing the
  file, so while tracing is on, exception lines, `__LINE__` and stack traces
  match your code, test files included.
- Closures are named `{closure:<enclosing scope>:<line>}` on every PHP
  version (breaking on 8.1–8.3, see above).
- The event cap follows `memory_limit`: events get at most a quarter of it,
  and recording stops once the process passes 90% of it. A trace cut short
  is marked `capped: true`.
- `filo breaks` lists disabled and file:line breakpoints too, and
  `filo break` on a disabled breakpoint re-enables it instead of adding a
  duplicate.
- Every class outside `Filo\Testing` is marked `@internal`.
- Trace files are named down to the microsecond, e.g.
  `20260915-101530-123456-ab12.json`.
- PHPStan checks the code at level 8 in CI.
- `GET /api/traces` returns summaries: each trace's top-level fields but
  `events`, plus `events_count` and `name`. The viewer loads a trace's events
  when you open it, so a folder of large traces no longer slows it down or
  runs it out of memory.

### Fixed

- Opcache no longer has to be disabled by hand: filo switches it off for
  traced requests only, so a warm cache can't bypass tracing and
  instrumented code is never cached for untraced requests.
- A runaway loop under a tight `memory_limit` no longer crashes the request
  inside filo.
- `filo break` and `filo unbreak` no longer delete the disabled and
  file:line breakpoints created in the web UI.

### Security

- The viewer refuses requests whose `Host` isn't `127.0.0.1`, `localhost` or
  `[::1]`, which blocks DNS-rebinding attacks from pages open in your browser.
- Arguments marked `#[\SensitiveParameter]` appear in breakpoint snapshots as
  `[SensitiveParameter]` instead of their value.

### Removed

- The IDE's `.idea/` files are no longer in the repository or the Composer
  package.

## [0.2.0] - 2026-09-10

### Added

- A global per-test time limit: a `threshold` parameter on `TraceExtension`,
  enforced by the `EnforcesThreshold` trait. A test can set its own limit
  with `$this->threshold()`.

### Fixed

- The first request or test to touch a file is no longer billed for the
  time filo spends instrumenting it.

## [0.1.0] - 2026-09-08

First release.

- Zero-extension call tracing: a `file://` stream wrapper instruments every
  included file outside `vendor/`, and each request writes a JSON trace to
  `.filo/traces/`. Turn it on with a `.filo-on` file or `FILO_ENABLED=1`.
- Function-entry breakpoints, controlled from the CLI (`filo break`,
  `pending`, `show`, `continue`) or the web viewer, auto-continuing after
  `FILO_BREAK_TIMEOUT` seconds.
- A local web viewer: `filo serve`.
- Testing integration: `Recorder::capture()`, Pest expectations
  (`toRunUnder`, `toCall`, `toCallOnce`, `toNotCall`), the PHPUnit
  `FiloAssertions` trait, and per-test trace artifacts through
  `TraceExtension` and `#[Traced]`.

[Unreleased]: https://github.com/giacomomasseron/filo/compare/v1.3.0...HEAD
[1.3.0]: https://github.com/giacomomasseron/filo/compare/v1.2.0...v1.3.0
[1.2.0]: https://github.com/giacomomasseron/filo/compare/v1.1.0...v1.2.0
[1.1.0]: https://github.com/giacomomasseron/filo/compare/v1.0.0...v1.1.0
[1.0.0]: https://github.com/giacomomasseron/filo/compare/v0.2.0...v1.0.0
[0.2.0]: https://github.com/giacomomasseron/filo/compare/v0.1.0...v0.2.0
[0.1.0]: https://github.com/giacomomasseron/filo/releases/tag/v0.1.0
