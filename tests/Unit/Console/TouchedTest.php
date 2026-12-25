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

    $GLOBALS['touched_made'] = [];
    $GLOBALS['touched_commands'] = [];
});

afterEach(function () {
    foreach ($GLOBALS['touched_made'] as $file) {
        File::delete($file);
    }
});

/** A file under the project, removed with the test. */
function touched_file(string $path, string $contents): void
{
    File::ensureDirectoryExists(dirname(base_path($path)));
    File::put(base_path($path), $contents);

    $GLOBALS['touched_made'][] = base_path($path);
}

function touched_class(string $module, string $class, string $body = '', string $namespace = 'Modules\\%s\\App'): void
{
    touched_file("modules/{$module}/app/{$class}.php", '<?php'."\nnamespace ".sprintf($namespace, $module).";\nclass {$class} {{$body}}\n");
}

function touched_test(string $module, string $name, string $contents): void
{
    touched_file("modules/{$module}/tests/Unit/{$name}.php", "<?php\n{$contents}\n");
}

/**
 * The fake git and the fake child. `$diff` is what the branch changed,
 * `$dirty` what is not committed, `$lines` the Clover each touched file gets,
 * as `path => [line => times run]`.
 *
 * @param  list<string>  $diff
 * @param  array<string, array<int, int>>  $lines
 */
