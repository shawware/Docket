<?php

// Copyright © 2026 shawware.com.au

declare(strict_types=1);

namespace Shawware\Docket\Tests\Storage;

use PHPUnit\Framework\TestCase;
use Shawware\Docket\Storage\MigrationRunner;

final class MigrationRunnerTest extends TestCase
{
    private \PDO $pdo;

    protected function setUp(): void
    {
        $dsn = getenv('TEST_DB_DSN') ?: 'mysql:host=127.0.0.1;dbname=docket_test;charset=utf8mb4';
        $user = getenv('TEST_DB_USER') ?: 'root';
        $pass = getenv('TEST_DB_PASS') ?: '';

        try {
            $this->pdo = new \PDO($dsn, $user, $pass, [
                \PDO::ATTR_ERRMODE => \PDO::ERRMODE_EXCEPTION,
            ]);
        } catch (\PDOException $e) {
            self::markTestSkipped('No test MySQL connection available: ' . $e->getMessage());
        }

        // Start from a clean slate so this test proves a fresh apply, not
        // just a no-op against tables another test already created.
        $this->pdo->exec('DROP TABLE IF EXISTS list_state');
        $this->pdo->exec('DROP TABLE IF EXISTS tasks');
        $this->pdo->exec('DROP TABLE IF EXISTS schema_migrations');
    }

    public function testRunCreatesBothTablesWithTheExpectedIndexes(): void
    {
        $runner = new MigrationRunner($this->pdo, __DIR__ . '/../../storage/migrations');
        $applied = $runner->run();

        $this->assertSame([
            '001_create_tasks.sql',
            '002_create_list_state.sql',
            '003_add_progress_statuses.sql',
            '004_convert_open_to_not_started.sql',
            '005_drop_open_status.sql',
            '006_add_paused_status.sql',
        ], $applied);

        $tables = $this->pdo->query('SHOW TABLES')->fetchAll(\PDO::FETCH_COLUMN);
        $this->assertContains('tasks', $tables);
        $this->assertContains('list_state', $tables);

        $indexes = $this->pdo->query(
            "SHOW INDEX FROM tasks WHERE Key_name = 'idx_tasks_channel_priority'"
        )->fetchAll(\PDO::FETCH_ASSOC);
        $this->assertNotEmpty($indexes, 'tasks.(channel_id, priority) must have an index');
    }

    public function testRunTwiceIsIdempotent(): void
    {
        $runner = new MigrationRunner($this->pdo, __DIR__ . '/../../storage/migrations');

        $firstRun = $runner->run();
        $secondRun = $runner->run();

        $this->assertSame([
            '001_create_tasks.sql',
            '002_create_list_state.sql',
            '003_add_progress_statuses.sql',
            '004_convert_open_to_not_started.sql',
            '005_drop_open_status.sql',
            '006_add_paused_status.sql',
        ], $firstRun);
        $this->assertSame([], $secondRun, 'a second run should apply nothing new');

        $count = (int) $this->pdo->query('SELECT COUNT(*) FROM schema_migrations')->fetchColumn();
        $this->assertSame(6, $count);
    }

    public function testRunConvertsExistingOpenRowsToNotStarted(): void
    {
        $oldDir = sys_get_temp_dir() . '/docket_migrations_' . uniqid('', true);
        mkdir($oldDir);
        $realDir = __DIR__ . '/../../storage/migrations';
        copy($realDir . '/001_create_tasks.sql', $oldDir . '/001_create_tasks.sql');
        copy($realDir . '/002_create_list_state.sql', $oldDir . '/002_create_list_state.sql');

        try {
            (new MigrationRunner($this->pdo, $oldDir))->run();
            $this->pdo->exec(
                "INSERT INTO tasks (channel_id, title, priority, status, created_by, created_at)
                 VALUES ('C1', 'Old open task', 1000, 'open', 'U1', '2026-01-01 00:00:00'),
                        ('C1', 'Old done task', 2000, 'done', 'U1', '2026-01-01 00:00:00')"
            );

            $applied = (new MigrationRunner($this->pdo, $realDir))->run();
        } finally {
            array_map('unlink', glob($oldDir . '/*.sql') ?: []);
            rmdir($oldDir);
        }

        $this->assertSame(
            [
                '003_add_progress_statuses.sql',
                '004_convert_open_to_not_started.sql',
                '005_drop_open_status.sql',
                '006_add_paused_status.sql',
            ],
            $applied
        );

        $statuses = $this->pdo
            ->query('SELECT title, status, started_at FROM tasks ORDER BY priority')
            ->fetchAll(\PDO::FETCH_ASSOC);

        $this->assertSame('not_started', $statuses[0]['status']);
        $this->assertNull($statuses[0]['started_at']);
        $this->assertSame('done', $statuses[1]['status']);
    }
}
