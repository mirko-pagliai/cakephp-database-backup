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

use App\Database\FakeConnection;
use App\Executor\FakeExecutor;
use Cake\Core\Configure;
use Cake\Event\EventInterface;
use Cake\Event\EventList;
use Cake\TestSuite\TestCase;
use DatabaseBackup\Compression;
use DatabaseBackup\Utility\BackupExport;
use Error;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\Attributes\Test;
use PHPUnit\Framework\Attributes\TestWith;
use ReflectionClass;
use Symfony\Component\Filesystem\Exception\IOException;
use Symfony\Component\Process\Process;
use ValueError;

/**
 * BackupExportTest.
 */
#[CoversClass(BackupExport::class)]
class BackupExportTest extends TestCase
{
    protected BackupExport $BackupExport;

    /**
     * @inheritDoc
     */
    public function setUp(): void
    {
        parent::setUp();

        $this->BackupExport = new BackupExport(Connection: new FakeConnection());

        $this->BackupExport->Executor = new class extends FakeExecutor {
            public function runProcess(string $filename, int $timeout = 60): Process
            {
                return new ReflectionClass(Process::class)->newInstanceWithoutConstructor();
            }
        };

        /** @var \Cake\Event\EventManager $EventManager */
        $EventManager = $this->BackupExport->Executor->getEventManager();
        $EventManager->setEventList(new EventList());
    }

    /**
     * @link \DatabaseBackup\Utility\BackupExport::$compression
     */
    #[Test]
    #[TestWith([Compression::None, Compression::None])]
    #[TestWith([Compression::Gzip, Compression::Gzip])]
    #[TestWith([Compression::Bzip2, Compression::Bzip2])]
    #[TestWith([Compression::Gzip, 'Gzip'])]
    #[TestWith([Compression::Gzip, 'gzip'])]
    #[TestWith([Compression::None, null])]
    public function testCompressionProperty(Compression $ExpectedCompression, Compression|string|null $Compression): void
    {
        //This is the expected default value
        $this->assertSame(Compression::None, $this->BackupExport->compression);

        $this->BackupExport->compression = $Compression;

        $this->assertSame($ExpectedCompression, $this->BackupExport->compression);
    }

    /**
     * @link \DatabaseBackup\Utility\BackupExport::$compression
     */
    #[Test]
    #[TestWith([true])]
    #[TestWith(['invalidCompression'])]
    public function testCompressionPropertyWithInvalidValue(string|bool $invalidCompression): void
    {
        $this->expectException(Error::class);
        // @phpstan-ignore assign.propertyType
        $this->BackupExport->compression = $invalidCompression;
    }

    /**
     * Tests for the `$filename` property, with absolute and relative paths.
     *
     * @link \DatabaseBackup\Utility\BackupExport::$filename
     */
    #[Test]
    #[TestWith([TMP . 'backups' . DS . 'backup.sql', Compression::None, 'backup.sql'])]
    #[TestWith([TMP . 'backup.sql', Compression::None, TMP . 'backup.sql'])]
    #[TestWith([TMP . 'backup.sql.gz', Compression::Gzip, TMP . 'backup.sql.gz'])]
    #[TestWith([TMP . 'backup.sql.bz2', Compression::Bzip2, TMP . 'backup.sql.bz2'])]
    public function testFilenameProperty(string $expectedFilename, Compression $ExpectedCompression, string $filename): void
    {
        $this->BackupExport->filename = $filename;

        $this->assertSame($expectedFilename, $this->BackupExport->filename);

        //By setting the filename, the compression is also set
        $this->assertSame($ExpectedCompression, $this->BackupExport->compression);
    }

    /**
     * @link \DatabaseBackup\Utility\BackupExport::$filename
     */
    #[Test]
    #[TestWith([TMP . 'my_file_{$HOSTNAME}.sql', TMP . 'my_file_my_hostname.sql'])]
    #[TestWith([TMP . 'my_file_{$DATABASE}.sql', TMP . 'my_file_my_database.sql'])]
    public function testFilenamePropertyWithPatterns(string $filename, string $expectedFilename): void
    {
        $this->BackupExport->filename = $filename;
        $this->assertSame($expectedFilename, $this->BackupExport->filename);
    }

    /**
     * @link \DatabaseBackup\Utility\BackupExport::$filename
     */
    #[Test]
    #[TestWith(['{$DATETIME}', '/my_file_\d{14}\.sql$/'])]
    #[TestWith(['{$TIMESTAMP}', '/my_file_\d{10}\.sql$/'])]
    public function testFilenamePropertyWithTimePatterns(string $pattern, string $expectedFilename): void
    {
        $this->BackupExport->filename = TMP . "my_file_{$pattern}.sql";
        $this->assertMatchesRegularExpression($expectedFilename, $this->BackupExport->filename);
    }

