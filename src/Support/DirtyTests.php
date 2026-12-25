<?php

declare(strict_types=1);

namespace Oki\ModuleTest\Support;

/**
 * Which tests a set of changed files puts in question, and which of those
 * files are source to be held to a coverage floor.
 *
 * An area is one place code lives: a module, or the root `app/`. Each has a
 * source directory and a tests directory, both relative to the project root.
 *
 * A changed file under an area's source directory is changed source. The tests
 * chosen for it are, in widening order:
 *
 * - the test files the change itself changed;
 * - a test in the same area named for the class (`Foo` -> `FooTest`);
 * - a test in any area that names the class by its full name, or by `use`;
 * - the same two for each class that names the changed one — its direct
 *   callers — since a change to a callee is exercised by its callers' tests.
 *
 * A name is searched for as text, so what is only reached by a string, a
 * container binding, a route, a view or an event name is not found. Nothing is
 * subtracted: a test picked for one reason is not dropped for lacking another.
 */
final class DirtyTests
{
    /** @var array<string, array{area: array{label: string, source: string, tests: string}, text: string}>|null */
    private ?array $tests = null;

    /** @var array<string, array{area: array{label: string, source: string, tests: string}, text: string}>|null */
    private ?array $sources = null;

    /**
     * @param  list<array{label: string, source: string, tests: string}>  $areas
     */
    public function __construct(
        private readonly string $root,
        private readonly array $areas,
    ) {}

    /**
     * @param  list<string>  $changed  Changed files, relative to the project root.
     * @return array{
     *     sources: array<string, list<string>>,
     *     tests: array<string, list<string>>,
     *     skipped: array<string, string>
     * }  Changed source file => the tests chosen for it; every chosen test
     *    file => why; each area with nothing to measure => why.
     */
    public function select(array $changed): array
    {
        $sourceFiles = [];
        $changedTests = [];
        $elsewhere = [];

        foreach ($changed as $path) {
            $area = $this->areaOf($path, 'source');

            match (true) {
                $area !== null && str_ends_with($path, '.php') => $sourceFiles[$path] = $area,
                $this->isTest($path) => $changedTests[] = $path,
                default => $elsewhere[] = $path,
            };
        }

        $chosen = [];
        $sources = [];

        foreach ($changedTests as $test) {
            $chosen[$test][] = 'changed';
        }

        foreach ($sourceFiles as $path => $area) {
            $sources[$path] = [];

            foreach ($this->testsFor($path, $area) as $test => $why) {
                $chosen[$test][] = $why;
                $sources[$path][] = $test;
            }

            foreach ($this->callersOf($path) as $caller => $callerArea) {
                foreach ($this->testsFor($caller, $callerArea) as $test => $why) {
                    $chosen[$test][] = 'caller '.$this->shortName($caller).' of '.$this->shortName($path);
                    $sources[$path][] = $test;
                }
            }
        }

        ksort($chosen);

        return [
            'sources' => array_map(fn (array $tests): array => array_values(array_unique($tests)), $sources),
            'tests' => array_map(fn (array $why): array => array_values(array_unique($why)), $chosen),
            'skipped' => $this->skipped(array_keys($sourceFiles), [...$changedTests, ...$elsewhere]),
        ];
    }

    /**
     * Each area with no changed source, and why: nothing in it changed, or
     * what changed is not code the report measures.
     *
     * @param  list<string>  $changed
     * @param  list<string>  $others
     * @return array<string, string>
     */
    private function skipped(array $changed, array $others): array
    {
        $skipped = [];

        foreach ($this->areas as $area) {
            $own = fn (string $path): bool => $this->under($path, $area['source']) || $this->under($path, $area['tests']);

            if (array_filter($changed, $own) !== []) {
                continue;
            }

            $skipped[$area['label']] = array_filter($others, fn (string $path): bool => $this->belongs($path, $area)) === []
                ? 'no changed files'
                : "only files outside {$area['source']}/ changed, which are not measured";
        }

        return $skipped;
    }

    /**
     * Whether a changed file sits in an area: under its tests, or under its
     * directory where the area is a module. The root area owns no directory
     * of its own beyond `app/` and `tests/`.
     *
     * @param  array{label: string, source: string, tests: string}  $area
     */
    private function belongs(string $path, array $area): bool
    {
        $home = dirname($area['source']);

        return $this->under($path, $area['tests']) || ($home !== '.' && $this->under($path, $home));
    }

