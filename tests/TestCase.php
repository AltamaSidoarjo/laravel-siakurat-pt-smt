<?php

namespace Tests;

use Illuminate\Foundation\Testing\TestCase as BaseTestCase;
use Illuminate\Support\Facades\DB;
use RuntimeException;

abstract class TestCase extends BaseTestCase
{
    protected function setUp(): void
    {
        parent::setUp();

        $this->ensureIsolatedInMemoryDatabase();
    }

    /**
     * Enforce that tests can only run against an isolated in-memory SQLite database.
     */
    protected function ensureIsolatedInMemoryDatabase(): void
    {
        if (! $this->app->environment('testing')) {
            throw new RuntimeException('Pengujian hanya boleh dijalankan pada environment testing.');
        }

        $defaultConnection = config('database.default');
        $sqliteDatabase = config('database.connections.sqlite.database');

        if ($defaultConnection !== 'sqlite' || $sqliteDatabase !== ':memory:') {
            throw new RuntimeException(sprintf(
                'Pengujian dihentikan demi keamanan database: koneksi aktif [%s] (%s), wajib sqlite (:memory:).',
                (string) $defaultConnection,
                (string) $sqliteDatabase,
            ));
        }

        // Isolasi koneksi sekunder simrs agar tidak pernah menyentuh database SIMRS asli saat pengujian.
        DB::purge('simrs');
        config()->set('database.connections.simrs', [
            'driver' => 'sqlite',
            'database' => ':memory:',
            'prefix' => '',
            'foreign_key_constraints' => true,
        ]);
    }
}
