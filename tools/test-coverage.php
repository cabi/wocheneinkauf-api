#!/usr/bin/env php
<?php

declare(strict_types=1);

/*
 * Maps the pytest functions of the Python source (wocheneinkauf-api-docker)
 * to the Pest cases that port them.
 *
 * Usage: php tools/test-coverage.php [--write <file>] [<source-dir>]
 *
 * A Pest case ports a pytest function when the title of the case starts with
 * the function name inside the describe block of the function's file, for
 * example it('test_healthz ...') in describe('test_api.py').
 *
 * <source-dir> is the Python checkout or its tests/ folder. The default
 * ../wocheneinkauf-api-docker is a sibling of this project that ddev does
 * not mount: inside the container, pass an absolute path, or a copy of the
 * tests/ folder inside var/ (the coverage target of the Makefile does that).
 *
 * Exit codes: 0 when every function is ported or listed as not applicable,
 * 1 when a function is MISSING, 2 when the source directory or an argument
 * is missing.
 */

/**
 * Finds the it('...') calls of a Pest file and the describe block of each one.
 *
 * @phpstan-type PestCase array{file: string, line: int, title: string, name: string|null, block: string|null}
 */
final class PestScanner
{
    /** Tokens that carry no meaning for the call structure. */
    private const SKIPPED_TOKENS = [
        T_WHITESPACE => true,
        T_COMMENT => true,
        T_DOC_COMMENT => true,
    ];

    /** Tokens in front of a name that make the name a method, a constant or a definition instead of a call. */
    private const MEMBER_TOKENS = [
        T_OBJECT_OPERATOR => true,
        T_NULLSAFE_OBJECT_OPERATOR => true,
        T_DOUBLE_COLON => true,
        T_FUNCTION => true,
        T_CONST => true,
        T_AS => true,
        T_NAMESPACE => true,
    ];

    /** The Pest functions that open a block or a case. */
    private const CALLS = [
        'describe' => true,
        'it' => true,
    ];

    /** @var list<array{string|null, int}> the name of each open describe block and the depth its closure opened at */
    private array $blocks = [];

    /** @var list<PestCase> */
    private array $cases = [];

    private int $depth = 0;

    /** The name of the describe() call whose closure brace comes next. */
    private ?string $pendingBlock = null;

    /** @var array{int, string, int}|null the last token that matters for the call structure */
    private array|null $previous = null;

    /**
     * @param list<array{int, string, int}|string> $tokens token_get_all() of the file
     * @param string                              $file   path of the file, relative to the project root
     */
    public function __construct(
        private readonly array $tokens,
        private readonly string $file,
    ) {
    }

    /**
     * @return list<PestCase> the it('...') calls, in file order
     */
    public function cases(): array
    {
        foreach ($this->tokens as $index => $token) {
            if (is_array($token)) {
                $this->word($token, $index);

                continue;
            }
            if ($token === '{') {
                $this->openBrace();

                continue;
            }
            if ($token === '}') {
                $this->closeBrace();
            }
        }

        return $this->cases;
    }

    /**
     * @param array{int, string, int} $token
     */
    private function word(array $token, int $index): void
    {
        [$id, $text, $line] = $token;
        if ($id === T_CURLY_OPEN || $id === T_DOLLAR_OPEN_CURLY_BRACES) {
            // The closing "}" of a string interpolation is a plain token, which closeBrace() counts.
            $this->depth++;

            return;
        }
        if (isset(self::SKIPPED_TOKENS[$id])) {
            return;
        }
        $this->call($id, $text, $line, $index);
        $this->previous = $token;
    }

    private function call(int $id, string $text, int $line, int $index): void
    {
        if ($id !== T_STRING || !isset(self::CALLS[$text])) {
            return;
        }
        if ($this->followsMemberPrefix()) {
            return;
        }
        $title = self::stringArgument($this->tokens, $index);
        if ($text === 'describe') {
            // The block opens at the next brace, the one of the closure.
            $this->pendingBlock = $title ?? '(dynamic)';

            return;
        }
        if ($title !== null) {
            $this->cases[] = [
                'file' => $this->file,
                'line' => $line,
                'title' => $title,
                'name' => self::testName($title),
                'block' => $this->currentBlock(),
            ];
        }
    }

