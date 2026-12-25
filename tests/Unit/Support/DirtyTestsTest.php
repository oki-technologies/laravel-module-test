<?php

use Illuminate\Support\Facades\File;
use Oki\ModuleTest\Support\DirtyTests;
use Oki\ModuleTest\Support\ScopedCoverageReport;

beforeEach(function () {
    $this->root = sys_get_temp_dir().'/touched-'.uniqid();

    $this->write = function (string $path, string $contents): void {
        File::ensureDirectoryExists(dirname("{$this->root}/{$path}"));
        File::put("{$this->root}/{$path}", $contents);
    };

    $this->areas = [
        ['label' => 'A', 'source' => 'modules/A/app', 'tests' => 'modules/A/tests'],
        ['label' => 'Gone', 'source' => 'modules/Gone/app', 'tests' => 'modules/Gone/tests'],
    ];
});

afterEach(fn () => File::deleteDirectory($this->root));

it('finds a class named inside a string, written with doubled backslashes', function () {
    ($this->write)('modules/A/app/Foo.php', "<?php\nnamespace M\\A;\nclass Foo {}\n");
    ($this->write)('modules/A/tests/BindTest.php', "<?php\nit('x', fn () => app('M\\\\A\\\\Foo'));\n");
    ($this->write)('modules/A/tests/LongerTest.php', "<?php\nit('x', fn () => M\\A\\FooBar::class);\n");

    $plan = (new DirtyTests($this->root, $this->areas))->select(['modules/A/app/Foo.php']);

    expect(array_keys($plan['tests']))->toBe(['modules/A/tests/BindTest.php']);
});

it('has no callers for a file that declares no namespace', function () {
    ($this->write)('modules/A/app/helpers.php', "<?php\nfunction helper() {}\n");
    ($this->write)('modules/A/app/Other.php', "<?php\nnamespace M\\A;\nclass Other { function a() { helpers(); } }\n");

    $plan = (new DirtyTests($this->root, $this->areas))->select(['modules/A/app/helpers.php']);

    expect($plan['tests'])->toBe([])
        ->and($plan['sources'])->toBe(['modules/A/app/helpers.php' => []]);
});

it('says an area with nothing in it changed has no changed files, and one with other files changed', function () {
    $plan = (new DirtyTests($this->root, $this->areas))->select(['modules/Gone/config/x.php']);

    expect($plan['skipped'])->toBe([
        'A' => 'no changed files',
        'Gone' => 'only files outside modules/Gone/app/ changed, which are not measured',
    ]);
});

describe('ScopedCoverageReport for named files', function () {
    it('names the files under the floor and those with nothing to run', function () {
        $clover = tempnam(sys_get_temp_dir(), 'clover');
        $root = base_path();
        file_put_contents($clover, '<coverage><project>'
            .'<file name="'.$root.'/a/One.php"><line num="3" type="stmt" count="0"/><metrics statements="1" coveredstatements="0"/></file>'
            .'<file name="'.$root.'/a/Two.php"><metrics statements="0" coveredstatements="0"/></file>'
            .'<file name="'.$root.'/a/Other.php"><line num="3" type="stmt" count="0"/><metrics statements="1" coveredstatements="0"/></file>'
            .'</project></coverage>');

        $report = new ScopedCoverageReport('', 'Touched', ['a/One.php', 'a/Two.php', 'a/Missing.php']);

        expect($report->shortfalls($clover, 100))->toBe([
            'a/One.php' => ['percentage' => 0.0, 'lines' => '3'],
            'a/Missing.php' => ['percentage' => 0.0, 'lines' => ''],
        ])
            ->and($report->statementless($clover))->toBe(['a/Two.php'])
            ->and($report->counts($clover))->toBe(['statements' => 1, 'covered' => 0]);

        unlink($clover);
    });
});

it('merges reports so that a line run by any of them is run, and writes nothing from none', function () {
    $dir = sys_get_temp_dir().'/merge-'.uniqid();
    mkdir($dir);
    $one = "{$dir}/one.xml";
    $two = "{$dir}/two.xml";
    $file = fn (string $lines) => '<coverage><project><file name="'.base_path('a/One.php').'">'.$lines.'<metrics statements="2" coveredstatements="0"/></file><file name="'.base_path('a/Empty.php').'"><metrics statements="0" coveredstatements="0"/></file></project></coverage>';

    file_put_contents($one, $file('<line num="3" type="stmt" count="0"/><line num="4" type="stmt" count="1"/><line num="5" type="method" count="9"/>'));
    file_put_contents($two, $file('<line num="3" type="stmt" count="2"/><line num="4" type="stmt" count="0"/>'));

    ScopedCoverageReport::merge([$one, $two, "{$dir}/gone.xml"], "{$dir}/all.xml");
    $report = new ScopedCoverageReport('', 'Dirty', ['a/One.php']);

    ScopedCoverageReport::merge(["{$dir}/gone.xml"], "{$dir}/none.xml");

    expect($report->shortfalls("{$dir}/all.xml", 100))->toBe([])
        ->and($report->statementless("{$dir}/all.xml"))->toBe([])
        ->and(is_file("{$dir}/none.xml"))->toBeFalse();

    File::deleteDirectory($dir);
});
