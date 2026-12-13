<?php
declare(strict_types=1);

namespace App\Services\Awards;

/**
 * Copies the artwork of an edition into storage/uploads/anaa-archive/. A copy is named after the sha256 of its
 * content, so the same picture is stored once, a retry reuses what an earlier attempt left behind, and nothing
 * that deletes catalogue uploads can touch it. A file is written under a temporary name, verified, then renamed,
 * so a half-written copy never has a final name. External addresses are never downloaded.
 */
final class ArchiveImages {
    public const PUBLIC_DIR = '/storage/uploads/anaa-archive/';
    private const TYPES = ['image/png' => 'png', 'image/jpeg' => 'jpg', 'image/webp' => 'webp'];
    private const STALE_TMP_SECONDS = 3600;

    /** @var array<string, string> files this attempt created: absolute path => sha256 */
    private array $created = [];

    public function __construct(private string $storagePath, private string $publicPath) {}

    public static function make(): self {
        return new self(STORAGE_PATH, PUBLIC_PATH);
    }

    /** Null when the image can be copied, otherwise a plain reason. Writes nothing. */
    public function problem(string $path): ?string {
        if (preg_match('#^([a-z][a-z0-9+.-]*:|//)#i', $path) === 1) {
            return 'it is an external address, which is never downloaded';
        }

        $local = str_starts_with($path, '/uploads/') || str_starts_with($path, '/storage/uploads/');

        if (!$local || str_contains($path, '..') || str_contains($path, '\\') || str_contains($path, "\0")) {
            return 'it is not a supported local image path';
        }

        $file = $this->absolute($path);

        if (!is_file($file)) {
            return 'the file is missing';
        }

        if (!is_readable($file)) {
            return 'the file cannot be read';
        }

        $info = @getimagesize($file);

        return $info === false || !isset(self::TYPES[$info['mime']]) ? 'the file is not a valid PNG, JPG or WebP image' : null;
    }

    /** Null when the archive folder can be written to (or created). Writes nothing. */
    public function directoryProblem(): ?string {
        $dir = $this->directory();

        while (!file_exists($dir) && dirname($dir) !== $dir) {
            $dir = dirname($dir);
        }

        return is_dir($dir) && is_writable($dir) ? null : 'The archive image folder cannot be written to.';
    }

    /** @return string the public path of the archived copy */
    public function copy(string $path): string {
        $problem = $this->problem($path);

        if ($problem !== null) {
            throw new AwardsException("An image cannot be archived because {$problem}: {$path}", 409);
        }

        $source = $this->absolute($path);
        $hash = (string) hash_file('sha256', $source);
        $name = $hash . '.' . self::TYPES[getimagesize($source)['mime']];
        $dir = $this->directory();

        if (!is_dir($dir) && !@mkdir($dir, 0755, true) && !is_dir($dir)) {
            throw new AwardsException('The archive image folder cannot be created.', 500);
        }

        $target = $dir . '/' . $name;
        $existed = is_file($target);

        if ($existed && hash_file('sha256', $target) === $hash) {
            return self::PUBLIC_DIR . $name; // already stored: same content, one file
        }

        $tmp = $target . '.' . bin2hex(random_bytes(4)) . '.tmp';

        if (!@copy($source, $tmp) || hash_file('sha256', $tmp) !== $hash || !@rename($tmp, $target)) {
            @unlink($tmp);
            throw new AwardsException("An image could not be copied into the archive: {$path}", 500);
        }

        if (!$existed) {
            $this->created[$target] = $hash;
        }

        return self::PUBLIC_DIR . $name;
    }

    /** True when an archived copy still exists and its content still matches its name. */
    public function intact(string $publicPath): bool {
        if (preg_match('#^' . self::PUBLIC_DIR . '([a-f0-9]{64})\.(?:png|jpg|webp)$#', $publicPath, $m) !== 1) {
            return false;
        }

        $file = $this->absolute($publicPath);

        return is_file($file) && hash_file('sha256', $file) === $m[1];
    }

    /** Temporary files left by an attempt that died mid-copy. */
    public function removeStaleTemps(): void {
        foreach (glob($this->directory() . '/*.tmp') ?: [] as $file) {
            if ((int) @filemtime($file) < time() - self::STALE_TMP_SECONDS) {
                @unlink($file);
            }
        }
    }

    /**
     * After a failed attempt: removes the files it created, unless a committed snapshot uses them. Files that
     * existed before the attempt are never touched.
     *
     * @param callable(string): bool $isReferenced receives the sha256
     */
    public function discardUnreferenced(callable $isReferenced): void {
        foreach ($this->created as $file => $hash) {
            if (!$isReferenced($hash)) {
                @unlink($file);
            }
        }

        $this->created = [];
    }

    private function directory(): string {
        return $this->storagePath . rtrim(substr(self::PUBLIC_DIR, strlen('/storage')), '/');
    }

    private function absolute(string $path): string {
        return str_starts_with($path, '/storage/')
            ? $this->storagePath . substr($path, strlen('/storage')) : $this->publicPath . $path;
    }
}