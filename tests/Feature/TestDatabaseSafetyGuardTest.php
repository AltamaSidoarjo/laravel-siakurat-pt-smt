<?php

namespace Tests\Feature;

use RuntimeException;
use Tests\TestCase;

class TestDatabaseSafetyGuardTest extends TestCase
{
    public function test_test_suite_runs_exclusively_on_isolated_in_memory_sqlite(): void
    {
        $this->assertTrue($this->app->environment('testing'));
        $this->assertSame('sqlite', config('database.default'));
        $this->assertSame(':memory:', config('database.connections.sqlite.database'));
        $this->assertSame('sqlite', config('database.connections.simrs.driver'));
        $this->assertSame(':memory:', config('database.connections.simrs.database'));
    }

    public function test_safety_guard_blocks_non_sqlite_default_connection(): void
    {
        $previousConnection = config('database.default');

        try {
            config()->set('database.default', 'mysql');

            $this->expectException(RuntimeException::class);
            $this->expectExceptionMessage('wajib sqlite (:memory:)');

            $this->ensureIsolatedInMemoryDatabase();
        } finally {
            config()->set('database.default', $previousConnection);
        }
    }

    public function test_safety_guard_blocks_file_backed_sqlite_database(): void
    {
        $previousDatabase = config('database.connections.sqlite.database');

        try {
            config()->set('database.connections.sqlite.database', database_path('database.sqlite'));

            $this->expectException(RuntimeException::class);
            $this->expectExceptionMessage('wajib sqlite (:memory:)');

            $this->ensureIsolatedInMemoryDatabase();
        } finally {
            config()->set('database.connections.sqlite.database', $previousDatabase);
        }
    }
}