    /** Whether the last token makes the name that follows a member access instead of a call. */
    private function followsMemberPrefix(): bool
    {
        $previous = $this->previous;

        return is_array($previous) && isset(self::MEMBER_TOKENS[$previous[0]]);
    }

    private function openBrace(): void
    {
        if ($this->pendingBlock !== null) {
            $this->blocks[] = [$this->pendingBlock, $this->depth];
            $this->pendingBlock = null;
        }
        $this->depth++;
    }

    private function closeBrace(): void
    {
        $this->depth--;
        $top = array_key_last($this->blocks);
        // The brace closes the block when the depth is back at the one the block opened at.
        if ($top === null || $this->blocks[$top][1] !== $this->depth) {
            return;
        }
        array_pop($this->blocks);
    }

    private function currentBlock(): ?string
    {
        $top = array_key_last($this->blocks);

        return $top === null ? null : $this->blocks[$top][0];
    }

    /**
     * The first argument of the call that starts at the given token, when it is a string literal.
     *
     * @param list<array{int, string, int}|string> $tokens
     */
    private static function stringArgument(array $tokens, int $index): ?string
    {
        $seenParen = false;
        $count = count($tokens);
        for ($position = $index + 1; $position < $count; $position++) {
            $token = $tokens[$position];
            if (is_array($token)) {
                if (isset(self::SKIPPED_TOKENS[$token[0]])) {
                    continue;
                }

                return $seenParen && $token[0] === T_CONSTANT_ENCAPSED_STRING ? self::unquote($token[1]) : null;
            }
            if ($token !== '(') {
                return null;
            }
            $seenParen = true;
        }

        return null;
    }

    private static function unquote(string $literal): string
    {
        $body = substr($literal, 1, -1);
        if ($literal[0] === "'") {
            return str_replace(['\\\\', "\\'"], ['\\', "'"], $body);
        }

        return stripcslashes($body);
    }

    /** The pytest function name at the start of a Pest case title, when there is one. */
    private static function testName(string $title): ?string
    {
        return preg_match('/^(test_[a-z0-9_]+)/', $title, $matches) === 1 ? $matches[1] : null;
    }
}

/**
 * One row per pytest function, with the Pest cases that port it and the list of the report it belongs to.
 *
 * @phpstan-import-type PestCase from PestScanner
 *
 * @phpstan-type Category 'ported'|'missing'|'duplicates'|'outside'|'not_applicable'
 * @phpstan-type Functions array<string, array<string, int>>
 * @phpstan-type Row array{file: string, name: string, line: int, pest: list<PestCase>, elsewhere: list<PestCase>, reason: string|null, category: Category}
 * @phpstan-type Stale array{file: string, name: string, reason: string}
 * @phpstan-type NotApplicable array<string, array<string, string>>
 * @phpstan-type Classified array{rows: list<Row>, extra: list<PestCase>, stale: list<Stale>}
 */
final class FunctionMap
{
    /**
     * @param Functions     $functions
     * @param list<PestCase> $cases
     *
     * @return Classified
     */
    public static function classify(array $functions, array $cases): array
    {
        $notApplicable = self::notApplicable();
        $assigned = self::assignCases(self::rows($functions, $notApplicable), $cases);

        return [
            'rows' => self::categorize($assigned['rows']),
            'extra' => $assigned['extra'],
            'stale' => self::staleEntries($functions, $notApplicable),
        ];
    }

    /**
     * The pytest functions without a Pest twin, with the reason.
     *
     * @return NotApplicable file => function => reason
     */
    public static function notApplicable(): array
    {
        $backup = 'SQLite file-backup mechanics; MariaDB and Doctrine migrations instead, see tests/Setup/MigrationTest.php';

        return [
            'test_store.py' => [
                'test_fresh_database_gets_no_backup' => $backup,
                'test_existing_backup_file_stops_start_without_migrating' => $backup,
                'test_schema_version_error_stops_start_without_migrating' => $backup,
                'test_init_names_an_unwritable_data_directory' => 'replaced by the setup endpoint failing with a clear error (plan section 3.6)',
            ],
        ];
    }

    /**
     * The rows of one list of the report.
     *
     * @param list<Row> $rows
     *
     * @return list<Row>
     */
    public static function rowsOf(array $rows, string $category): array
    {
        $selected = [];
        foreach ($rows as $row) {
            if ($row['category'] === $category) {
                $selected[] = $row;
            }
        }

        return $selected;
    }

