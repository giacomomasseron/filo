<?php

declare(strict_types=1);

namespace Filo\Export;

/**
 * A short plain-text summary of a trace, to read in a terminal or hand to a
 * coding agent: what ran, its functions by self time, and the call tree
 * with calls of a function from the same chain of callers merged into one
 * line. It is meant for reading, not parsing: its layout may change.
 *
 * Times are in ms, and percentages are of the whole trace. A function's
 * total time counts a call it makes to itself once. The call tree leaves
 * out what takes under 1% of the time in traced calls, and paths are
 * written relative to the folder all of the trace's files share.
 *
 * @internal
 * @phpstan-type Node array{fn: string, calls: int, total: int, self: int, children: array<string, int>}
 * @phpstan-type Function array{where: string, calls: int, total: int, self: int}
 */
final class TextExporter implements Exporter
{
    /** Functions listed by self time. */
    private const TOP = 25;

    /** The call tree's cutoff: this share of the time in traced calls. */
    private const TREE_SHARE = 0.01;

    /** Lines the call tree stops at. */
    private const TREE_LINES = 100;

    public function format(): string
    {
        return 'text';
    }

    /** None: text goes to stdout unless -o names a file. */
    public function fileName(TraceFile $trace): ?string
    {
        return null;
    }

    public function openWith(): string
    {
        return 'a text editor';
    }

    public function write(TraceFile $trace, $out): void
    {
        $tree   = new CallTree($trace);
        $traced = $tree->rootTime();
        $folder = $this->sharedFolder($trace);

        $head = $this->oneLine($trace->label()) . "\n"
            . sprintf(
                "%s: %s ms; %s traced calls, covering %s of it\n",
                $this->oneLine($trace->name),
                $this->ms($trace->duration),
                number_format(count($trace->events)),
                $this->share($traced, $trace->duration),
            );
        if ($trace->capped) {
            $head .= "filo stopped recording part-way (capped): the calls after that are missing.\n";
        }
        $head .= "Times are in ms and include filo's own cost, about 0.001 ms per traced call.\n"
            . "Untraced code (vendor/ unless included, PHP's own functions, fn closures) counts as its caller's self time.\n";
        if ($folder !== '') {
            $head .= "Paths are relative to {$this->oneLine($folder)}.\n";
        }
        fwrite($out, $head . "\n");

        if ($trace->events === []) {
            fwrite($out, "No calls were traced.\n");

            return;
        }

        [$functions, $nodes] = $this->profile($trace, $tree, $folder);
        $this->writeFunctions($functions, $trace->duration, $out);
        fwrite($out, "\n");
        $this->writeTree($nodes, $functions, $traced * self::TREE_SHARE, $trace->duration, $out);
    }

    /**
     * Walks the calls depth first, in the order they ran, without recursion
     * (a call stack can be deep), and sums them up per function and per
     * chain of callers.
     *
     * @return array{array<string, Function>, array<int, Node>} the functions, in
     *         the order they first ran, and the call tree's nodes, the
     *         first being the top the roots hang off
     */
    private function profile(TraceFile $trace, CallTree $tree, string $folder): array
    {
        $functions = [];
        $nodes     = [['fn' => '', 'calls' => 0, 'total' => 0, 'self' => 0, 'children' => []]];
        $running   = []; // per function: how many of its calls are open
        $stack     = [];
        foreach (array_reverse($tree->roots()) as $id) {
            $stack[] = [$id, 0, false];
        }
        while ($stack !== []) {
            [$id, $parent, $done] = array_pop($stack);
            $call = $tree->call($id);
            $fn   = $call['fn'];
            if ($done) {
                $running[$fn]--;
                continue;
            }
            $duration = $tree->duration($id);
            $self     = $tree->selfTime($id);

            $function = $functions[$fn] ?? ['where' => $this->where($call['file'], $call['line'], $folder), 'calls' => 0, 'total' => 0, 'self' => 0];
            $function['calls']++;
            $function['self'] += $self;
            if (($running[$fn] ?? 0) === 0) {
                $function['total'] += $duration; // a call it makes to itself is inside this one
            }
            $functions[$fn] = $function;
            $running[$fn]   = ($running[$fn] ?? 0) + 1;

            $key = $nodes[$parent]['children'][$fn] ?? null;
            if ($key === null) {
                $key                     = count($nodes);
                $caller                  = $nodes[$parent];
                $caller['children'][$fn] = $key;
                $nodes[$parent]          = $caller;
            }
            $node           = $nodes[$key] ?? ['fn' => $fn, 'calls' => 0, 'total' => 0, 'self' => 0, 'children' => []];
            $node['calls']++;
            $node['total'] += $duration;
            $node['self']  += $self;
            $nodes[$key]    = $node;

            $stack[] = [$id, $parent, true];
            foreach (array_reverse($tree->children($id)) as $child) {
                $stack[] = [$child, $key, false];
            }
        }

        return [$functions, $nodes];
    }