    /**
     * Tests in question for one source file, each with the reason.
     *
     * @param  array{label: string, source: string, tests: string}  $area
     * @return array<string, string>
     */
    private function testsFor(string $path, array $area): array
    {
        $short = pathinfo($path, PATHINFO_FILENAME);
        $namespace = $this->namespaceOf($path);
        $found = [];

        foreach ($this->tests() as $test => ['text' => $text]) {
            if ($this->under($test, $area['tests']) && in_array(pathinfo($test, PATHINFO_FILENAME), [$short, $short.'Test'], true)) {
                $found[$test] = 'named for '.$short;
            } elseif ($namespace !== null && $this->names($text, $namespace, $short)) {
                $found[$test] = 'references '.$short;
            }
        }

        return $found;
    }

    /**
     * Source files that name the class at this path, with their area. A
     * class in the same namespace needs no `use`, so it is looked for by its
     * short name.
     *
     * @return array<string, array{label: string, source: string, tests: string}>
     */
    private function callersOf(string $path): array
    {
        $namespace = $this->namespaceOf($path);

        if ($namespace === null) {
            return [];
        }

        $short = pathinfo($path, PATHINFO_FILENAME);
        $found = [];

        foreach ($this->sources() as $source => ['area' => $callerArea, 'text' => $text]) {
            if ($source === $path) {
                continue;
            }

            $same = $this->namespaceOf($source) === $namespace;

            if ($same ? preg_match('/\b'.preg_quote($short, '/').'\b/', $text) === 1 : $this->names($text, $namespace, $short)) {
                $found[$source] = $callerArea;
            }
        }

        return $found;
    }

    /** Whether the text names `Namespace\Short`, in full or in a group `use`. */
    private function names(string $text, string $namespace, string $short): bool
    {
        $namespace = preg_quote($namespace, '/');
        $short = preg_quote($short, '/');

        return preg_match('/'.$namespace.'\\\\'.$short.'(?![\w\\\\])/', $text) === 1
            || preg_match('/use\s+'.$namespace.'\\\\\{[^}]*\b'.$short.'\b/', $text) === 1;
    }

    private function namespaceOf(string $path): ?string
    {
        preg_match('/^namespace\s+([^;\s]+);/m', $this->sources()[$path]['text'] ?? '', $match);

        return $match[1] ?? null;
    }

    /**
     * @return array{label: string, source: string, tests: string}|null
     */
    private function areaOf(string $path, string $key): ?array
    {
        foreach ($this->areas as $area) {
            if ($this->under($path, $area[$key])) {
                return $area;
            }
        }

        return null;
    }

    private function isTest(string $path): bool
    {
        return str_ends_with($path, 'Test.php') && $this->areaOf($path, 'tests') !== null;
    }

    private function under(string $path, string $directory): bool
    {
        return str_starts_with($path, rtrim($directory, '/').'/');
    }

    private function shortName(string $path): string
    {
        return pathinfo($path, PATHINFO_FILENAME);
    }

    /** @return array<string, array{area: array{label: string, source: string, tests: string}, text: string}> */
    private function tests(): array
    {
        return $this->tests ??= $this->filesIn('tests', fn (string $name): bool => str_ends_with($name, 'Test.php'));
    }

    /** @return array<string, array{area: array{label: string, source: string, tests: string}, text: string}> */
    private function sources(): array
    {
        return $this->sources ??= $this->filesIn('source', fn (string $name): bool => str_ends_with($name, '.php'));
    }

    /**
     * The text of every matching file under every area's directory. Doubled
     * backslashes, as a class name is written inside a string, are made single.
     *
     * @param  callable(string): bool  $wanted
     * @return array<string, array{area: array{label: string, source: string, tests: string}, text: string}>
     */
    private function filesIn(string $key, callable $wanted): array
    {
        $files = [];

        foreach ($this->areas as $area) {
            $directory = $this->root.'/'.$area[$key];

            if (! is_dir($directory)) {
                continue;
            }

            $iterator = new \RecursiveIteratorIterator(new \RecursiveDirectoryIterator($directory, \FilesystemIterator::SKIP_DOTS));

            /** @var \SplFileInfo $file */
            foreach ($iterator as $file) {
                if ($file->isFile() && $wanted($file->getFilename())) {
                    $relative = substr($file->getPathname(), strlen($this->root) + 1);
                    $files[$relative] = ['area' => $area, 'text' => $this->read($relative)];
                }
            }
        }

        ksort($files);

        return $files;
    }

    private function read(string $relative): string
    {
        $text = (string) @file_get_contents($this->root.'/'.$relative);

        return str_replace('\\\\', '\\', $text);
    }
}