    /**
     * One row per pytest function, with the not-applicable reason where there is one.
     *
     * @param Functions     $functions
     * @param NotApplicable $notApplicable
     *
     * @return list<Row>
     */
    private static function rows(array $functions, array $notApplicable): array
    {
        $rows = [];
        foreach ($functions as $file => $names) {
            foreach ($names as $name => $line) {
                $rows[] = [
                    'file' => $file,
                    'name' => $name,
                    'line' => $line,
                    'pest' => [],
                    'elsewhere' => [],
                    'reason' => $notApplicable[$file][$name] ?? null,
                    'category' => 'missing',
                ];
            }
        }

        return $rows;
    }

    /**
     * Adds every case to the rows of the pytest functions with the name of the case.
     *
     * @param list<Row>      $rows
     * @param list<PestCase> $cases
     *
     * @return array{rows: list<Row>, extra: list<PestCase>}
     */
    private static function assignCases(array $rows, array $cases): array
    {
        $indexesByName = [];
        foreach ($rows as $index => $row) {
            $indexesByName[$row['name']][] = $index;
        }

        $extra = [];
        foreach ($cases as $case) {
            $indexes = $indexesByName[$case['name'] ?? ''] ?? [];
            foreach ($indexes as $index) {
                $row = $rows[$index];
                if ($row['file'] === $case['block']) {
                    $row['pest'][] = $case;
                    $rows[$index] = $row;

                    continue;
                }
                $row['elsewhere'][] = $case;
                $rows[$index] = $row;
            }
            if ($indexes === [] && self::isPytestBlock($case['block'])) {
                $extra[] = $case;
            }
        }

        return ['rows' => $rows, 'extra' => $extra];
    }

    /**
     * Sets the category of every row.
     *
     * @param list<Row> $rows
     *
     * @return list<Row>
     */
    private static function categorize(array $rows): array
    {
        $categorized = [];
        foreach ($rows as $row) {
            $row['category'] = self::category($row);
            $categorized[] = $row;
        }

        return $categorized;
    }

    /**
     * @param Functions     $functions
     * @param NotApplicable $notApplicable
     *
     * @return list<Stale>
     */
    private static function staleEntries(array $functions, array $notApplicable): array
    {
        $stale = [];
        foreach ($notApplicable as $file => $reasons) {
            foreach ($reasons as $name => $reason) {
                if (!isset($functions[$file][$name])) {
                    $stale[] = ['file' => $file, 'name' => $name, 'reason' => $reason];
                }
            }
        }

        return $stale;
    }

    private static function isPytestBlock(?string $block): bool
    {
        return $block !== null && preg_match('/^test_\w+\.py$/', $block) === 1;
    }

    /**
     * @param Row $row
     *
     * @return Category
     */
    private static function category(array $row): string
    {
        $count = count($row['pest']);

        return match (true) {
            $count > 1 => 'duplicates',
            $count === 1 => 'ported',
            $row['elsewhere'] !== [] => 'outside',
            $row['reason'] !== null => 'not_applicable',
            default => 'missing',
        };
    }
}

/**
 * The report as text for the console and as Markdown for the docs.
 *
 * @phpstan-import-type PestCase from PestScanner
 * @phpstan-import-type Row from FunctionMap
 * @phpstan-import-type Stale from FunctionMap
 *
 * @phpstan-type Report array{missing: list<Row>, duplicates: list<Row>, outside: list<Row>, not_applicable: list<Row>, ported: list<Row>, rows: list<Row>, extra: list<PestCase>, stale: list<Stale>, source: string, files: int, cases: int}
 */
final class CoverageReport
{
    /** The report lists that hold pytest functions, in output order: report key => heading. */
    private const ROW_LISTS = [
        'missing' => 'MISSING (no it() in the describe block of the file)',
        'duplicates' => 'DUPLICATES (ported more than once in the describe block)',
        'outside' => 'Ported outside the describe block of the file',
        'not_applicable' => 'Not applicable',
    ];

    private const EXTRA_HEADING = 'Extra Pest cases (in a test_*.py describe block, but no pytest function of that file has the name)';
    private const STALE_HEADING = 'Not-applicable entries without a pytest function';