function touched_fake(array $diff, array $lines = [], array $dirty = [], array $untracked = [], int $exit = 0, bool $writes = true, ?string $head = 'origin/main', bool $ref = true): void
{
    Process::fake(function ($process) use ($diff, $dirty, $untracked, $lines, $exit, $writes, $head, $ref) {
        $command = $process->command;
        $GLOBALS['touched_commands'][] = $command;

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

function touched_run(array $parameters = []): array
{
    $output = new BufferedOutput;
    $code = Artisan::call('module:test', ['--touched' => 'origin/release', '--min' => '100', ...$parameters], $output);

    return [$code, $output->fetch()];
}

function pest_command(): array
{
    return collect($GLOBALS['touched_commands'])->first(fn (array $command): bool => $command[0] !== 'git');
}

describe('--touched', function () {
    it('runs the tests that are named for, or reference, the changed class and holds the file to the floor', function () {
        touched_class('Example', 'Foo');
        touched_test('Example', 'FooTest', "it('a', fn () => 1);\nit('b', fn () => 1);");
        touched_test('Sample', 'OtherTest', 'use Modules\\Example\\App\\Foo;'."\nit('c', fn () => 1);");
        touched_test('Sample', 'UnrelatedTest', "it('d', fn () => 1);");
        touched_fake(['modules/Example/app/Foo.php'], ['modules/Example/app/Foo.php' => [3 => 1, 4 => 1]]);

        [$code, $output] = touched_run();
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
            ->and($command)->not->toContain('--parallel');
    });

    it('selects the tests of a direct caller, in the same namespace or another', function () {
        touched_class('Example', 'Foo');
        touched_class('Example', 'Bar', 'public function run() { return new Foo; }');
        touched_file('modules/Sample/app/Baz.php', "<?php namespace Modules\\Sample\\App;\nuse Modules\\Example\\App\\{Qux, Foo};\nclass Baz {}\n");
        touched_test('Example', 'BarTest', "it('a', fn () => 1);");
        touched_test('Sample', 'BazTest', "it('b', fn () => 1);");
        touched_fake(['modules/Example/app/Foo.php'], ['modules/Example/app/Foo.php' => [3 => 1]]);

        [$code, $output] = touched_run();

        expect($code)->toBe(0)
            ->and($output)->toContain('caller Bar of Foo')
            ->and($output)->toContain('caller Baz of Foo');
    });

    it('fails a touched file under the floor and names its lines, the ones never run', function () {
        touched_class('Example', 'Foo');
        touched_test('Example', 'FooTest', "it('a', fn () => 1);");
        touched_fake(['modules/Example/app/Foo.php'], ['modules/Example/app/Foo.php' => [3 => 1, 4 => 0, 5 => 0, 7 => 0]]);

        [$code, $output] = touched_run();

        expect($code)->toBe(1)
            ->and($output)->toContain('modules/Example/app/Foo.php is below the floor 25.00 % / 100.00 %, lines 4..5, 7 never run');
    });

    it('reports the files without holding them to a floor when none is given', function () {
        touched_class('Example', 'Foo');
        touched_test('Example', 'FooTest', "it('a', fn () => 1);");
        touched_fake(['modules/Example/app/Foo.php'], ['modules/Example/app/Foo.php' => [3 => 0]]);

        [$code] = touched_run(['--min' => null]);

        expect($code)->toBe(0);
    });

    it('fails a touched file no test was selected for, unless it has nothing to run', function () {
        touched_class('Example', 'Foo');
        touched_class('Example', 'Contract');
        touched_test('Example', 'ContractTest', "it('a', fn () => 1);");
        touched_class('Sample', 'Lonely');
        touched_fake(
            ['modules/Example/app/Foo.php', 'modules/Example/app/Contract.php', 'modules/Sample/app/Lonely.php'],
            ['modules/Example/app/Foo.php' => [], 'modules/Example/app/Contract.php' => [3 => 1], 'modules/Sample/app/Lonely.php' => [3 => 0]],
        );

        [$code, $output] = touched_run();

        expect($code)->toBe(1)
            ->and($output)->toContain('no test selected for modules/Sample/app/Lonely.php')
            ->and($output)->not->toContain('selected for modules/Example/app/Foo.php');
    });

    it('runs nothing and fails when a touched file has no test at all', function () {
        touched_class('Example', 'Foo');
        touched_fake(['modules/Example/app/Foo.php']);

        [$code, $output] = touched_run();

        expect($code)->toBe(1)
            ->and($output)->toContain('0 test files selected (0 tests)')
            ->and($output)->toContain('no test selected for modules/Example/app/Foo.php');
        Process::assertNotRan(fn ($process) => ! in_array($process->command[0], ['git'], true));
    });

    it('passes where the change touches no source, saying why each module was left out', function () {
        touched_file('modules/Example/routes/api.php', '<?php');
        touched_fake(['modules/Example/routes/api.php', 'README.md']);

        [$code, $output] = touched_run();

        expect($code)->toBe(0)
            ->and($output)->toContain('Skipped Example: only files outside modules/Example/app/ changed, which are not measured')
            ->and($output)->toContain('no changed files');
    });

    it('runs a changed test file with no coverage when no source changed', function () {
        touched_test('Example', 'FooTest', "it('a', fn () => 1);");
        touched_fake(['modules/Example/tests/Unit/FooTest.php']);

        [$code, $output] = touched_run();

        expect($code)->toBe(0)
            ->and($output)->toContain('0 source files, 1 test file selected')
            ->and($output)->toContain('(changed)')
            ->and(pest_command())->not->toContain('-d');
    });

    it('reads uncommitted and new files as changed too, and drops what is gone', function () {
        touched_class('Example', 'Foo');
        touched_class('Example', 'Bar');
        touched_test('Example', 'FooTest', "it('a', fn () => 1);");
        touched_test('Example', 'BarTest', "it('b', fn () => 1);");
        touched_fake([], ['modules/Example/app/Foo.php' => [3 => 1], 'modules/Example/app/Bar.php' => [3 => 1]], ['modules/Example/app/Foo.php', 'modules/Example/app/Gone.php'], ['modules/Example/app/Bar.php']);

        [$code, $output] = touched_run();

        expect($code)->toBe(0)
            ->and($output)->toContain('2 source files')
            ->and($output)->not->toContain('Gone');
    });

    it('lists the first of the selected tests and counts the rest', function () {
        touched_class('Example', 'Foo');

        foreach (range(1, 17) as $number) {
            touched_test('Example', "Case{$number}Test", 'use Modules\\Example\\App\\Foo;');
        }

        touched_fake(['modules/Example/app/Foo.php'], ['modules/Example/app/Foo.php' => [3 => 1]]);

        [, $output] = touched_run();

        expect($output)->toContain('17 test files selected')
            ->and($output)->toContain('and 2 more');
    });

    it('forwards -p, --compact and --artisan, and keeps a filter the caller gave', function () {
        touched_class('Example', 'Foo');
        touched_test('Example', 'FooTest', "it('a', fn () => 1);");
        touched_fake(['modules/Example/app/Foo.php'], ['modules/Example/app/Foo.php' => [3 => 1]]);

        touched_run(['--parallel' => true, '--compact' => true, '--artisan' => true, '--filter' => 'mine']);
        $command = pest_command();

        expect($command)->toContain('--parallel')
            ->and($command)->toContain('--compact')
            ->and($command)->toContain('--filter=mine')
            ->and($command)->toContain('--do-not-fail-on-empty-test-suite')
            ->and($command)->toContain(base_path('artisan'))
            ->and(implode(' ', $command))->not->toContain('FooTest');
    });

    it('anchors the root suite in the filter', function () {
        touched_file('app/Helper.php', "<?php namespace App;\nclass Helper {}\n");
        touched_file('tests/HelperTest.php', "<?php\nit('a', fn () => 1);\n");
        touched_fake(['app/Helper.php'], ['app/Helper.php' => [3 => 1]]);

        [$code, $output] = touched_run();

        expect($code)->toBe(0)
            ->and($output)->toContain('tests/HelperTest.php')
            ->and(implode(' ', pest_command()))->toContain('--filter=/^Tests\\\\HelperTest/');
    });

    it('answers the failing exit code of the child, and a report that was never written', function () {
        touched_class('Example', 'Foo');
        touched_test('Example', 'FooTest', "it('a', fn () => 1);");
        touched_fake(['modules/Example/app/Foo.php'], [], exit: 2, writes: false);
        file_put_contents(ScopedCoverageReport::fileFor('touched'), '<coverage><project><file name="'.base_path('modules/Example/app/Foo.php').'"><metrics statements="0" coveredstatements="0"/></file></project></coverage>');

        [$code, $output] = touched_run();

        expect($code)->toBe(2)
            ->and($output)->toContain('No coverage report was written')
            ->and($output)->toContain('modules/Example/app/Foo.php is below the floor 0.00 % / 100.00 %')
            ->and($output)->toContain('(not in the coverage report)');
    });

    it('fails when the child fails, even where coverage holds', function () {
        touched_class('Example', 'Foo');
        touched_test('Example', 'FooTest', "it('a', fn () => 1);");
        touched_fake(['modules/Example/app/Foo.php'], ['modules/Example/app/Foo.php' => [3 => 1]], exit: 0);
        touched_fake(['modules/Example/app/Foo.php'], ['modules/Example/app/Foo.php' => [3 => 1]], exit: 1);

        [$code] = touched_run();

        expect($code)->toBe(1);
    });

    it('takes the base from config, then origin/HEAD, then origin/main', function () {
        touched_class('Example', 'Foo');
        touched_test('Example', 'FooTest', "it('a', fn () => 1);");
        $lines = ['modules/Example/app/Foo.php' => [3 => 1]];

        touched_fake(['modules/Example/app/Foo.php'], $lines, head: 'origin/trunk');
        Config::set('module-test.touched_base', 'origin/release/x');
        [, $configured] = touched_run(['--touched' => '']);

        Config::set('module-test.touched_base', null);
        [, $head] = touched_run(['--touched' => '']);

        touched_fake(['modules/Example/app/Foo.php'], $lines, head: null);
        [, $main] = touched_run(['--touched' => '']);

        expect($configured)->toContain('Touched since origin/release/x')
            ->and($head)->toContain('Touched since origin/trunk')
            ->and($main)->toContain('Touched since origin/main');
    });

    it('refuses a base git cannot read', function () {
        touched_fake([], ref: false);

        [$code, $output] = touched_run(['--touched' => 'Example']);

        expect($code)->toBe(1)
            ->and($output)->toContain('Cannot read [Example] as a git ref');
    });

    it('refuses the options that choose modules, since the change does', function () {
        touched_fake([]);

        expect(touched_run(['modules' => ['Example']])[0])->toBe(1)
            ->and(touched_run(['--totals' => true])[1])->toContain('--touched takes its modules from the change');
        Process::assertNothingRan();
    });

    it('leaves module:test alone without --touched', function () {
        Process::fake();

        $this->artisan('module:test', ['modules' => ['Example']])->assertSuccessful();

        Process::assertRan(fn ($process) => ! in_array('git', (array) $process->command, true));
        Process::assertNotRan(fn ($process) => in_array('git', (array) $process->command, true));
    });
});