    /**
     * Tests that the `{$DATABASE}` pattern is replaced only by the database name.
     *
     * With SQLite, the `database` key of the connection is the full path of the database file, but the pattern must be
     * replaced only by the file name, without path and extension (this is how it worked in the `2.15.x` branch).
     *
     * @link \DatabaseBackup\Utility\BackupExport::$filename
     */
    #[Test]
    #[TestWith(['my_database'])]
    #[TestWith([TMP . 'my_database.sq3'])]
    #[TestWith([TMP . 'my_database.sqlite'])]
    public function testFilenamePropertyWithDatabasePattern(string $database): void
    {
        $BackupExport = new BackupExport(Connection: new FakeConnection(['database' => $database]));

        $BackupExport->filename = TMP . 'my_file_{$DATABASE}.sql';

        $this->assertSame(TMP . 'my_file_my_database.sql', $BackupExport->filename);
    }

    /**
     * Tests that an empty filename resets the `$filename` property.
     *
     * @link \DatabaseBackup\Utility\BackupExport::$filename
     */
    #[Test]
    public function testFilenamePropertyWithEmptyString(): void
    {
        $this->BackupExport->filename = TMP . 'backup.sql';
        $this->assertSame(TMP . 'backup.sql', $this->BackupExport->filename);

        $this->BackupExport->filename = '';
        $this->assertSame('', $this->BackupExport->filename);
    }

    /**
     * @link \DatabaseBackup\Utility\BackupExport::$filename
     */
    #[Test]
    public function testFilenamePropertyWithNoWritableTarget(): void
    {
        $this->expectException(IOException::class);
        $this->expectExceptionMessageIs('File or directory `/noExistingDir` is not writable');
        $this->BackupExport->filename = '/noExistingDir/backup.sql';
    }

    /**
     * @link \DatabaseBackup\Utility\BackupExport::$filename
     */
    #[Test]
    public function testFilenamePropertyWithFileAlreadyExists(): void
    {
        $this->expectException(IOException::class);
        $this->expectExceptionMessageIs('File `' . __FILE__ . '` already exists');
        $this->BackupExport->filename = __FILE__;
    }

    /**
     * @link \DatabaseBackup\Utility\BackupExport::$filename
     */
    #[Test]
    public function testFilenamePropertyWithInvalidFilenameAndCompression(): void
    {
        $this->expectException(ValueError::class);
        $this->expectExceptionMessageIs(
            'No valid `' . Compression::class . '` value was found for filename `' . TMP . 'backup.txt`',
        );
        $this->BackupExport->filename = TMP . 'backup.txt';
    }

    /**
     * @link \DatabaseBackup\Utility\BackupExport::__call()
     */
    #[Test]
    public function testCallMagicMethod(): void
    {
        $result = $this->BackupExport->filename(TMP . 'backup.sql');
        $this->assertInstanceOf(BackupExport::class, $result);
        $this->assertSame(TMP . 'backup.sql', $this->BackupExport->filename);

        $result = $this->BackupExport->compression(Compression::Gzip);
        $this->assertInstanceOf(BackupExport::class, $result);
        $this->assertSame(Compression::Gzip, $this->BackupExport->compression);

        $result = $this->BackupExport->timeout(120);
        $this->assertInstanceOf(BackupExport::class, $result);
        $this->assertSame(120, $this->BackupExport->timeout);
    }

    /**
     * Tests for the `export()` method, without calls to the `filename()` and `compression()` methods.
     *
     * @link \DatabaseBackup\Utility\BackupExport::export()
     */
    #[Test]
    public function testExport(): void
    {
        $result = (string)$this->BackupExport->export();

        /** @var non-empty-string $targetDir */
        $targetDir = Configure::read('DatabaseBackup.target');
        $this->assertStringStartsWith($targetDir, $result);
        $this->assertMatchesRegularExpression('/backup_my_database_\d{14}\.sql$/', $result);

        /** @var \Cake\Event\EventManager $EventManager */
        $EventManager = $this->BackupExport->Executor->getEventManager();
        $this->assertEventFired('Backup.beforeExport', $EventManager);
        $this->assertEventFiredWith('Backup.beforeExport', 'filename', $result, $EventManager);
        $this->assertEventFired('Backup.afterExport', $EventManager);
    }

