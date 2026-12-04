<?php

declare(strict_types=1);

namespace Blogme\Services;

use Blogme\Core\Database;
use DateTimeImmutable;
use RuntimeException;
use Throwable;
use ZipArchive;

final class BackupService
{
    /** 手动备份与自动回滚点共用白名单，确保三者（列表/下载/删除/恢复）闭环一致。 */
    private const FILENAME_PATTERN = '/^db_(backup|restorepoint)_[0-9]{14}\.zip$/';

    /** 导入上限对齐常见 php.ini upload_max_filesize=2M；超过则上游先拒绝。 */
    private const MAX_IMPORT_BYTES = 2 * 1024 * 1024;

    /** 列表恢复使用的本地归档上限（不受上传限制），防止异常巨大文件。 */
    private const MAX_ARCHIVE_BYTES = 100 * 1024 * 1024;

    private const MAX_DB_BYTES = 200 * 1024 * 1024;
    private const MAX_CONFIG_BYTES = 1024 * 1024;

    private const SQLITE_MAGIC = "SQLite format 3\x00";

    public function __construct(
        private readonly string $root,
        private readonly Database $db
    ) {
    }

    /**
     * 创建一份归档并写入 /data 目录。
     *
     * @param string $kind manual（手动备份）或 restorepoint（恢复前自动回滚点）
     * @return array{Filename:string,Size:int,CreatedAt:int,Kind:string}
     */
    public function create(?DateTimeImmutable $now = null, string $kind = 'manual'): array
    {
        $kind = $kind === 'restorepoint' ? 'restorepoint' : 'manual';
        $now = $now ?? new DateTimeImmutable('now');
        $this->ensureDirectory();

        $candidate = $now;
        $filename = $this->fileName($candidate, $kind);
        while (is_file($this->directory() . '/' . $filename)) {
            $candidate = $candidate->modify('+1 second');
            $filename = $this->fileName($candidate, $kind);
        }
        $target = $this->directory() . '/' . $filename;

        $snapshot = $this->directory() . '/.snapshot_' . bin2hex(random_bytes(8)) . '.sqlite';
        try {
            $this->db->pdo()->exec('VACUUM INTO ' . $this->quoteSqlString($snapshot));
            $this->writeArchive($target, $snapshot);
        } finally {
            @unlink($snapshot);
        }

        return [
            'Filename' => $filename,
            'Size' => (int) filesize($target),
            'CreatedAt' => $candidate->getTimestamp(),
            'Kind' => $kind,
        ];
    }

    /**
     * 列出所有归档（手动备份 + 自动回滚点），按时间倒序。
     *
     * @return array<int, array{Filename:string,Size:int,CreatedAt:int,Kind:string}>
     */
    public function list(): array
    {
        $directory = $this->directory();
        if (!is_dir($directory)) {
            return [];
        }

        $items = [];
        foreach (scandir($directory) ?: [] as $item) {
            if (!preg_match(self::FILENAME_PATTERN, $item)) {
                continue;
            }
            $path = $directory . '/' . $item;
            if (!is_file($path)) {
                continue;
            }
            $items[] = [
                'Filename' => $item,
                'Size' => (int) filesize($path),
                'CreatedAt' => $this->timestampFromName($item),
                'Kind' => $this->kindFromName($item),
            ];
        }

        usort($items, static fn (array $a, array $b): int => $b['CreatedAt'] <=> $a['CreatedAt']);
        return $items;
    }

    /** 校验并解析下载/恢复/删除文件的绝对路径；非法或不存在返回 null。 */
    public function resolveDownloadPath(string $filename): ?string
    {
        if (!preg_match(self::FILENAME_PATTERN, $filename)) {
            return null;
        }

        $directory = realpath($this->directory());
        $path = realpath($this->directory() . '/' . $filename);
        if ($directory === false || $path === false || !is_file($path)) {
            return null;
        }
        if (dirname($path) !== $directory) {
            return null;
        }

        return $path;
    }

    /** 删除指定归档。文件名非法、越界或不存在时返回 false。 */
    public function delete(string $filename): bool
    {
        $path = $this->resolveDownloadPath($filename);
        if ($path === null) {
            return false;
        }
        return @unlink($path);
    }

    /**
     * 从 data/ 中已有的归档恢复（列表恢复）。
     *
     * @return array{RestoredFrom:string,RollbackPoint:string}
     */
    public function restoreFromBackup(string $filename): array
    {
        $path = $this->resolveDownloadPath($filename);
        if ($path === null) {
            throw new RuntimeException('Backup not found');
        }
        return $this->restore($path);
    }

