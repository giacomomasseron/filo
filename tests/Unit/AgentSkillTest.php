<?php

declare(strict_types=1);

use Filo\Export\Exporters;
use Filo\Settings;

// The agent skill (resources/boost/skills/filo/SKILL.md) tells coding agents
// which commands, formats, settings and test APIs to use: these tests keep it
// from naming one filo doesn't have.

function agentSkill(): string
{
    $file = dirname(__DIR__, 2) . '/resources/boost/skills/filo/SKILL.md';
    if (!is_file($file)) {
        throw new RuntimeException("{$file} is missing");
    }

    // A Windows checkout may give it \r\n.
    return str_replace("\r\n", "\n", (string) file_get_contents($file));
}

/** @return array<string, string> the frontmatter's keys and values, in order */
function agentSkillFrontmatter(): array
{
    if (preg_match('/\A---\n(.*?)\n---\n/s', agentSkill(), $m) !== 1) {
        throw new RuntimeException('SKILL.md does not start with --- frontmatter ---');
    }
    $meta = [];
    foreach (explode("\n", $m[1]) as $line) {
        // Plain one-line "key: value" pairs only: no YAML block scalars.
        if (preg_match('/^([a-z-]+): (\S.*)$/', $line, $pair) !== 1) {
            throw new RuntimeException("not a one-line key: value pair: {$line}");
        }
        $meta[$pair[1]] = $pair[2];
    }

    return $meta;
}

test('the skill has the frontmatter Laravel Boost and the Agent Skills format need', function (): void {
    $meta = agentSkillFrontmatter();

    expect(array_keys($meta))->toBe(['name', 'description'])
        ->and($meta['name'])->toBe('filo') // must match its folder's name
        ->and($meta['name'])->toMatch('/^[a-z0-9]+(-[a-z0-9]+)*$/')
        ->and(strlen($meta['description']))->toBeGreaterThan(0)->toBeLessThanOrEqual(1024)
        // A plain YAML scalar: ": " or " #" would break or cut it.
        ->and($meta['description'])->not->toContain(': ')->not->toContain(' #');
});

test('the skill names only commands bin/filo has', function (): void {
    preg_match_all("/case '([a-z-]+)':/", (string) file_get_contents(dirname(__DIR__, 2) . '/bin/filo'), $known);
    preg_match_all('~vendor/bin/filo ([a-z-]+)~', agentSkill(), $used);

    expect($used[1])->not->toBeEmpty()
        ->and(array_values(array_diff(array_unique($used[1]), $known[1])))->toBe([]);
});

test('the skill names only export formats filo has', function (): void {
    preg_match_all('/--format=([a-z]+)/', agentSkill(), $used);

    expect($used[1])->toContain('text')
        ->and(array_values(array_diff(array_unique($used[1]), Exporters::builtIn()->formats())))->toBe([]);
});

test('the skill names only testing API filo has', function (): void {
    $source = '';
    $files  = new RecursiveIteratorIterator(new RecursiveDirectoryIterator(dirname(__DIR__, 2) . '/src/Testing', FilesystemIterator::SKIP_DOTS));
    foreach ($files as $file) {
        $source .= file_get_contents((string) $file);
    }
    preg_match_all('/->(to[A-Z]\w*|assert[A-Z]\w*|atMost|atLeast|times)\(/', agentSkill(), $used);

    $missing = array_filter(
        array_unique($used[1]),
        static fn (string $name): bool => preg_match("/'{$name}'|function {$name}\\(/", $source) !== 1,
    );
    expect($used[1])->toContain('toRunUnder')->toContain('assertCallCount')
        ->and(array_values($missing))->toBe([]);
});

test('the skill lists every setting with its env var and default', function (): void {
    preg_match_all('/^\| `(\w+)` +\| `(FILO_\w+)` +\| `([^`]+)` +\|/m', agentSkill(), $rows, PREG_SET_ORDER);
    $env      = (new ReflectionClassConstant(Settings::class, 'ENV'))->getValue();
    $defaults = (new ReflectionClassConstant(Settings::class, 'DEFAULTS'))->getValue();

    $listed = [];
    foreach ($rows as [, $key, $var, $default]) {
        $listed[$key] = [$var, $default];
    }
    $expected = [];
    foreach ($env as $key => $var) {
        $expected[$key] = [$var, json_encode($defaults[$key], JSON_UNESCAPED_SLASHES)];
    }
    expect($listed)->toBe($expected);
});

test("the website's llms.txt links to files the repository has", function (): void {
    $root = dirname(__DIR__, 2);
    preg_match_all('~\]\((https://[^)]+)\)~', (string) file_get_contents($root . '/docs/llms.txt'), $links);

    $files = [];
    foreach ($links[1] as $url) {
        $files[] = match (1) {
            preg_match('~^https://raw\.githubusercontent\.com/giacomomasseron/filo/main/(.+)$~', $url, $m) => $m[1],
            preg_match('~^https://giacomomasseron\.github\.io/filo/(.+)$~', $url, $m)                       => 'docs/' . $m[1],
            default                                                                                         => $url,
        };
    }

    expect($files)->toContain('resources/boost/skills/filo/SKILL.md')
        ->and(array_values(array_filter($files, static fn (string $file): bool => !is_file($root . '/' . $file))))->toBe([]);
});

test('the package ships the skill: .gitattributes leaves it in the archive', function (): void {
    $lines = file(dirname(__DIR__, 2) . '/.gitattributes', FILE_IGNORE_NEW_LINES | FILE_SKIP_EMPTY_LINES) ?: [];
    $out   = [];
    foreach ($lines as $line) {
        [$pattern] = preg_split('/\s+/', trim($line)) ?: [''];
        if (str_contains($line, 'export-ignore') && str_starts_with('/resources/boost/skills/filo/SKILL.md', rtrim($pattern, '/'))) {
            $out[] = $line;
        }
    }

    expect($out)->toBe([]);
});
