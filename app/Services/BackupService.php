<?php

declare(strict_types=1);

namespace Blogme\Services;

use Blogme\Core\Database;
use DateTimeImmutable;
use RuntimeException;
use ZipArchive;

final class BackupService
{
    private const FILENAME_PATTERN = '/^db_backup_[0-9]{14}\.zip$/';

    public function __construct(
        private readonly string $root,
        private readonly Database $db
    ) {
    }

    /**
     * 创建一份数据库备份并写入 /data 目录。
     *
     * @return array{Filename:string,Size:int,CreatedAt:int}
     */
    public function create(?DateTimeImmutable $now = null): array
    {
        $now = $now ?? new DateTimeImmutable('now');
        $this->ensureDirectory();

        $candidate = $now;
        $filename = $this->fileName($candidate);
        while (is_file($this->directory() . '/' . $filename)) {
            $candidate = $candidate->modify('+1 second');
            $filename = $this->fileName($candidate);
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
        ];
    }

    /**
     * 列出所有备份，按备份时间倒序（最新在前）。
     *
     * @return array<int, array{Filename:string,Size:int,CreatedAt:int}>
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
            ];
        }

        usort($items, static fn (array $a, array $b): int => $b['CreatedAt'] <=> $a['CreatedAt']);
        return $items;
    }

    /**
     * 校验并解析下载文件的绝对路径；文件名非法或文件不存在时返回 null。
     */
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

    /**
     * 删除指定备份。文件名非法、越界或文件不存在时返回 false。
     * 复用下载路径的白名单正则与 realpath 目录校验，防止目录穿越。
     */
    public function delete(string $filename): bool
    {
        $path = $this->resolveDownloadPath($filename);
        if ($path === null) {
            return false;
        }
        return @unlink($path);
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

    private function fileName(DateTimeImmutable $time): string
    {
        return 'db_backup_' . $time->format('YmdHis') . '.zip';
    }

    private function timestampFromName(string $filename): int
    {
        $stamp = substr($filename, strlen('db_backup_'), 14);
        $time = DateTimeImmutable::createFromFormat('YmdHis', $stamp);
        return $time === false ? 0 : $time->getTimestamp();
    }

    private function quoteSqlString(string $value): string
    {
        return "'" . str_replace("'", "''", $value) . "'";
    }
}