    /**
     * Tests for the `export()` method, with a call to the `compression()` method.
     *
     * @link \DatabaseBackup\Utility\BackupExport::export()
     */
    #[Test]
    public function testExportWithCompression(): void
    {
        $result = (string)$this->BackupExport
            ->compression(Compression::Bzip2)
            ->export();

        /** @var non-empty-string $targetDir */
        $targetDir = Configure::read('DatabaseBackup.target');
        $this->assertStringStartsWith($targetDir, $result);
        $this->assertMatchesRegularExpression('/backup_my_database_\d{14}\.sql\.bz2$/', $result);

        /** @var \Cake\Event\EventManager $EventManager */
        $EventManager = $this->BackupExport->Executor->getEventManager();
        $this->assertEventFired('Backup.beforeExport', $EventManager);
        $this->assertEventFired('Backup.afterExport', $EventManager);
    }

    /**
     * Tests for the `export()` method, with a call to the `filename()` method and using relative and absolute paths.
     *
     * @link \DatabaseBackup\Utility\BackupExport::export()
     */
    #[Test]
    #[TestWith([TMP . 'backups' . DS . 'backup.sql.gz', 'backup.sql.gz'])]
    #[TestWith([TMP . 'backup.sql.gz', TMP . 'backup.sql.gz'])]
    public function testExportWithFilename(string $expectedFilename, string $filename): void
    {
        $result = $this->BackupExport
            ->filename($filename)
            ->export();

        $this->assertSame($expectedFilename, $result);

        /** @var \Cake\Event\EventManager $EventManager */
        $EventManager = $this->BackupExport->Executor->getEventManager();
        $this->assertEventFired('Backup.beforeExport', $EventManager);
        $this->assertEventFiredWith('Backup.beforeExport', 'filename', $expectedFilename, $EventManager);
        $this->assertEventFired('Backup.afterExport', $EventManager);
    }

    /**
     * Tests for the `export()` method, called twice on the same instance.
     *
     * After the first call the filename is reset, so the second call must generate a new filename and must not reuse
     * (and overwrite) the previous one.
     *
     * @link \DatabaseBackup\Utility\BackupExport::export()
     */
    #[Test]
    public function testExportCalledTwice(): void
    {
        $firstResult = $this->BackupExport
            ->filename(TMP . 'backup.sql')
            ->export();

        $this->assertSame(TMP . 'backup.sql', $firstResult);

        $secondResult = (string)$this->BackupExport->export();

        $this->assertMatchesRegularExpression('/backup_my_database_\d{14}\.sql$/', $secondResult);
    }

    /**
     * The `Backup.beforeExport` event carries the `filename` data, which is the same passed to `runProcess()`, both
     * with a custom filename and with the default one (generated by `export()`).
     *
     * @link \DatabaseBackup\Utility\BackupExport::export()
     */
    #[Test]
    #[TestWith([TMP . 'backup.sql'])]
    #[TestWith([''])]
    public function testExportBeforeExportEventData(string $filename): void
    {
        $Executor = new class extends FakeExecutor {
            public mixed $eventData = null;

            public string $filename = '';

            public function beforeExport(EventInterface $Event): void
            {
                $this->eventData = $Event->getData();
            }

            public function runProcess(string $filename, int $timeout = 60): Process
            {
                $this->filename = $filename;

                return new ReflectionClass(Process::class)->newInstanceWithoutConstructor();
            }
        };

        $this->BackupExport->Executor = $Executor;

        $result = $this->BackupExport
            ->filename($filename)
            ->export();

        $this->assertSame(['filename' => $result], $Executor->eventData);
        $this->assertSame($result, $Executor->filename);
    }

    /**
     * @link \DatabaseBackup\Utility\BackupExport::export()
     */
    #[Test]
    public function testExportWithTimeoutFromConfiguration(): void
    {
        Configure::write('DatabaseBackup.processTimeout', 45);

        $Executor = new class extends FakeExecutor {
            public string $filename = '';

            public int $timeout = 0;

            public function runProcess(string $filename, int $timeout = 60): Process
            {
                $this->filename = $filename;
                $this->timeout = $timeout;

                return new ReflectionClass(Process::class)->newInstanceWithoutConstructor();
            }
        };

        $this->BackupExport->Executor = $Executor;

        $this->BackupExport
            ->filename(TMP . 'backup.sql')
            ->export();

        $this->assertSame(TMP . 'backup.sql', $Executor->filename);
        $this->assertSame(45, $Executor->timeout);
    }

    /**
     * Tests for the `export()` method.
     * `export()` is stopped by the `Backup.beforeExport` event (implemented by the `Executor` class).
     *
     * @link \DatabaseBackup\Utility\BackupExport::export()
     */
    #[Test]
    public function testExportStoppedByBeforeExport(): void
    {
        $this->BackupExport->Executor = new class extends FakeExecutor
        {
            public function beforeExport(EventInterface $Event): void
            {
                $Event->stopPropagation();
            }
        };

        $result = $this->BackupExport->export();
        $this->assertFalse($result);
    }
}
