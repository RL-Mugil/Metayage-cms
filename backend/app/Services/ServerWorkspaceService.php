<?php

namespace App\Services;

use Illuminate\Http\UploadedFile;
use Illuminate\Support\Str;
use RuntimeException;

class ServerWorkspaceService
{
    public const ROOT = '/srv/mypl-workspace';
    private const MAX_UPLOAD_BYTES = 25_000_000;
    private const ALLOWED_EXTENSIONS = ['pdf', 'doc', 'docx', 'xls', 'xlsx', 'csv', 'txt', 'md', 'jpg', 'jpeg', 'png', 'webp', 'zip'];
    private const BLOCKED_EXTENSIONS = ['php', 'phtml', 'phar', 'js', 'mjs', 'ts', 'tsx', 'sh', 'bash', 'zsh', 'py', 'pl', 'rb', 'exe', 'dll', 'bat', 'cmd', 'ps1', 'com', 'scr', 'so'];

    public function ensureRoot(): void
    {
        if (! is_dir(self::ROOT) && ! mkdir(self::ROOT, 0750, true) && ! is_dir(self::ROOT)) throw new RuntimeException('Workspace is unavailable.');
        if (! is_dir(self::ROOT.'/.trash') && ! mkdir(self::ROOT.'/.trash', 0750, true) && ! is_dir(self::ROOT.'/.trash')) throw new RuntimeException('Workspace trash is unavailable.');
    }

    /** @return list<array<string, mixed>> */
    public function list(string $relative = '', string $query = '', string $sort = 'name', string $direction = 'asc', bool $trash = false): array
    {
        $this->ensureRoot();
        $directory = $this->directory($relative, $trash);
        $rows = [];
        foreach (new \FilesystemIterator($directory, \FilesystemIterator::SKIP_DOTS) as $file) {
            if (! $trash && $file->getFilename() === '.trash') continue;
            if ($query !== '' && ! str_contains(mb_strtolower($file->getFilename()), mb_strtolower($query))) continue;
            $rows[] = $this->metadata($file, $relative);
        }
        usort($rows, function (array $a, array $b) use ($sort, $direction): int {
            $left = $a[$sort] ?? $a['name']; $right = $b[$sort] ?? $b['name'];
            $result = is_string($left) ? strnatcasecmp((string) $left, (string) $right) : ($left <=> $right);
            return $direction === 'desc' ? -$result : $result;
        });
        return $rows;
    }

    public function absolute(string $relative, bool $mustExist = true): string
    {
        $this->ensureRoot();
        $relative = trim(str_replace('\\', '/', $relative), '/');
        if ($relative === '' || str_contains($relative, "\0") || in_array('..', explode('/', $relative), true)) return self::ROOT;
        $candidate = self::ROOT.'/'.$relative;
        $resolved = $mustExist ? realpath($candidate) : (realpath(dirname($candidate)).'/'.basename($candidate));
        if ($resolved === false || ! $this->insideRoot($resolved)) throw new RuntimeException('That path is outside the Server Workspace.');
        if ($mustExist && is_link($candidate)) throw new RuntimeException('Symbolic links are not allowed.');
        return $resolved;
    }

    public function createFolder(string $parent, string $name): string
    {
        $parentPath = $this->absolute($parent);
        $safe = $this->safeName($name);
        $path = $parentPath.'/'.$safe;
        if (file_exists($path) || ! mkdir($path, 0750)) throw new RuntimeException('A folder with that name already exists or could not be created.');
        return $this->relative($path);
    }

    public function upload(string $parent, UploadedFile $file): string
    {
        if (! $file->isValid() || $file->getSize() > self::MAX_UPLOAD_BYTES) throw new RuntimeException('Uploads must be valid and no larger than 25 MB.');
        $extension = strtolower($file->getClientOriginalExtension());
        if (in_array($extension, self::BLOCKED_EXTENSIONS, true) || ! in_array($extension, self::ALLOWED_EXTENSIONS, true)) throw new RuntimeException('That file type is not allowed in the Server Workspace.');
        $directory = $this->absolute($parent);
        $name = $this->safeName(pathinfo($file->getClientOriginalName(), PATHINFO_FILENAME)).($extension ? '.'.$extension : '');
        $path = $directory.'/'.$name;
        if (file_exists($path)) $path = $directory.'/'.$this->safeName(pathinfo($name, PATHINFO_FILENAME)).'-'.Str::lower(Str::random(6)).($extension ? '.'.$extension : '');
        $file->move($directory, basename($path));
        chmod($path, 0640);
        return $this->relative($path);
    }