    /** @param Report $report */
    public static function text(array $report): string
    {
        $lines = [
            sprintf('Source: %s', $report['source']),
            sprintf('Pytest functions: %d in %d files (tests/test_*.py without test_cli.py)', count($report['rows']), $report['files']),
            sprintf('Pest cases: %d under tests/', $report['cases']),
            sprintf('Ported: %d in the describe block of the file', count($report['ported'])),
            sprintf('DUPLICATES: %d', count($report['duplicates'])),
            sprintf('Ported outside the describe block of the file: %d', count($report['outside'])),
            sprintf('Not applicable: %d', count($report['not_applicable'])),
            sprintf('MISSING: %d', count($report['missing'])),
            sprintf('Extra Pest cases: %d', count($report['extra'])),
        ];
        foreach (self::ROW_LISTS as $list => $heading) {
            $lines = [...$lines, ...self::section($heading, self::formatRows($list, $report[$list]))];
        }
        $lines = [...$lines, ...self::section(self::EXTRA_HEADING, array_map(self::formatExtra(...), $report['extra']))];
        $lines = [...$lines, ...self::section(self::STALE_HEADING, array_map(self::formatStale(...), $report['stale']))];

        return implode("\n", $lines)."\n";
    }

    /** @param Report $report */
    public static function markdown(array $report): string
    {
        $ported = count($report['ported']) + count($report['duplicates']) + count($report['outside']);
        $lines = [
            '# Test map',
            '',
            'Generated by `tools/test-coverage.php --write docs/07-test-map.md`; do not edit the file by hand. `make coverage` runs the same check without writing.',
            '',
            'Every pytest function of the Python source (`tests/test_*.py`, without `test_cli.py`) and the Pest case that ports it. A case is matched by the function name at the start of its title, inside the `describe(\'test_<file>.py\')` block of the file, for example `it(\'test_healthz ...\')`.',
            '',
            sprintf('%d of %d functions are ported, %d are not applicable and %d are missing.', $ported, count($report['rows']), count($report['not_applicable']), count($report['missing'])),
            '',
            '| Pytest function | Pest case |',
            '| --- | --- |',
        ];
        foreach ($report['rows'] as $row) {
            $lines[] = self::tableRow($row);
        }
        foreach (self::ROW_LISTS as $list => $heading) {
            $lines = [...$lines, ...self::markdownSection($heading, self::formatRows($list, $report[$list]))];
        }
        $lines = [...$lines, ...self::markdownSection(self::EXTRA_HEADING, array_map(self::formatExtra(...), $report['extra']))];
        $lines = [...$lines, ...self::markdownSection(self::STALE_HEADING, array_map(self::formatStale(...), $report['stale']))];

        return implode("\n", $lines)."\n";
    }

    /** Writes the Markdown map and returns the line to print. */
    public static function write(string $target, string $markdown, string $root): string
    {
        if (file_put_contents($target, $markdown) === false) {
            throw new RuntimeException("Cannot write $target");
        }
        $shown = str_starts_with($target, $root.'/') ? substr($target, strlen($root) + 1) : $target;

        return sprintf("Map written to %s\n", $shown);
    }

    /**
     * @param list<Row> $rows
     *
     * @return list<string>
     */
    private static function formatRows(string $list, array $rows): array
    {
        $lines = [];
        foreach ($rows as $row) {
            $lines[] = self::formatRow($list, $row);
        }

        return $lines;
    }

    /**
     * @param Row $row
     */
    private static function formatRow(string $list, array $row): string
    {
        $function = sprintf('tests/%s:%d %s', $row['file'], $row['line'], $row['name']);

        return match ($list) {
            'missing' => $function,
            'outside' => $function.': '.implode(', ', array_map(self::formatElsewhere(...), $row['elsewhere'])),
            'duplicates' => $function.': '.implode(', ', array_map(self::formatCase(...), $row['pest'])),
            default => $row['reason'] === null ? $function : $function.': '.$row['reason'],
        };
    }

    /** @param PestCase $case */
    private static function formatCase(array $case): string
    {
        return sprintf('%s:%d', $case['file'], $case['line']);
    }

    /** @param PestCase $case */
    private static function formatElsewhere(array $case): string
    {
        $where = $case['block'] === null ? 'top level' : "describe('{$case['block']}')";

        return self::formatCase($case).' in '.$where;
    }

