<?php

declare(strict_types=1);

use Filo\Export\TextExporter;
use Filo\Export\TraceFile;
use Filo\Tests\Support\SampleTraces;

function exportText(TraceFile $trace): string
{
    $out = fopen('php://memory', 'w+b');
    (new TextExporter())->write($trace, $out);
    rewind($out);

    return (string) stream_get_contents($out);
}

/** @param list<array{i: int, p: int, fn: string, file: string, line: int, s: int, e: int, m: int}> $events */
function textTrace(array $events, int $duration, array $extra = []): TraceFile
{
    return TraceFile::fromArray(['version' => 1, 'duration' => $duration, 'events' => $events] + $extra, 'x.json');
}

test('text sums the trace up: what ran, functions by self time, then the call tree', function (): void {
    $expected = <<<'TXT'
        GET /orders
        20260915-100000-000001-abcd.json: 10.000 ms; 5 traced calls, covering 100.0% of it
        Times are in ms and include filo's own cost, about 0.001 ms per traced call.
        Untraced code (vendor/ unless included, PHP's own functions, fn closures) counts as its caller's self time.
        Paths are relative to /app/.

        Functions by self time
             self      %     total  calls  function
            3.500  35.0%    10.000      1  App\Http\Kernel::handle  Http/Kernel.php:10
            3.500  35.0%     4.000      2  App\Repo::find  Repo.php:20
            2.500  25.0%     2.500      1  App\View::render  View.php:30
            0.500   5.0%     0.500      1  {closure:App\Repo::find():22}  Repo.php:22

        Call tree: calls with the same chain of callers merged, under 1% of the traced time left out
            total      %      self  calls  function
           10.000 100.0%     3.500      1  App\Http\Kernel::handle  Http/Kernel.php:10
            4.000  40.0%     3.500      2    App\Repo::find  Repo.php:20
            0.500   5.0%     0.500      1      {closure:App\Repo::find():22}  Repo.php:22
            2.500  25.0%     2.500      1    App\View::render  View.php:30
        TXT;

    // The exporter writes \n everywhere; a Windows checkout gives this file \r\n.
    expect(exportText(SampleTraces::request(10_000)))->toBe(str_replace("\r\n", "\n", $expected) . "\n");
});

test('the header says how much of the trace the traced calls cover', function (): void {
    // 20 ms request, of which one 5 ms call was traced: the rest is the front controller, vendor/...
    $out = exportText(textTrace([SampleTraces::event(0, -1, 'App\Foo::bar', '/app/Foo.php', 3, 1_000_000, 6_000_000)], 20_000_000));

    expect($out)->toContain("x.json: 20.000 ms; 1 traced calls, covering 25.0% of it\n")
        ->toContain('    5.000  25.0%     5.000      1  App\Foo::bar  Foo.php:3');
});

test('a function that calls itself counts its total time once', function (): void {
    $out = exportText(textTrace([
        SampleTraces::event(0, -1, 'f', '/app/f.php', 1, 0, 10_000_000),
        SampleTraces::event(1, 0, 'f', '/app/f.php', 1, 1_000_000, 9_000_000),
        SampleTraces::event(2, 1, 'f', '/app/f.php', 1, 2_000_000, 8_000_000),
    ], 10_000_000));

    expect($out)->toContain("   10.000 100.0%    10.000      3  f  f.php:1\n")    // flat: self, total once
        ->toContain("   10.000 100.0%     2.000      1  f  f.php:1\n"              // tree: one line per level
            . "    8.000  80.0%     2.000      1    f  f.php:1\n"
            . "    6.000  60.0%     6.000      1      f  f.php:1\n");
});

test('the call tree leaves out calls under 1% of the traced time, the function list keeps them', function (): void {
    $out = exportText(textTrace([
        SampleTraces::event(0, -1, 'r', '/app/r.php', 1, 0, 100_000_000),
        SampleTraces::event(1, 0, 'big', '/app/r.php', 5, 0, 50_000_000),
        SampleTraces::event(2, 1, 'tiny', '/app/r.php', 9, 10_000_000, 10_500_000),  // 0.5%
        SampleTraces::event(3, 0, 'edge', '/app/r.php', 13, 60_000_000, 61_000_000), // exactly 1%
    ], 100_000_000));

    [$functions, $tree] = explode("\nCall tree", $out);
    expect($functions)->toContain('  tiny  r.php:9')
        ->and($tree)->not->toContain('tiny')
        ->and($tree)->toContain("    1.000   1.0%     1.000      1    edge  r.php:13\n");
});

test('calls of one function from the same callers merge into one line, apart from other callers', function (): void {
    $out = exportText(textTrace([
        SampleTraces::event(0, -1, 'a', '/app/x.php', 1, 0, 4_000_000),
        SampleTraces::event(1, 0, 'q', '/app/x.php', 9, 0, 1_000_000),
        SampleTraces::event(2, 0, 'q', '/app/x.php', 9, 2_000_000, 3_000_000),
        SampleTraces::event(3, -1, 'b', '/app/x.php', 5, 5_000_000, 8_000_000),
        SampleTraces::event(4, 3, 'q', '/app/x.php', 9, 6_000_000, 7_000_000),
    ], 8_000_000));

    expect($out)->toContain("    3.000  37.5%     3.000      3  q  x.php:9\n")   // flat: every call of q
        ->toContain("    4.000  50.0%     2.000      1  a  x.php:1\n"
            . "    2.000  25.0%     2.000      2    q  x.php:9\n"
            . "    3.000  37.5%     2.000      1  b  x.php:5\n"
            . "    1.000  12.5%     1.000      1    q  x.php:9\n");
});

test('the function list shows the top 25', function (): void {
    $events = [];
    for ($i = 0; $i < 30; $i++) {
        $events[] = SampleTraces::event($i, -1, "f{$i}", '/app/x.php', $i + 1, $i * 1_000_000, $i * 1_000_000 + ($i + 1) * 10_000);
    }

    [$functions] = explode("\nCall tree", exportText(textTrace($events, 30_000_000)));
    expect($functions)->toContain("Functions by self time (top 25 of 30)\n")
        ->toContain('  f29  ')->toContain('  f5  ')
        ->not->toContain('  f4  ');
});

test('the call tree stops at 100 lines and says how many it left out', function (): void {
    // A chain of 150 calls, each nearly as long as the trace.
    $events = [];
    for ($i = 0; $i < 150; $i++) {
        $events[] = SampleTraces::event($i, $i - 1, "f{$i}", '/app/x.php', 1, $i, 10_000_000 - $i);
    }

    [, $tree] = explode("\nCall tree", exportText(textTrace($events, 10_000_000)));
    expect(substr_count($tree, 'x.php:1'))->toBe(100)
        ->and($tree)->toContain('  f99  ')->not->toContain('  f100  ')
        ->and($tree)->toEndWith("(50 more not shown)\n");
});

test('paths stay absolute when the files share no folder', function (string $a, string $b): void {
    $out = exportText(textTrace([
        SampleTraces::event(0, -1, 'f', $a, 1, 0, 1_000_000),
        SampleTraces::event(1, -1, 'g', $b, 2, 1_000_000, 2_000_000),
    ], 2_000_000));

    expect($out)->not->toContain('Paths are relative')
        ->toContain("  f  {$a}:1\n")->toContain("  g  {$b}:2\n");
})->with([
    'unix'    => ['/app/a.php', '/lib/b.php'],
    'windows' => ['C:\app\a.php', 'C:\lib\b.php'],
    'drives'  => ['C:\app\a.php', 'D:\app\b.php'],
]);

test('a capped trace says so, an empty one says there is nothing to show, names stay on one line', function (): void {
    $capped = exportText(textTrace([SampleTraces::event(0, -1, 'f', "/app/x\n.php", 1, 0, 10)], 10, [
        'capped' => true, 'context' => ['argv' => ["a\nb"]],
    ]));
    $empty  = exportText(textTrace([], 0));

    expect($capped)->toStartWith("a b\n")
        ->toContain("filo stopped recording part-way (capped): the calls after that are missing.\n")
        ->toContain('  f  x .php:1')
        ->and($empty)->toContain("x.json: 0.000 ms; 0 traced calls, covering 0.0% of it\n")
        ->toEndWith("\nNo calls were traced.\n")
        ->not->toContain('Functions by self time');
});

test('text goes to the terminal, not to a file', function (): void {
    expect((new TextExporter())->fileName(SampleTraces::request()))->toBeNull()
        ->and((new TextExporter())->format())->toBe('text');
});