    /**
     * 从上传的 ZIP 恢复（导入恢复）。
     * 校验 $_FILES 条目后转移到 data/ 临时文件，再复用统一恢复流程。
     *
     * @param array<string,mixed> $file $_FILES['archive'] 条目
     * @return array{RestoredFrom:string,RollbackPoint:string}
     */
    public function importUpload(array $file): array
    {
        $error = $file['error'] ?? UPLOAD_ERR_NO_FILE;
        if ($error !== UPLOAD_ERR_OK) {
            throw new RuntimeException('Upload failed with error ' . (int) $error);
        }
        $tmpName = (string) ($file['tmp_name'] ?? '');
        if ($tmpName === '' || !is_uploaded_file($tmpName)) {
            throw new RuntimeException('Invalid uploaded file');
        }
        $size = (int) ($file['size'] ?? 0);
        if ($size <= 0 || $size > self::MAX_IMPORT_BYTES) {
            throw new RuntimeException('Uploaded archive exceeds size limit');
        }
        $name = strtolower((string) ($file['name'] ?? ''));
        if (!str_ends_with($name, '.zip')) {
            throw new RuntimeException('Uploaded file must be a .zip archive');
        }

        $this->ensureDirectory();
        $dest = $this->directory() . '/.import_' . bin2hex(random_bytes(8)) . '.zip';
        if (!move_uploaded_file($tmpName, $dest)) {
            throw new RuntimeException('Unable to store uploaded archive');
        }
        try {
            return $this->restore($dest);
        } finally {
            @unlink($dest);
        }
    }

    /**
     * 统一恢复核心：校验归档 → 建回滚点 → 原子替换 → 重连校验；失败自动回滚。
     *
     * @return array{RestoredFrom:string,RollbackPoint:string}
     */
    public function restore(string $zipPath): array
    {
        [$dbTmp, $configTmp] = $this->validateArchive($zipPath);
        $rollbackPoint = null;
        try {
            // 替换前先创建自动回滚点，保存当前状态以便失败或被误恢复时回退。
            $rollbackPoint = $this->create(null, 'restorepoint');
            $this->applyArchive($dbTmp, $configTmp);
            return [
                'RestoredFrom' => basename($zipPath),
                'RollbackPoint' => $rollbackPoint['Filename'],
            ];
        } catch (Throwable $e) {
            if ($rollbackPoint !== null) {
                $this->rollbackFromPoint($rollbackPoint['Filename']);
            }
            throw $e;
        } finally {
            @unlink($dbTmp);
            @unlink($configTmp);
        }
    }

    /**
     * 校验 ZIP：条目白名单、SQLite magic、config.json 合法性、体积上限。
     * 用固定目标名写出临时文件，忽略包内文件名，杜绝 Zip Slip。
     *
     * @return array{0:string,1:string} [dbTmp, configTmp]
     */
    private function validateArchive(string $zipPath): array
    {
        if (!is_file($zipPath)) {
            throw new RuntimeException('Backup archive not found');
        }
        $size = (int) filesize($zipPath);
        if ($size <= 0 || $size > self::MAX_ARCHIVE_BYTES) {
            throw new RuntimeException('Backup archive exceeds size limit');
        }

        $zip = new ZipArchive();
        if ($zip->open($zipPath) !== true) {
            throw new RuntimeException('Unable to open backup archive');
        }

        try {
            if ($zip->numFiles !== 2) {
                throw new RuntimeException('Backup archive must contain exactly two entries');
            }
            $names = [];
            for ($i = 0; $i < $zip->numFiles; $i++) {
                $entry = $zip->getNameIndex($i);
                if ($entry === false) {
                    throw new RuntimeException('Unable to read archive entry');
                }
                $names[] = $entry;
            }
            sort($names);
            if ($names !== ['config.json', 'db.sqlite']) {
                throw new RuntimeException('Backup archive contains unexpected entries');
            }

            $db = $zip->getFromName('db.sqlite');
            $config = $zip->getFromName('config.json');
            if (!is_string($db) || !is_string($config)) {
                throw new RuntimeException('Unable to read archive contents');
            }
            if (strlen($db) > self::MAX_DB_BYTES || strlen($config) > self::MAX_CONFIG_BYTES) {
                throw new RuntimeException('Archive contents exceed size limit');
            }
            if (substr($db, 0, strlen(self::SQLITE_MAGIC)) !== self::SQLITE_MAGIC) {
                throw new RuntimeException('db.sqlite is not a valid SQLite database');
            }
            $decoded = json_decode($config, true);
            if (json_last_error() !== JSON_ERROR_NONE || !is_array($decoded)) {
                throw new RuntimeException('config.json is not valid JSON');
            }

            $token = bin2hex(random_bytes(8));
            $dbTmp = $this->directory() . '/.restore_' . $token . '.sqlite';
            $configTmp = $this->directory() . '/.restore_' . $token . '.json';
            if (file_put_contents($dbTmp, $db) === false || file_put_contents($configTmp, $config) === false) {
                @unlink($dbTmp);
                @unlink($configTmp);
                throw new RuntimeException('Unable to stage archive contents');
            }

            return [$dbTmp, $configTmp];
        } finally {
            $zip->close();
        }
    }

