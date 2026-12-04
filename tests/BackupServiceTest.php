<?php

declare(strict_types=1);

namespace Blogme\Tests;

use Blogme\Core\Database;
use Blogme\Services\BackupService;
use DateTimeImmutable;
use PHPUnit\Framework\TestCase;
use ZipArchive;

final class BackupServiceTest extends TestCase
{
    private string $root;
    private string $dbPath;
    private Database $db;
    private BackupService $service;

    protected function setUp(): void
    {
        $suffix = uniqid('', true);
        $this->root = sys_get_temp_dir() . '/blogme_backup_root_' . $suffix;
        // 与真实项目布局一致：db.sqlite 位于 root 目录下，恢复的原子替换目标即此处。
        $this->dbPath = $this->root . '/db.sqlite';
        mkdir($this->root, 0755, true);
        mkdir($this->root . '/data', 0755, true);
        file_put_contents($this->root . '/config.json', '{"name":"Test Blog"}');

        $this->db = new Database($this->dbPath);
        $this->db->migrate();
        $this->db->pdo()->exec(
            "INSERT INTO users (id, email, nickname, password, bio, created_at) "
            . "VALUES ('u1', 'a@example.com', 'alice', 'hash', '', 1700000000)"
        );

        $this->service = new BackupService($this->root, $this->db);
    }

    protected function tearDown(): void
    {
        // 释放 PDO 对 db.sqlite 的持有，避免 Windows 下删除时文件被锁定
        $this->db->close();
        $this->deleteDirectory($this->root);
    }

    public function testCreateWritesZipWithDatabaseAndConfig(): void
    {
        $now = new DateTimeImmutable('2026-12-04 10:39:45');
        $result = $this->service->create($now);

        self::assertSame('db_backup_20261204103945.zip', $result['Filename']);
        self::assertSame($now->getTimestamp(), $result['CreatedAt']);
        self::assertGreaterThan(0, $result['Size']);
        self::assertFileExists($this->root . '/data/db_backup_20261204103945.zip');

        $zip = new ZipArchive();
        self::assertTrue($zip->open($this->root . '/data/db_backup_20261204103945.zip'));
        self::assertSame(2, $zip->numFiles);
        self::assertNotFalse($zip->getFromName('config.json'));
        self::assertSame('{"name":"Test Blog"}', $zip->getFromName('config.json'));
        $snapshot = $zip->getFromName('db.sqlite');
        self::assertIsString($snapshot);
        self::assertGreaterThan(0, strlen($snapshot));
        $zip->close();

        // 快照中的用户数据完整，且与源库文件隔离
        $snapshotPath = $this->root . '/data/_assert_snapshot.sqlite';
        file_put_contents($snapshotPath, $snapshot);
        $snapshotDb = new Database($snapshotPath);
        $row = $snapshotDb->pdo()->query('SELECT nickname FROM users WHERE id = \'u1\'')->fetch();
        self::assertSame('alice', $row['nickname']);
        unset($snapshotDb);
        @unlink($snapshotPath);
    }

    public function testCreateAvoidsFilenameCollisionWithinSameSecond(): void
    {
        $now = new DateTimeImmutable('2026-12-04 10:39:45');
        $first = $this->service->create($now);
        $second = $this->service->create($now);
        $third = $this->service->create($now);

        self::assertSame('db_backup_20261204103945.zip', $first['Filename']);
        self::assertSame('db_backup_20261204103946.zip', $second['Filename']);
        self::assertSame('db_backup_20261204103947.zip', $third['Filename']);
    }

    public function testListOrdersByCreatedAtDescending(): void
    {
        $this->service->create(new DateTimeImmutable('2026-12-01 08:00:00'));
        $this->service->create(new DateTimeImmutable('2026-12-03 08:00:00'));
        $this->service->create(new DateTimeImmutable('2026-12-02 08:00:00'));

        $filenames = array_column($this->service->list(), 'Filename');
        self::assertSame([
            'db_backup_20261203080000.zip',
            'db_backup_20261202080000.zip',
            'db_backup_20261201080000.zip',
        ], $filenames);
    }

    public function testCreateDoesNotAutoDeleteOldBackups(): void
    {
        for ($day = 1; $day <= 12; $day++) {
            $this->service->create(new DateTimeImmutable(sprintf('2026-12-%02d 08:00:00', $day)));
        }

        $list = $this->service->list();
        self::assertCount(12, $list);
        self::assertFileExists($this->root . '/data/db_backup_20261201080000.zip');
        self::assertFileExists($this->root . '/data/db_backup_20261212080000.zip');
    }

