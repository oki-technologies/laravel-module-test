<?php

use Illuminate\Process\FakeProcessResult;
use Illuminate\Support\Facades\Config;
use Illuminate\Support\Facades\File;
use Illuminate\Support\Facades\Process;
use Nwidart\Modules\Facades\Module;
use Nwidart\Modules\Laravel\Module as NwidartModule;
use Oki\ModuleTest\Support\ScopedCoverageReport;
use Symfony\Component\Console\Output\BufferedOutput;

beforeEach(function () {
    Module::partialMock()->shouldReceive('all')->andReturnUsing(fn (): array => collect(['Example', 'Sample'])
        ->mapWithKeys(fn (string $name): array => [$name => new NwidartModule(app(), $name, base_path("modules/{$name}"))])
        ->all());

    $GLOBALS['dirty_made'] = [];
    $GLOBALS['dirty_commands'] = [];
});

afterEach(function () {
    foreach ($GLOBALS['dirty_made'] as $file) {
        File::delete($file);
    }
});

/** A file under the project, removed with the test. */
function dirty_file(string $path, string $contents): void
{
    File::ensureDirectoryExists(dirname(base_path($path)));
    File::put(base_path($path), $contents);

    $GLOBALS['dirty_made'][] = base_path($path);
}

function dirty_class(string $module, string $class, string $body = '', string $namespace = 'Modules\\%s\\App'): void
{
    dirty_file("modules/{$module}/app/{$class}.php", '<?php'."\nnamespace ".sprintf($namespace, $module).";\nclass {$class} {{$body}}\n");
}

function dirty_test(string $module, string $name, string $contents): void
{
    dirty_file("modules/{$module}/tests/Unit/{$name}.php", "<?php\n{$contents}\n");
}

/**
 * The fake git and the fake child. `$diff` is what the branch changed,
 * `$dirty` what is not committed, `$lines` the Clover each changed file gets,
 * as `path => [line => times run]`.
 *
 * @param  list<string>  $diff
 * @param  array<string, array<int, int>>  $lines
 */
function dirty_fake(array $diff, array $lines = [], array $dirty = [], array $untracked = [], int $exit = 0, bool $writes = true, ?string $head = 'origin/main', bool $ref = true): void
{
    Process::fake(function ($process) use ($diff, $dirty, $untracked, $lines, $exit, $writes, $head, $ref) {
        $command = $process->command;
        $GLOBALS['dirty_commands'][] = $command;

        if ($command[0] === 'git') {
            return match (true) {
                $command[1] === 'rev-parse' => $ref ? Process::result('abc123') : Process::result('', '', 1),
                $command[1] === 'symbolic-ref' => $head === null ? Process::result('', '', 1) : Process::result($head),
                $command[1] === 'ls-files' => Process::result(implode("\n", $untracked)),
                str_ends_with(end($command), '...HEAD') => Process::result(implode("\n", $diff)),
                default => Process::result(implode("\n", $dirty)),
            };
        }

        foreach ($command as $argument) {
            if ($writes && str_starts_with((string) $argument, '--coverage-clover=')) {
                $xml = '<?xml version="1.0"?><coverage><project>';

                foreach ($lines as $file => $covered) {
                    $xml .= '<file name="'.base_path($file).'">';

                    foreach ($covered as $number => $count) {
                        $xml .= '<line num="'.$number.'" type="stmt" count="'.$count.'"/>';
                    }

                    $xml .= '<metrics statements="'.count($covered).'" coveredstatements="'.count(array_filter($covered)).'"/></file>';
                }

                file_put_contents(substr($argument, 18), $xml.'</project></coverage>');
            }
        }

        return Process::result('', '', $exit);
    });
}

function dirty_run(array $parameters = []): array
{
    $output = new BufferedOutput;
    $code = Artisan::call('module:test', ['--dirty' => 'origin/release', '--min' => '100', ...$parameters], $output);

    return [$code, $output->fetch()];
}

function pest_command(): array
{
    return collect($GLOBALS['dirty_commands'])->first(fn (array $command): bool => $command[0] !== 'git');
}