    /** 断开数据库连接、清理残留日志、原子替换两个文件、重连并做完整性校验。 */
    private function applyArchive(string $dbTmp, string $configTmp): void
    {
        $this->db->close();
        $this->cleanupSidecarFiles();
        try {
            if (!rename($dbTmp, $this->root . '/db.sqlite')) {
                throw new RuntimeException('Unable to replace database file');
            }
            if (!rename($configTmp, $this->root . '/config.json')) {
                throw new RuntimeException('Unable to replace config file');
            }
            $this->db->reconnect();
            $check = $this->db->pdo()->query('PRAGMA integrity_check')->fetchColumn();
            if (!is_string($check) || strtolower(trim($check)) !== 'ok') {
                throw new RuntimeException('Restored database failed integrity check');
            }
        } catch (Throwable $e) {
            try {
                $this->db->reconnect();
            } catch (Throwable) {
                // 目标文件可能损坏，交由上层回滚流程处理。
            }
            throw $e;
        }
    }

    /** 失败时从回滚点还原，不再创建新的回滚点（避免递归）。 */
    private function rollbackFromPoint(string $filename): void
    {
        $path = $this->resolveDownloadPath($filename);
        if ($path === null) {
            return;
        }
        [$dbTmp, $configTmp] = $this->validateArchive($path);
        try {
            $this->applyArchive($dbTmp, $configTmp);
        } finally {
            @unlink($dbTmp);
            @unlink($configTmp);
        }
    }

    private function cleanupSidecarFiles(): void
    {
        foreach (['-journal', '-wal', '-shm'] as $suffix) {
            @unlink($this->root . '/db.sqlite' . $suffix);
        }
    }

    private function writeArchive(string $target, string $snapshot): void
    {
        $zip = new ZipArchive();
        if ($zip->open($target, ZipArchive::CREATE | ZipArchive::OVERWRITE) !== true) {
            throw new RuntimeException('Unable to create backup archive');
        }

        $zip->addFile($snapshot, 'db.sqlite');

        $configPath = $this->root . '/config.json';
        $config = is_file($configPath) ? (file_get_contents($configPath) ?: '') : '{}';
        $zip->addFromString('config.json', $config);

        if (!$zip->close()) {
            @unlink($target);
            throw new RuntimeException('Unable to finalize backup archive');
        }
    }

    private function ensureDirectory(): void
    {
        $directory = $this->directory();
        if (!is_dir($directory) && !mkdir($directory, 0755, true) && !is_dir($directory)) {
            throw new RuntimeException('Unable to create backup directory');
        }
    }

    private function directory(): string
    {
        return $this->root . '/data';
    }

    private function fileName(DateTimeImmutable $time, string $kind): string
    {
        $prefix = $kind === 'restorepoint' ? 'db_restorepoint_' : 'db_backup_';
        return $prefix . $time->format('YmdHis') . '.zip';
    }

    private function kindFromName(string $filename): string
    {
        return str_starts_with($filename, 'db_restorepoint_') ? 'restorepoint' : 'manual';
    }

    private function timestampFromName(string $filename): int
    {
        $stamp = substr($filename, -18, 14);
        $time = DateTimeImmutable::createFromFormat('YmdHis', $stamp);
        return $time === false ? 0 : $time->getTimestamp();
    }

    private function quoteSqlString(string $value): string
    {
        return "'" . str_replace("'", "''", $value) . "'";
    }
}
