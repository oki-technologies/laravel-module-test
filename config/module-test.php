<?php

declare(strict_types=1);

return [
    /*
    | `module:test --touched` compares the working tree with this git ref to
    | find the files a change touched. Left empty, it is `origin/HEAD`, or
    | `origin/main` where that is not set.
    */
    'touched_base' => env('MODULE_TEST_TOUCHED_BASE'),
];
