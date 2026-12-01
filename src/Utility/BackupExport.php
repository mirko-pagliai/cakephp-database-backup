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

namespace DatabaseBackup\Utility;

use Cake\Datasource\ConnectionInterface;
use Cake\I18n\DateTime;
use DatabaseBackup\Compression;
use DatabaseBackup\OperationType;
use Symfony\Component\Filesystem\Exception\IOException;
use Symfony\Component\Filesystem\Filesystem;
use function Cake\I18n\__d;

/**
 * Utility to export databases.
 *
 * @method \DatabaseBackup\Utility\BackupExport compression(\DatabaseBackup\Compression|string|null $compression)
 */
class BackupExport extends Utility
{
    /**
     * The compression of the backup.
     *
     * It can be set with a `Compression` case or with its name (for example `gzip`); `null` or an empty string means no
     * compression. It is used to build the default filename. Setting the filename overrides it, according to the
     * extension of the filename.
     *
     * @since 3.0.0
     */
    public Compression $compression = Compression::None {
        set (Compression|string|null $compression) {
            if (!$compression instanceof Compression) {
                $compression = $compression ? Compression::{ucfirst($compression)} : Compression::None;
            }

            $this->compression = $compression;
        }
    }

    /**
     * The filename of the backup.
     *
     * The filename patterns are replaced and the path is made absolute. Setting a filename that already exists, or in
     * a directory that is not writable, throws an `IOException`. An empty string resets the property, so the next
     * `export()` call generates a new filename.
     *
     * @since 3.0.0
     */
    public string $filename = '' {
        set(string $filename) {
            // An empty filename resets the property so that the next call of `export()` generates a new filename
            if ($filename === '') {
                $this->filename = '';

                return;
            }

            $filename = $this->replaceFilenamePatterns($filename);
            $filename = $this->makeAbsolutePath($filename);

            if (new Filesystem()->exists($filename)) {
                throw new IOException(__d('database_backup', 'File `{0}` already exists', $filename));
            }

            $targetDir = dirname($filename);
            if (!is_writable($targetDir)) {
                throw new IOException(__d(
                    'database_backup',
                    'File or directory `{0}` is not writable',
                    $targetDir,
                ));
            }

            //Sets the compression
            $this->compression = Compression::fromFilename($filename);

            $this->filename = $filename;
        }
    }

    /**
     * Internal method to replace filename patterns.
     *
     * @param string $filename
     * @return string
     */
    protected function replaceFilenamePatterns(string $filename): string
    {
        /** @var array{database: string, host?: string|null} $config */
        $config = $this->Connection->config();

        return str_replace(
            search: ['{$DATABASE}', '{$DATETIME}', '{$HOSTNAME}', '{$TIMESTAMP}'],
            replace: [
                pathinfo($config['database'], PATHINFO_FILENAME),
                new DateTime()->format('YmdHis'),
                str_replace(
                    search: ['127.0.0.1', '::1'],
                    replace: 'localhost',
                    subject: $config['host'] ?? 'localhost',
                ),
                (string)time(),
            ],
            subject: $filename,
        );
    }

    /**
     * Constructor.
     *
     * @param \Cake\Datasource\ConnectionInterface|string $Connection
     */
    public function __construct(ConnectionInterface|string $Connection = '')
    {
        parent::__construct(OperationType: OperationType::Export, Connection: $Connection);
    }

    /**
     * Exports the database.
     *
     * When exporting, this method will trigger these events (implemented by the `Executor` class):
     * - `Backup.beforeExport`: will be triggered before export. The event data contains `filename`, the absolute path
     *     of the backup to export (the same passed to `Executor::runProcess()`);
     * - `Backup.afterExport`: will be triggered after export.
     *
     * @return string|false Filename path on success or `false` if the `Backup.beforeExport` event is stopped
     * @see \DatabaseBackup\Executor\Executor::beforeExport()
     * @see \DatabaseBackup\Executor\Executor::afterExport()
     */
    public function export(): string|false
    {
        if ($this->filename === '') {
            $this->filename = 'backup_{$DATABASE}_{$DATETIME}.' . $this->compression->value;
        }

        // Gets the filename and resets the property, so that the next call of this method will not reuse it
        $filename = $this->filename;
        $this->filename = '';

        //Dispatches the `Backup.beforeExport` event implemented by the `Executor` class
        $BeforeExport = $this->Executor->dispatchEvent('Backup.beforeExport', compact('filename'));
        if ($BeforeExport->isStopped()) {
            return false;
        }

        $this->Executor->runProcess(filename: $filename, timeout: $this->timeout);

        //Dispatches the `Backup.afterExport` event implemented by the `Executor` class
        $this->Executor->dispatchEvent('Backup.afterExport');

        return $filename;
    }
}
