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
}