    /** @param PestCase $case */
    private static function formatExtra(array $case): string
    {
        return sprintf("%s:%d in describe('%s'): it('%s')", $case['file'], $case['line'], $case['block'], $case['title']);
    }

    /** @param Stale $entry */
    private static function formatStale(array $entry): string
    {
        return sprintf('tests/%s %s: %s', $entry['file'], $entry['name'], $entry['reason']);
    }

    /**
     * The lines of a report list: nothing when the list is empty.
     *
     * @param list<string> $entries
     *
     * @return list<string>
     */
    private static function section(string $heading, array $entries): array
    {
        if ($entries === []) {
            return [];
        }
        $lines = ['', $heading.':'];
        foreach ($entries as $entry) {
            $lines[] = '  '.$entry;
        }

        return $lines;
    }

    /**
     * The lines of a Markdown section: nothing when the list is empty.
     *
     * @param list<string> $entries
     *
     * @return list<string>
     */
    private static function markdownSection(string $heading, array $entries): array
    {
        if ($entries === []) {
            return [];
        }
        $lines = ['', '## '.$heading, ''];
        foreach ($entries as $entry) {
            $lines[] = '- '.$entry;
        }

        return $lines;
    }

    /**
     * The table cells of a row: the Pest cases, or where the function was ported outside the block, or MISSING or not applicable.
     *
     * @param Row $row
     */
    private static function tableRow(array $row): string
    {
        $targets = array_map(self::formatCase(...), $row['pest']);
        if ($row['pest'] === []) {
            $targets = array_map(self::formatElsewhere(...), $row['elsewhere']);
        }
        if ($targets === []) {
            $targets = [$row['reason'] === null ? 'MISSING' : 'not applicable'];
        }

        return sprintf('| `tests/%s:%d` `%s` | %s |', $row['file'], $row['line'], $row['name'], implode(', ', $targets));
    }
}

/**
 * The command line entry point: reads the arguments, collects both sides and prints the report.
 *
 * @phpstan-import-type PestCase from PestScanner
 * @phpstan-import-type Report from CoverageReport
 *
 * @phpstan-type Options array{help: bool, write: string|null, source: string|null, error: bool}
 */
final class TestCoverage
{
    private const DEFAULT_SOURCE = '/../wocheneinkauf-api-docker';

    /**
     * @param list<string> $arguments the arguments after the script name
     * @param string       $root      path of the project root
     */
    public static function main(array $arguments, string $root): int
    {
        $options = self::options($arguments);
        if ($options['help']) {
            echo self::usage();

            return 0;
        }
        if ($options['error']) {
            fwrite(STDERR, "--write needs a file path\n".self::usage());

            return 2;
        }

        $source = self::resolvePath($options['source'] ?? $root.self::DEFAULT_SOURCE, $root);
        $testsDir = self::sourceTestsDir($source);
        if ($testsDir === null) {
            fwrite(STDERR, self::missingSourceHint($source, $options['source']));

            return 2;
        }

        $report = self::report($testsDir, $root);
        $text = CoverageReport::text($report);
        if ($options['write'] !== null) {
            $text .= CoverageReport::write($options['write'], CoverageReport::markdown($report), $root);
        }
        echo $text;

        return $report['missing'] === [] ? 0 : 1;
    }

    /**
     * @param list<string> $arguments
     *
     * @return Options
     */
    private static function options(array $arguments): array
    {
        $help = false;
        $write = null;
        $source = null;
        $expectWrite = false;
        foreach ($arguments as $argument) {
            if ($argument === '--help' || $argument === '-h') {
                $help = true;

                continue;
            }
            if ($expectWrite) {
                $write = $argument;
                $expectWrite = false;

                continue;
            }
            if ($argument === '--write') {
                $expectWrite = true;

                continue;
            }
            $source = $argument;
        }

        return ['help' => $help, 'write' => $write, 'source' => $source, 'error' => $expectWrite];
    }

    private static function usage(): string
    {
        return "Usage: php tools/test-coverage.php [--write <file>] [<source-dir>]\n"
            ."  <source-dir>    the wocheneinkauf-api-docker checkout or its tests/ folder"
            ." (default ../wocheneinkauf-api-docker)\n"
            ."  --write <file>  write the map as Markdown to <file>, for example docs/07-test-map.md\n";
    }

