<?php
declare(strict_types=1);

/**
 * This file is part of cakephp-database-backup.
 *
 * Licensed under The MIT License
 * For full copyright and license information, please see the LICENSE.txt
 * Redistributions of files must retain the above copyright notice.
 *
 * @copyright   Copyright (c) Mirko Pagliai
 * @link        https://github.com/mirko-pagliai/cakephp-database-backup
 * @license     https://opensource.org/licenses/mit-license.php MIT License
 */

namespace DatabaseBackup\Test\TestCase\Utility;

use Cake\Core\Configure;
use Cake\Core\Exception\CakeException;
use Cake\Datasource\ConnectionManager;
use Cake\Datasource\EntityInterface;
use Cake\ORM\Table;
use Cake\TestSuite\Fixture\FixtureStrategyInterface;
use Cake\TestSuite\Fixture\SchemaLoader;
use Cake\TestSuite\Fixture\TruncateStrategy;
use Cake\TestSuite\TestCase;
use DatabaseBackup\Executor\MariadbExecutor;
use DatabaseBackup\Executor\MysqlExecutor;
use DatabaseBackup\Executor\PostgresExecutor;
use DatabaseBackup\Executor\SqliteExecutor;
use DatabaseBackup\Utility\BackupExport;
use DatabaseBackup\Utility\BackupImport;
use PHPUnit\Framework\Attributes\CoversNothing;
use PHPUnit\Framework\Attributes\Test;
use PHPUnit\Framework\Attributes\TestWith;
use Symfony\Component\Process\Exception\ProcessFailedException;
use Symfony\Component\Process\Exception\ProcessTimedOutException;
use Symfony\Component\Process\ExecutableFinder;
use Stringable;

/**
 * BackupExportAndImportTest.
 *
 * This test is marked with the `#[CoversNothing]` tag because it does not have to guarantee coverage for the classes
 *  used, which is expected to be guaranteed by other tests.
 */
#[CoversNothing]
class BackupExportAndImportTest extends TestCase
{
    /**
     * Internal method.
     *
     * Gets all the records in a table and makes the values stringable (to simplify comparisons)
     *
     * @param \Cake\ORM\Table $Table
     * @return array<array<array-key, string>>
     */
    protected function getAllRecords(Table $Table): array
    {
        /** @var array<array<array-key, string>> */
        return $Table
            ->find()
            ->all()
            ->map(static fn(EntityInterface $record): array => array_map(
                callback: static fn(mixed $value): mixed => $value instanceof Stringable ? (string)$value : $value,
                array: $record->toArray(),
            ))
            ->toList();
    }

    /**
     * @inheritDoc
     */
    public static function tearDownAfterClass(): void
    {
        //Removes SQLite database
        if (file_exists(TMP . 'test.sq3')) {
            unlink(TMP . 'test.sq3');
        }
    }

    /**
     * @inheritDoc
     */
    protected function getFixtureStrategy(): FixtureStrategyInterface
    {
        //Fixtures are not truncated on teardown, because the tables may no longer exist after a failed import
        return new class extends TruncateStrategy {
            /**
             * @inheritDoc
             */
            public function teardownTest(): void
            {
            }
        };
    }

    /**
     * @inheritDoc
     */
    protected function setUp(): void
    {
        parent::setUp();

        /** @var string $targetDir */
        $targetDir = Configure::read('DatabaseBackup.target');

        /** @var list<string> $tmpFiles */
        $tmpFiles = glob("{$targetDir}*");
        foreach ($tmpFiles as $file) {
            unlink($file);
        }
    }

    /**
     * @inheritDoc
     */
    public function tearDown(): void
    {
        parent::tearDown();

        //Drops the connection set by the test
        ConnectionManager::drop('test');
    }