    public function testDeleteRemovesBackupByName(): void
    {
        $this->service->create(new DateTimeImmutable('2026-12-04 10:39:45'));
        $this->service->create(new DateTimeImmutable('2026-12-04 10:40:45'));

        self::assertTrue($this->service->delete('db_backup_20261204103945.zip'));
        self::assertFileDoesNotExist($this->root . '/data/db_backup_20261204103945.zip');

        $filenames = array_column($this->service->list(), 'Filename');
        self::assertSame(['db_backup_20261204104045.zip'], $filenames);
    }

    public function testDeleteRejectsInvalidAndTraversalNames(): void
    {
        $this->service->create(new DateTimeImmutable('2026-12-04 10:39:45'));

        self::assertFalse($this->service->delete('../../db.sqlite'));
        self::assertFalse($this->service->delete('db_backup_20261204103945.zip/../db.sqlite'));
        self::assertFalse($this->service->delete('db_backup_99999999999999.zip'));
        self::assertFalse($this->service->delete('db_backup_20261204103945.txt'));
        self::assertFalse($this->service->delete('db_backup_20261204103946.zip'));
        self::assertFileExists($this->root . '/data/db_backup_20261204103945.zip');
    }

    public function testResolveDownloadPathRejectsInvalidAndTraversalNames(): void
    {
        $this->service->create(new DateTimeImmutable('2026-12-04 10:39:45'));

        self::assertNull($this->service->resolveDownloadPath('../../db.sqlite'));
        self::assertNull($this->service->resolveDownloadPath('db_backup_20261204103945.zip/../db.sqlite'));
        self::assertNull($this->service->resolveDownloadPath('db_backup_99999999999999.zip'));
        self::assertNull($this->service->resolveDownloadPath('db_backup_20261204103945.txt'));

        $valid = $this->service->resolveDownloadPath('db_backup_20261204103945.zip');
        self::assertSame(realpath($this->root . '/data/db_backup_20261204103945.zip'), $valid);
    }

    public function testCreateLeavesNoTemporarySnapshot(): void
    {
        $this->service->create(new DateTimeImmutable('2026-12-04 10:39:45'));

        $items = array_values(array_diff(scandir($this->root . '/data') ?: [], ['.', '..']));
        self::assertSame(['db_backup_20261204103945.zip'], $items);
    }

    public function testListMarksRestorePointsWithKind(): void
    {
        $this->service->create(new DateTimeImmutable('2026-12-01 08:00:00'), 'manual');
        $this->service->create(new DateTimeImmutable('2026-12-02 08:00:00'), 'restorepoint');

        $list = $this->service->list();
        self::assertCount(2, $list);
        $byName = [];
        foreach ($list as $item) {
            $byName[$item['Filename']] = $item['Kind'];
        }
        self::assertSame('manual', $byName['db_backup_20261201080000.zip']);
        self::assertSame('restorepoint', $byName['db_restorepoint_20261202080000.zip']);
    }

    public function testRestorePointIsListableDownloadableAndDeletable(): void
    {
        $this->service->create(new DateTimeImmutable('2026-12-02 08:00:00'), 'restorepoint');

        $point = 'db_restorepoint_20261202080000.zip';
        self::assertNotNull($this->service->resolveDownloadPath($point));
        self::assertTrue($this->service->delete($point));
        self::assertFileDoesNotExist($this->root . '/data/' . $point);
    }

    public function testRestoreOverwritesDatabaseAndConfigAndCreatesRollbackPoint(): void
    {
        // 初始库：alice + config v1，创建一份“旧状态”备份
        $old = $this->service->create(new DateTimeImmutable('2026-12-01 08:00:00'));

        // 变更当前库：把 alice 改名为 bob，config 改为 v2
        $this->db->pdo()->exec("UPDATE users SET nickname = 'bob' WHERE id = 'u1'");
        file_put_contents($this->root . '/config.json', '{"name":"New Blog"}');

        $result = $this->service->restoreFromBackup($old['Filename']);

        self::assertSame($old['Filename'], $result['RestoredFrom']);
        self::assertStringStartsWith('db_restorepoint_', $result['RollbackPoint']);

        // 重连后读到还原数据：用户恢复为 alice
        $fresh = new Database($this->dbPath);
        $row = $fresh->pdo()->query("SELECT nickname FROM users WHERE id = 'u1'")->fetch();
        self::assertSame('alice', $row['nickname']);
        unset($fresh);

        // config 还原为 v1
        self::assertSame('{"name":"Test Blog"}', file_get_contents($this->root . '/config.json'));

        // 回滚点存在且列表可见
        self::assertFileExists($this->root . '/data/' . $result['RollbackPoint']);
        $kinds = [];
        foreach ($this->service->list() as $item) {
            $kinds[$item['Filename']] = $item['Kind'];
        }
        self::assertSame('restorepoint', $kinds[$result['RollbackPoint']]);
    }

