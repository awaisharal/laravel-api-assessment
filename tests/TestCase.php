<?php

namespace Tests;

use Illuminate\Foundation\Testing\TestCase as BaseTestCase;

abstract class TestCase extends BaseTestCase
{
    use CreatesApplication;

    protected function setUp(): void
    {
        parent::setUp();

        // Set up test environment
        config(['database.default' => 'testing']);

        // Disable query log by default to improve test performance
        \Illuminate\Support\Facades\DB::disableQueryLog();
    }
}