    /**
     * @param string $driver The name of the driver, which is also the suffix of the `db_dsn_*` variable
     * @param class-string $expectedExecutor
     * @param string $filename The compression is derived from its extension
     * @return void
     * @link \DatabaseBackup\Utility\BackupExport::export()
     * @link \DatabaseBackup\Utility\BackupImport::import()
     */
    #[Test]
    #[TestWith(['mariadb', MariadbExecutor::class, 'test.sql'])]
    #[TestWith(['mariadb', MariadbExecutor::class, 'test.sql.gz'])]
    #[TestWith(['mariadb', MariadbExecutor::class, 'test.sql.bz2'])]
    #[TestWith(['mysql', MysqlExecutor::class, 'test.sql'])]
    #[TestWith(['mysql', MysqlExecutor::class, 'test.sql.gz'])]
    #[TestWith(['mysql', MysqlExecutor::class, 'test.sql.bz2'])]
    #[TestWith(['pgsql', PostgresExecutor::class, 'test.sql'])]
    #[TestWith(['pgsql', PostgresExecutor::class, 'test.sql.gz'])]
    #[TestWith(['pgsql', PostgresExecutor::class, 'test.sql.bz2'])]
    #[TestWith(['sqlite', SqliteExecutor::class, 'test.sql'])]
    #[TestWith(['sqlite', SqliteExecutor::class, 'test.sql.gz'])]
    #[TestWith(['sqlite', SqliteExecutor::class, 'test.sql.bz2'])]
    public function testExportAndImport(string $driver, string $expectedExecutor, string $filename): void
    {
        // MariaDB uses the `pdo_mysql` extension too
        $extension = $driver === 'mariadb' ? 'mysql' : $driver;
        if (!extension_loaded("pdo_{$extension}")) {
            $this->fail("The `pdo_{$extension}` extension is not available");
        }

        if (in_array($driver, ['mariadb', 'mysql'], true)) {
            //If some binaries are missing, sets the aliases of the other client
            $aliases = match ($driver) {
                'mariadb' => ['mariadb-dump' => 'mysqldump', 'mariadb' => 'mysql'],
                default => ['mysqldump' => 'mariadb-dump', 'mysql' => 'mariadb'],
            };

            $ExecutableFinder = new ExecutableFinder();
            foreach ($aliases as $binary => $alias) {
                if ($ExecutableFinder->find($binary)) {
                    continue;
                }

                Configure::write("DatabaseBackup.binaries.{$binary}", $ExecutableFinder->find($alias));
            }
        }

        //The MariaDB client (used by the plugin) does not trust the self-signed certificate generated by MySQL 8.4
        if ($driver === 'mysql') {
            foreach (['export', 'import'] as $operation) {
                /** @var string $command */
                $command = Configure::read("DatabaseBackup.Mysql.{$operation}");

                Configure::write(
                    "DatabaseBackup.Mysql.{$operation}",
                    str_replace('"${:DB_NAME}"', '--skip-ssl-verify-server-cert "${:DB_NAME}"', $command),
                );
            }
        }

        /**
         * Sets the connection and load the schema.
         *
         * The settings for database connections are defined in the bootstrap file and may have been overridden before
         *  testing by exporting the affected variable.
         *
         * @see tests/bootstrap.php
         */
        ConnectionManager::setConfig('test', ['url' => getenv("db_dsn_{$driver}")]);
        $loader = new SchemaLoader();
        /** @see /tests/schema.php */
        $loader->loadInternalFile(ROOT . 'tests' . DS . 'schema.php');

        //Sets the fixtures and fetches tables
        $this->fixtures = ['core.Articles', 'core.Comments'];
        $this->setupFixtures();
        $ArticlesTable = $this->fetchTable('Articles');
        $CommentsTable = $this->fetchTable('Comments');

        //Gets the initial data
        $initialArticles = $this->getAllRecords($ArticlesTable);
        $initialComments = $this->getAllRecords($CommentsTable);

        /** @var string $targetDir */
        $targetDir = Configure::read('DatabaseBackup.target');

        /**
         * Exports
         */
        $BackupExport = new BackupExport(Connection: ConnectionManager::get('test'));

        $result = $BackupExport
            ->filename($filename)
            ->export();

        $this->assertSame($expectedExecutor, $BackupExport->Executor::class);
        $this->assertSame($targetDir . $filename, $result);
        $this->assertFileExists($result);

        /**
         * Deletes all records and asserts both tables are now empty.
         *
         * This allows us to exclude a possible false positive.
         */
        $ArticlesTable->deleteAll(conditions: ['id >=' => 1]);
        $CommentsTable->deleteAll(conditions: ['id >=' => 1]);
        $this->assertEmpty($this->getAllRecords($ArticlesTable));
        $this->assertEmpty($this->getAllRecords($CommentsTable));

        /**
         * Imports
         */
        $BackupImport = new BackupImport(Connection: ConnectionManager::get('test'));

        $result = $BackupImport
            ->filename($result)
            ->import();

        $this->assertSame($expectedExecutor, $BackupImport->Executor::class);
        $this->assertSame($targetDir . $filename, $result);

        /**
         * Gets the final data.
         *
         * Asserts the initial data and the final data are equal.
         */
        $finalArticles = $this->getAllRecords($ArticlesTable);
        $finalComments = $this->getAllRecords($CommentsTable);

        $this->assertSame($initialArticles, $finalArticles);
        $this->assertSame($initialComments, $finalComments);
    }