    /**
     * @param array<string, Function> $functions
     * @param resource                $out
     */
    private function writeFunctions(array $functions, int $duration, $out): void
    {
        // Stable: a tie keeps the order they first ran in.
        uasort($functions, static fn (array $a, array $b): int => [$b['self'], $b['total']] <=> [$a['self'], $a['total']]);

        $text = 'Functions by self time' . (count($functions) > self::TOP ? sprintf(' (top %d of %d)', self::TOP, count($functions)) : '') . "\n"
            . $this->columns('self', '%', 'total');
        foreach (array_slice($functions, 0, self::TOP, true) as $fn => $function) {
            $text .= $this->row($function['self'], $duration, $function['total'], $function['calls'], $this->what((string) $fn, $function['where']));
        }
        fwrite($out, $text);
    }

    /**
     * The nodes that take at least $cutoff, depth first, the longest first
     * among a node's children, up to TREE_LINES lines.
     *
     * @param array<int, Node>        $nodes
     * @param array<string, Function> $functions where each function is
     * @param resource                $out
     */
    private function writeTree(array $nodes, array $functions, float $cutoff, int $duration, $out): void
    {
        fwrite($out, "Call tree: calls with the same chain of callers merged, under 1% of the traced time left out\n"
            . $this->columns('total', '%', 'self'));

        $lines = 0;
        $left  = 0;
        $text  = '';
        $stack = [[0, -1]];
        while ($stack !== []) {
            [$id, $depth] = array_pop($stack);
            if ($depth >= 0) {
                if ($lines >= self::TREE_LINES) {
                    $left++;
                } else {
                    $node  = $nodes[$id];
                    $text .= $this->row($node['total'], $duration, $node['self'], $node['calls'], str_repeat('  ', $depth) . $this->what($node['fn'], $functions[$node['fn']]['where']));
                    $lines++;
                }
            }
            $children = array_values(array_filter($nodes[$id]['children'], static fn (int $child): bool => $nodes[$child]['total'] >= $cutoff));
            // Stable: a tie keeps the order they first ran in; reversed onto the stack.
            usort($children, static fn (int $a, int $b): int => $nodes[$b]['total'] <=> $nodes[$a]['total']);
            foreach (array_reverse($children) as $child) {
                $stack[] = [$child, $depth + 1];
            }
        }
        fwrite($out, $text);
        if ($left > 0) {
            fwrite($out, "({$left} more not shown)\n");
        }
    }

    private function columns(string $first, string $share, string $second): string
    {
        return sprintf("%9s %6s %9s %6s  %s\n", $first, $share, $second, 'calls', 'function');
    }

    private function row(int $first, int $duration, int $second, int $calls, string $what): string
    {
        return sprintf("%9s %6s %9s %6d  %s\n", $this->ms($first), $this->share($first, $duration), $this->ms($second), $calls, $what);
    }

    private function what(string $fn, string $where): string
    {
        return $this->oneLine($fn) . ($where === '' ? '' : '  ' . $where);
    }

    private function where(string $file, int $line, string $folder): string
    {
        if ($file === '') {
            return '';
        }
        if ($folder !== '' && str_starts_with($file, $folder)) {
            $file = substr($file, strlen($folder));
        }

        return $this->oneLine($file) . ($line > 0 ? ':' . $line : '');
    }

    /**
     * The folder every file in the trace is in, ending in its separator, or
     * '' when they share none but the filesystem's root.
     */
    private function sharedFolder(TraceFile $trace): string
    {
        $prefix = null;
        foreach ($trace->events as $event) {
            $file = $event['file'];
            if ($file === '' || ($prefix !== null && str_starts_with($file, $prefix))) {
                continue;
            }
            if ($prefix === null) {
                $prefix = $file;
                continue;
            }
            $length = min(strlen($prefix), strlen($file));
            $same   = 0;
            while ($same < $length && $prefix[$same] === $file[$same]) {
                $same++;
            }
            $prefix = substr($prefix, 0, $same);
        }
        if ($prefix === null || preg_match('~^.*[/\\\\]~s', $prefix, $folder) !== 1) {
            return '';
        }

        // "/" or "C:\" says nothing.
        return preg_match('~^([A-Za-z]:)?$~', rtrim($folder[0], '/\\')) === 1 ? '' : $folder[0];
    }

    private function ms(int $ns): string
    {
        return sprintf('%.3f', $ns / 1_000_000);
    }

    private function share(int $part, int $whole): string
    {
        return sprintf('%.1f%%', $whole > 0 ? $part / $whole * 100 : 0);
    }

    private function oneLine(string $text): string
    {
        return str_replace(["\r\n", "\r", "\n"], ' ', $text);
    }
}
