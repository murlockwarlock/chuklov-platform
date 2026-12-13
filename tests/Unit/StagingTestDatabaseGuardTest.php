<?php

namespace Tests\Unit;

use App\Providers\AppServiceProvider;
use LogicException;
use Tests\TestCase;

final class StagingTestDatabaseGuardTest extends TestCase
{
    public function test_it_refuses_tests_against_a_protected_staging_database(): void
    {
        config()->set('database.default', 'pgsql');
        config()->set('database.connections.pgsql.database', 'chuklov_staging');

        $this->expectException(LogicException::class);
        $this->expectExceptionMessage('protected staging database');

        (new AppServiceProvider(app()))->boot();
    }

    public function test_it_refuses_tests_against_a_protected_database_from_db_url(): void
    {
        config()->set('database.default', 'pgsql');
        config()->set('database.connections.pgsql.database', 'qa_pr95_guard');
        $previousDatabaseUrl = getenv('DB_URL');
        putenv('DB_URL=pgsql://localhost/chuklov_staging');

        try {
            $this->expectException(LogicException::class);
            $this->expectExceptionMessage('protected staging database');

            (new AppServiceProvider(app()))->boot();
        } finally {
            if ($previousDatabaseUrl === false) {
                putenv('DB_URL');
            } else {
                putenv("DB_URL={$previousDatabaseUrl}");
            }
        }
    }
}