    /**
     * Tests that a failed import leaves the SQLite database untouched.
     *
     * Whatever the reason of the failure, the tables and the records that existed before the import must still be
     *  there after the exception.
     *
     * @param string $filename The name of the backup, in `tests/test_app/backups`
     * @param array<string, string|null> $config The configuration to set before the import (`null` unsets the key)
     * @param int $timeout
     * @param class-string<\Throwable> $expectedException
     * @return void
     * @link \DatabaseBackup\Utility\BackupImport::import()
     */
    #[Test]
    #[TestWith(['invalid-statement.sql', [], 60, ProcessFailedException::class])]
    #[TestWith(['invalid-statement.sql', ['DatabaseBackup.Sqlite.import' => null], 60, CakeException::class])]
    #[TestWith([
        'invalid-statement.sql',
        ['DatabaseBackup.Sqlite.import' => 'sleep 5 && "${:BINARY}" "${:DB_NAME}"'],
        1,
        ProcessTimedOutException::class,
    ])]
    public function testImportFailureLeavesSqliteDatabaseUntouched(
        string $filename,
        array $config,
        int $timeout,
        string $expectedException,
    ): void {
        if (!extension_loaded('pdo_sqlite')) {
            $this->fail('The `pdo_sqlite` extension is not available');
        }

        ConnectionManager::setConfig('test', ['url' => getenv('db_dsn_sqlite')]);
        $loader = new SchemaLoader();
        /** @see /tests/schema.php */
        $loader->loadInternalFile(ROOT . 'tests' . DS . 'schema.php');

        //Sets the fixtures and fetches tables
        $this->fixtures = ['core.Articles', 'core.Comments'];
        $this->setupFixtures();
        $ArticlesTable = $this->fetchTable('Articles');

        //Gets the initial data
        /** @var \Cake\Database\Connection $Connection */
        $Connection = ConnectionManager::get('test');
        $initialTables = $Connection->getSchemaCollection()->listTables();
        $initialArticles = $this->getAllRecords($ArticlesTable);

        Configure::write($config);

        $BackupImport = new BackupImport(Connection: $Connection);
        $BackupImport->timeout = $timeout;
        $BackupImport->filename = ROOT . 'tests' . DS . 'test_app' . DS . 'backups' . DS . $filename;

        $this->expectException($expectedException);

        try {
            $BackupImport->import();
        } finally {
            $this->assertSame($initialTables, $Connection->getSchemaCollection()->listTables());
            $this->assertSame($initialArticles, $this->getAllRecords($ArticlesTable));
        }
    }
}
