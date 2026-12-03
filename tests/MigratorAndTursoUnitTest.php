<?php

declare(strict_types=1);

namespace MedCount\Tests;

use InvalidArgumentException;
use MedCount\Database\Migrator;
use MedCount\Database\TursoHttpConnection;

final class MigratorAndTursoUnitTest extends TestCase
{
    public function testMigratorIsIdempotentAndSplitsStatementsCleanly(): void
    {
        $migrator = new Migrator($this->db, dirname(__DIR__) . '/migrations', $this->clock);

        // Already migrated in setUp(), running again applies 0 migrations.
        self::assertSame([], $migrator->migrate());

        $stmts = Migrator::splitStatements("-- comment;\nCREATE TABLE a (id INT); /* block; */ INSERT INTO a VALUES ('x;y');");
        self::assertCount(2, $stmts);
        self::assertSame('CREATE TABLE a (id INT)', $stmts[0]);
        self::assertSame("INSERT INTO a VALUES ('x;y')", $stmts[1]);
    }

    public function testTursoHttpConnectionRejectsEmptyOrInvalidUrls(): void
    {
        $this->expectException(InvalidArgumentException::class);
        new TursoHttpConnection('', 'tok');
    }

    public function testTursoHttpConnectionRejectsUnsupportedScheme(): void
    {
        $this->expectException(InvalidArgumentException::class);
        new TursoHttpConnection('sqlite:///tmp/local.db', '');
    }
}