    private static function missingSourceHint(string $source, ?string $given): string
    {
        $hint = $given === null
            ? 'the sibling checkout is not mounted in ddev. Pass an absolute path, or copy its tests/ folder'
                .' into var/source-tests and pass that (the coverage target of the Makefile does so).'
            : 'pass the wocheneinkauf-api-docker checkout or its tests/ folder.';

        return sprintf("No tests/test_*.py found under %s: %s\n", $source, $hint);
    }

    /** Makes a path absolute (relative to the project root) and removes "." and ".." segments. */
    private static function resolvePath(string $path, string $root): string
    {
        $absolute = str_starts_with($path, '/') ? $path : $root.'/'.$path;
        $segments = [];
        foreach (explode('/', $absolute) as $segment) {
            if ($segment === '' || $segment === '.') {
                continue;
            }
            if ($segment === '..') {
                array_pop($segments);

                continue;
            }
            $segments[] = $segment;
        }

        return '/'.implode('/', $segments);
    }

    /** The folder with the pytest files: the tests/ folder of the source, or the source itself when it is that folder. */
    private static function sourceTestsDir(string $source): ?string
    {
        if (glob($source.'/test_*.py') !== []) {
            return $source;
        }
        if (glob($source.'/tests/test_*.py') !== []) {
            return $source.'/tests';
        }

        return null;
    }

    /** @return Report */
    private static function report(string $testsDir, string $root): array
    {
        $functions = self::pytestFunctions($testsDir);
        $cases = self::pestCases($root.'/tests', $root);
        $classified = FunctionMap::classify($functions, $cases);
        $rows = $classified['rows'];

        return [
            'missing' => FunctionMap::rowsOf($rows, 'missing'),
            'duplicates' => FunctionMap::rowsOf($rows, 'duplicates'),
            'outside' => FunctionMap::rowsOf($rows, 'outside'),
            'not_applicable' => FunctionMap::rowsOf($rows, 'not_applicable'),
            'ported' => FunctionMap::rowsOf($rows, 'ported'),
            'rows' => $rows,
            'extra' => $classified['extra'],
            'stale' => $classified['stale'],
            'source' => str_starts_with($testsDir, $root.'/') ? substr($testsDir, strlen($root) + 1) : $testsDir,
            'files' => count($functions),
            'cases' => count($cases),
        ];
    }

    /**
     * @return array<string, array<string, int>> file => function => line
     */
    private static function pytestFunctions(string $testsDir): array
    {
        $functions = [];
        $files = glob($testsDir.'/test_*.py');
        if ($files === false) {
            $files = [];
        }
        sort($files);
        foreach ($files as $file) {
            $source = file_get_contents($file);
            if ($source === false || basename($file) === 'test_cli.py') {
                continue;
            }
            preg_match_all('/^[ \t]*(?:async[ \t]+)?def[ \t]+(test_\w+)[ \t]*\(/m', $source, $matches, PREG_OFFSET_CAPTURE);
            foreach ($matches[1] as [$name, $offset]) {
                $functions[basename($file)][$name] = substr_count($source, "\n", 0, $offset) + 1;
            }
        }

        return $functions;
    }

    /** @return list<PestCase> the it('...') calls under the Pest folder, in file order */
    private static function pestCases(string $testsDir, string $root): array
    {
        $cases = [];
        foreach (self::phpFiles($testsDir) as $file) {
            $source = file_get_contents($file);
            if ($source === false) {
                fwrite(STDERR, "Cannot read $file\n");

                continue;
            }
            $relative = substr($file, strlen($root) + 1);
            $cases = [...$cases, ...(new PestScanner(token_get_all($source), $relative))->cases()];
        }

        return $cases;
    }

    /** @return list<string> the PHP files under the folder, sorted by path */
    private static function phpFiles(string $dir): array
    {
        $files = [];
        $iterator = new RecursiveIteratorIterator(new RecursiveDirectoryIterator($dir, FilesystemIterator::SKIP_DOTS));
        foreach ($iterator as $file) {
            if ($file instanceof SplFileInfo && $file->getExtension() === 'php') {
                $files[] = $file->getPathname();
            }
        }
        sort($files);

        return $files;
    }
}

exit(TestCoverage::main(array_slice($argv, 1), dirname(__DIR__)));