describe('--dirty', function () {
    it('runs the tests that are named for, or reference, the changed class and holds the file to the floor', function () {
        dirty_class('Example', 'Foo');
        dirty_test('Example', 'FooTest', "it('a', fn () => 1);\nit('b', fn () => 1);");
        dirty_test('Sample', 'OtherTest', 'use Modules\\Example\\App\\Foo;'."\nit('c', fn () => 1);");
        dirty_test('Sample', 'UnrelatedTest', "it('d', fn () => 1);");
        dirty_fake(['modules/Example/app/Foo.php'], ['modules/Example/app/Foo.php' => [3 => 1, 4 => 1]]);

        [$code, $output] = dirty_run();
        $command = pest_command();

        expect($code)->toBe(0)
            ->and($output)->toContain('1 source file, 2 test files selected (3 tests)')
            ->and($output)->toContain('modules/Example/tests/Unit/FooTest.php')
            ->and($output)->toContain('named for Foo')
            ->and($output)->toContain('modules/Sample/tests/Unit/OtherTest.php')
            ->and($output)->toContain('references Foo')
            ->and($output)->not->toContain('UnrelatedTest')
            ->and($output)->toContain('Foo')
            ->and($command)->toContain('-d')
            ->and(implode(' ', $command))->toContain('--filter=/')
            ->and(implode(' ', $command))->toContain('Modules\\\\Example\\\\tests\\\\Unit\\\\FooTest')
            ->and(implode(' ', $command))->not->toContain('UnrelatedTest')
            ->and($command)->not->toContain('--parallel')
            ->and($command)->toContain('modules/Example/tests');

        $commands = collect($GLOBALS['dirty_commands'])->filter(fn (array $command): bool => $command[0] !== 'git');

        expect($commands)->toHaveCount(2)
            ->and($commands->last())->toContain('modules/Sample/tests')
            ->and(implode(' ', $commands->last()))->not->toContain('FooTest');
    });

    it('selects the tests of a direct caller, in the same namespace or another', function () {
        dirty_class('Example', 'Foo');
        dirty_class('Example', 'Bar', 'public function run() { return new Foo; }');
        dirty_file('modules/Sample/app/Baz.php', "<?php namespace Modules\\Sample\\App;\nuse Modules\\Example\\App\\{Qux, Foo};\nclass Baz {}\n");
        dirty_test('Example', 'BarTest', "it('a', fn () => 1);");
        dirty_test('Sample', 'BazTest', "it('b', fn () => 1);");
        dirty_fake(['modules/Example/app/Foo.php'], ['modules/Example/app/Foo.php' => [3 => 1]]);

        [$code, $output] = dirty_run();

        expect($code)->toBe(0)
            ->and($output)->toContain('caller Bar of Foo')
            ->and($output)->toContain('caller Baz of Foo');
    });

    it('fails a changed file under the floor and names its lines, the ones never run', function () {
        dirty_class('Example', 'Foo');
        dirty_test('Example', 'FooTest', "it('a', fn () => 1);");
        dirty_fake(['modules/Example/app/Foo.php'], ['modules/Example/app/Foo.php' => [3 => 1, 4 => 0, 5 => 0, 7 => 0]]);

        [$code, $output] = dirty_run();

        expect($code)->toBe(1)
            ->and($output)->toContain('modules/Example/app/Foo.php is below the floor 25.00 % / 100.00 %, lines 4..5, 7 never run');
    });

    it('reports the files without holding them to a floor when none is given', function () {
        dirty_class('Example', 'Foo');
        dirty_test('Example', 'FooTest', "it('a', fn () => 1);");
        dirty_fake(['modules/Example/app/Foo.php'], ['modules/Example/app/Foo.php' => [3 => 0]]);

        [$code] = dirty_run(['--min' => null]);

        expect($code)->toBe(0);
    });

    it('holds a changed file no test was chosen for to the floor, and names it where there is none', function () {
        dirty_class('Example', 'Foo');
        dirty_class('Example', 'Contract');
        dirty_class('Example', 'Reached');
        dirty_test('Example', 'ContractTest', "it('a', fn () => 1);");
        dirty_class('Sample', 'Lonely');
        $lines = [
            'modules/Example/app/Foo.php' => [],
            'modules/Example/app/Contract.php' => [3 => 1],
            'modules/Example/app/Reached.php' => [3 => 1],
            'modules/Sample/app/Lonely.php' => [3 => 0],
        ];
        $changed = ['modules/Example/app/Foo.php', 'modules/Example/app/Contract.php', 'modules/Example/app/Reached.php', 'modules/Sample/app/Lonely.php'];

        dirty_fake($changed, $lines);
        [$code, $output] = dirty_run();

        dirty_fake($changed, $lines);
        [$unfloored, $said] = dirty_run(['--min' => null]);

        expect($code)->toBe(1)
            ->and($output)->toContain('modules/Sample/app/Lonely.php is below the floor')
            ->and($output)->not->toContain('no test selected')
            ->and($unfloored)->toBe(1)
            ->and($said)->toContain('no test selected for modules/Example/app/Reached.php, modules/Sample/app/Lonely.php')
            ->and($said)->not->toContain('selected for modules/Example/app/Foo.php');
    });

    it('runs nothing and fails when a changed file has no test at all', function () {
        dirty_class('Example', 'Foo');
        dirty_fake(['modules/Example/app/Foo.php']);

        [$code, $output] = dirty_run();

        expect($code)->toBe(1)
            ->and($output)->toContain('0 test files selected (0 tests)')
            ->and($output)->toContain('no test selected for modules/Example/app/Foo.php');
        Process::assertNotRan(fn ($process) => ! in_array($process->command[0], ['git'], true));
    });

    it('passes where the change touches no source, saying why each module was left out', function () {
        dirty_file('modules/Example/routes/api.php', '<?php');
        dirty_fake(['modules/Example/routes/api.php', 'README.md']);

        [$code, $output] = dirty_run();

        expect($code)->toBe(0)
            ->and($output)->toContain('Skipped Example: only files outside modules/Example/app/ changed, which are not measured')
            ->and($output)->toContain('no changed files');
    });

    it('runs a changed test file with no coverage when no source changed', function () {
        dirty_test('Example', 'FooTest', "it('a', fn () => 1);");
        dirty_fake(['modules/Example/tests/Unit/FooTest.php']);

        [$code, $output] = dirty_run();

        expect($code)->toBe(0)
            ->and($output)->toContain('0 source files, 1 test file selected')
            ->and($output)->toContain('(changed)')
            ->and(pest_command())->not->toContain('-d');
    });

    it('reads uncommitted and new files as changed too, and drops what is gone', function () {
        dirty_class('Example', 'Foo');
        dirty_class('Example', 'Bar');
        dirty_test('Example', 'FooTest', "it('a', fn () => 1);");
        dirty_test('Example', 'BarTest', "it('b', fn () => 1);");
        dirty_fake([], ['modules/Example/app/Foo.php' => [3 => 1], 'modules/Example/app/Bar.php' => [3 => 1]], ['modules/Example/app/Foo.php', 'modules/Example/app/Gone.php'], ['modules/Example/app/Bar.php']);

        [$code, $output] = dirty_run();

        expect($code)->toBe(0)
            ->and($output)->toContain('2 source files')
            ->and($output)->not->toContain('Gone');
    });

    it('lists the first of the selected tests and counts the rest', function () {
        dirty_class('Example', 'Foo');

        foreach (range(1, 17) as $number) {
            dirty_test('Example', "Case{$number}Test", 'use Modules\\Example\\App\\Foo;');
        }

        dirty_fake(['modules/Example/app/Foo.php'], ['modules/Example/app/Foo.php' => [3 => 1]]);

        [, $output] = dirty_run();

        expect($output)->toContain('17 test files selected')
            ->and($output)->toContain('and 2 more');
    });

    it('forwards -p, --compact and --artisan, and keeps a filter the caller gave', function () {
        dirty_class('Example', 'Foo');
        dirty_test('Example', 'FooTest', "it('a', fn () => 1);");
        dirty_fake(['modules/Example/app/Foo.php'], ['modules/Example/app/Foo.php' => [3 => 1]]);

        dirty_run(['--parallel' => true, '--compact' => true, '--artisan' => true, '--filter' => 'mine']);
        $command = pest_command();

        expect($command)->toContain('--parallel')
            ->and($command)->toContain('--compact')
            ->and($command)->toContain('--filter=mine')
            ->and($command)->toContain('--do-not-fail-on-empty-test-suite')
            ->and($command)->not->toContain('modules/Example/tests')
            ->and($command)->toContain(base_path('artisan'))
            ->and(implode(' ', $command))->not->toContain('FooTest');
    });

    it('anchors the root suite in the filter', function () {
        dirty_file('app/Helper.php', "<?php namespace App;\nclass Helper {}\n");
        dirty_file('tests/HelperTest.php', "<?php\nit('a', fn () => 1);\n");
        dirty_fake(['app/Helper.php'], ['app/Helper.php' => [3 => 1]]);

        [$code, $output] = dirty_run();

        expect($code)->toBe(0)
            ->and($output)->toContain('tests/HelperTest.php')
            ->and(implode(' ', pest_command()))->toContain('--filter=/^Tests\\\\HelperTest/');
    });

    it('answers the failing exit code of the child, and a report that was never written', function () {
        dirty_class('Example', 'Foo');
        dirty_test('Example', 'FooTest', "it('a', fn () => 1);");
        dirty_fake(['modules/Example/app/Foo.php'], [], exit: 2, writes: false);
        file_put_contents(ScopedCoverageReport::fileFor('dirty-Example'), '<coverage><project><file name="'.base_path('modules/Example/app/Foo.php').'"><metrics statements="0" coveredstatements="0"/></file></project></coverage>');

        [$code, $output] = dirty_run();

        expect($code)->toBe(2)
            ->and($output)->toContain('No coverage report was written')
            ->and($output)->toContain('modules/Example/app/Foo.php is below the floor 0.00 % / 100.00 %')
            ->and($output)->toContain('(not in the coverage report)');
    });

    it('fails when the child fails, even where coverage holds', function () {
        dirty_class('Example', 'Foo');
        dirty_test('Example', 'FooTest', "it('a', fn () => 1);");
        dirty_fake(['modules/Example/app/Foo.php'], ['modules/Example/app/Foo.php' => [3 => 1]], exit: 0);
        dirty_fake(['modules/Example/app/Foo.php'], ['modules/Example/app/Foo.php' => [3 => 1]], exit: 1);

        [$code] = dirty_run();

        expect($code)->toBe(1);
    });

    it('compares with HEAD alone where no ref is given, and adds the commits since a ref where one is', function () {
        dirty_class('Example', 'Foo');
        dirty_test('Example', 'FooTest', "it('a', fn () => 1);");
        $lines = ['modules/Example/app/Foo.php' => [3 => 1]];

        dirty_fake(['modules/Example/app/Foo.php'], $lines);
        [, $bare] = dirty_run(['--dirty' => '']);
        $diffs = fn () => collect($GLOBALS['dirty_commands'])->filter(fn (array $command): bool => str_ends_with(end($command), '...HEAD'))->count();
        $bareDiffs = $diffs();

        [, $given] = dirty_run();

        expect($bare)->toContain('Dirty: 0 source files')
            ->and($bareDiffs)->toBe(0)
            ->and($given)->toContain('Dirty since origin/release: 1 source file')
            ->and($diffs())->toBe(1);
    });

    it('refuses a base git cannot read', function () {
        dirty_fake([], ref: false);

        [$code, $output] = dirty_run(['--dirty' => 'Example']);

        expect($code)->toBe(1)
            ->and($output)->toContain('Cannot read [Example] as a git ref');
    });

    it('refuses the options that choose modules, since the change does', function () {
        dirty_fake([]);

        expect(dirty_run(['modules' => ['Example']])[0])->toBe(1)
            ->and(dirty_run(['--totals' => true])[1])->toContain('--dirty takes its modules from the change');
        Process::assertNothingRan();
    });

    it('leaves module:test alone without --dirty', function () {
        Process::fake();

        $this->artisan('module:test', ['modules' => ['Example']])->assertSuccessful();

        Process::assertRan(fn ($process) => ! in_array('git', (array) $process->command, true));
        Process::assertNotRan(fn ($process) => in_array('git', (array) $process->command, true));
    });
});