    public function testRejectsZipWithUnexpectedEntries(): void
    {
        $path = $this->root . '/data/bad_entries.zip';
        $zip = new ZipArchive();
        $zip->open($path, ZipArchive::CREATE | ZipArchive::OVERWRITE);
        $zip->addFromString('db.sqlite', 'x');
        $zip->addFromString('config.json', '{}');
        $zip->addFromString('evil.txt', 'x');
        $zip->close();

        $this->expectException(\RuntimeException::class);
        $this->service->restore($path);
    }

    public function testRejectsZipSlipEntryName(): void
    {
        $path = $this->root . '/data/zipslip.zip';
        $zip = new ZipArchive();
        $zip->open($path, ZipArchive::CREATE | ZipArchive::OVERWRITE);
        $zip->addFromString('../../db.sqlite', 'x');
        $zip->addFromString('config.json', '{}');
        $zip->close();

        $this->expectException(\RuntimeException::class);
        $this->service->restore($path);
    }

    public function testRejectsNonSqliteDbContent(): void
    {
        $path = $this->root . '/data/fake_db.zip';
        $zip = new ZipArchive();
        $zip->open($path, ZipArchive::CREATE | ZipArchive::OVERWRITE);
        $zip->addFromString('db.sqlite', 'this is not sqlite');
        $zip->addFromString('config.json', '{}');
        $zip->close();

        $this->expectException(\RuntimeException::class);
        $this->expectExceptionMessage('not a valid SQLite');
        $this->service->restore($path);
    }

    public function testRejectsInvalidConfigJson(): void
    {
        // 用真实快照的 db 内容，但 config 非法
        $snapshotPath = $this->root . '/data/_snap.sqlite';
        $this->db->pdo()->exec('VACUUM INTO ' . $this->quote($snapshotPath));
        $dbBytes = file_get_contents($snapshotPath);
        @unlink($snapshotPath);

        $path = $this->root . '/data/bad_config.zip';
        $zip = new ZipArchive();
        $zip->open($path, ZipArchive::CREATE | ZipArchive::OVERWRITE);
        $zip->addFromString('db.sqlite', $dbBytes);
        $zip->addFromString('config.json', '{not valid json');
        $zip->close();

        $this->expectException(\RuntimeException::class);
        $this->expectExceptionMessage('not valid JSON');
        $this->service->restore($path);
    }

    public function testRestoreFromBackupRejectsTraversalFilename(): void
    {
        $this->expectException(\RuntimeException::class);
        $this->expectExceptionMessage('Backup not found');
        $this->service->restoreFromBackup('../../db.sqlite');
    }

    public function testFailedRestoreLeavesCurrentDatabaseIntact(): void
    {
        $before = $this->db->pdo()->query("SELECT nickname FROM users WHERE id = 'u1'")->fetchColumn();

        $path = $this->root . '/data/corrupt.zip';
        $zip = new ZipArchive();
        $zip->open($path, ZipArchive::CREATE | ZipArchive::OVERWRITE);
        $zip->addFromString('db.sqlite', 'not sqlite');
        $zip->addFromString('config.json', '{}');
        $zip->close();

        try {
            $this->service->restore($path);
            self::fail('Expected restore to fail');
        } catch (\RuntimeException) {
            // 校验阶段即失败，未触碰数据
        }

        $after = $this->db->pdo()->query("SELECT nickname FROM users WHERE id = 'u1'")->fetchColumn();
        self::assertSame($before, $after);
        self::assertSame('alice', $after);
    }

    private function quote(string $value): string
    {
        return "'" . str_replace("'", "''", $value) . "'";
    }

    private function deleteDirectory(string $directory): void
    {
        if (!is_dir($directory)) {
            return;
        }
        $items = scandir($directory);
        if ($items === false) {
            return;
        }
        foreach ($items as $item) {
            if ($item === '.' || $item === '..') {
                continue;
            }
            $path = $directory . '/' . $item;
            if (is_dir($path)) {
                $this->deleteDirectory($path);
                continue;
            }
            if (is_file($path)) {
                unlink($path);
            }
        }
        rmdir($directory);
    }
}
