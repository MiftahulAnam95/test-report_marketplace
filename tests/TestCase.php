<?php

namespace Tests;

use Illuminate\Contracts\Console\Kernel;
use Illuminate\Foundation\Testing\TestCase as BaseTestCase;

abstract class TestCase extends BaseTestCase
{
    /** Output console tidak dimock agar migrate bisa menulis ke output asli. */
    public $mockConsoleOutput = false;

    protected function setUp(): void
    {
        parent::setUp();

        // Skema dari database/migrations dibuat ulang untuk database tes
        // (SQLite in-memory sesuai phpunit.xml, jadi tidak menyentuh MySQL).
        $this->app->make(Kernel::class)->call('migrate:fresh', ['--force' => true]);
    }
}