    public function rename(string $relative, string $name): string
    {
        $source = $this->absolute($relative);
        $target = dirname($source).'/'.$this->safeName($name);
        if ($source === $target || file_exists($target)) throw new RuntimeException('The new name is already in use.');
        if (! rename($source, $target)) throw new RuntimeException('Rename failed.');
        return $this->relative($target);
    }

    public function move(string $relative, string $destination): string
    {
        $source = $this->absolute($relative);
        $directory = $this->absolute($destination);
        $target = $directory.'/'.basename($source);
        if (file_exists($target)) throw new RuntimeException('A file with that name already exists at the destination.');
        if (! rename($source, $target)) throw new RuntimeException('Move failed.');
        return $this->relative($target);
    }

    public function trash(string $relative): string
    {
        $source = $this->absolute($relative);
        if ($source === self::ROOT.'/.trash' || str_starts_with($source, self::ROOT.'/.trash/')) throw new RuntimeException('Use restore for items already in Trash.');
        $target = self::ROOT.'/.trash/'.now()->format('YmdHis').'-'.Str::random(6).'-'.basename($source);
        if (! rename($source, $target)) throw new RuntimeException('The item could not be moved to Trash.');
        return $this->relative($target);
    }

    public function restore(string $relative): string
    {
        $source = $this->absolute($relative);
        if (! str_starts_with($source, self::ROOT.'/.trash/')) throw new RuntimeException('Only Trash items can be restored.');
        $name = basename($source); $name = preg_replace('/^\d{14}-[A-Za-z0-9]{6}-/', '', $name) ?: $name;
        $target = self::ROOT.'/'.$this->safeName($name);
        if (file_exists($target)) throw new RuntimeException('An item with that name already exists in the workspace root.');
        if (! rename($source, $target)) throw new RuntimeException('Restore failed.');
        return $this->relative($target);
    }

    public function file(string $relative): string
    {
        $path = $this->absolute($relative);
        if (! is_file($path)) throw new RuntimeException('Only files can be previewed or downloaded.');
        return $path;
    }

    private function directory(string $relative, bool $trash): string
    {
        $path = $this->absolute($relative);
        if (! is_dir($path)) throw new RuntimeException('That folder does not exist.');
        if ($trash && ! str_starts_with($path, self::ROOT.'/.trash')) return self::ROOT.'/.trash';
        return $path;
    }

    /** @return array<string, mixed> */
    private function metadata(\SplFileInfo $file, string $parent): array
    {
        return ['name' => $file->getFilename(), 'path' => trim($parent.'/'.$file->getFilename(), '/'), 'type' => $file->isDir() ? 'folder' : 'file', 'size' => $file->isFile() ? $file->getSize() : null, 'modified_at' => date(DATE_ATOM, $file->getMTime()), 'extension' => $file->isFile() ? strtolower($file->getExtension()) : null, 'previewable' => $file->isFile() && in_array(strtolower($file->getExtension()), ['pdf', 'txt', 'md', 'csv', 'jpg', 'jpeg', 'png', 'webp'], true)];
    }

    private function safeName(string $name): string
    {
        $name = trim(preg_replace('/[^A-Za-z0-9._ -]+/', '-', $name) ?: 'untitled');
        return trim($name, '. ') ?: 'untitled';
    }

    private function relative(string $path): string { return ltrim(str_replace(self::ROOT, '', $path), '/'); }
    private function insideRoot(string $path): bool { $root = rtrim(realpath(self::ROOT) ?: self::ROOT, '/'); return $path === $root || str_starts_with($path, $root.'/'); }
}
