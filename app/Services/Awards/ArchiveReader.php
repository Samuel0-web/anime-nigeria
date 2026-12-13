<?php
declare(strict_types=1);

namespace App\Services\Awards;

use App\Core\Logger;
use App\Database\Database;
use App\Models\AnaaEditionSnapshot;
use App\Support\FileCache;

/**
 * The only way archived history is read. The source is the frozen snapshot, served through the permanent cache.
 * Both the stored snapshot and the cached copy are checked against the checksum. A damaged snapshot yields
 * nothing: there is deliberately no fallback to the live tables.
 */
final class ArchiveReader {
    public const KIND = 'public_winners';
    private const CACHE_NAMESPACE = 'perm-anaa-winners';

    private static ?self $instance = null;

    public function __construct(private AnaaEditionSnapshot $snapshots, private FileCache $cache, private ArchiveImages $images) {}

    public static function make(): self {
        return self::$instance ??= new self(new AnaaEditionSnapshot(Database::connection()),
            new FileCache(STORAGE_PATH . '/cache'), ArchiveImages::make());
    }

    /** @return array{state: string, data: ?array<string, mixed>} state is ok, missing or damaged */
    public function read(int $editionId): array {
        $info = $this->snapshots->integrity($editionId, self::KIND);

        if ($info === null) {
            return ['state' => 'missing', 'data' => null];
        }

        if ((int) $info['intact'] !== 1) {
            return $this->damaged($editionId);
        }

        $checksum = (string) $info['checksum'];
        $load = fn (): string => (string) $this->snapshots->payload($editionId, self::KIND);
        $valid = static fn (mixed $value): bool => is_string($value) && hash_equals($checksum, hash('sha256', $value));
        $payload = $this->cache->rememberPermanent(self::CACHE_NAMESPACE, "edition-{$editionId}-{$checksum}", $load, $valid);

        if (!$valid($payload)) {
            $payload = $load(); // a bad cache file: go back to the snapshot itself
        }

        $data = $valid($payload) ? json_decode($payload, true) : null;

        if (!is_array($data) || ($data['version'] ?? null) !== ArchiveSnapshot::VERSION) {
            return $this->damaged($editionId);
        }

        return ['state' => 'ok', 'data' => $data];
    }

    /** @return list<array<string, mixed>> every intact snapshot, newest year first */
    public function all(): array {
        $out = [];

        foreach ($this->snapshots->editionIds(self::KIND) as $editionId) {
            $result = $this->read($editionId);
            $result['state'] === 'ok' && $out[] = $result['data'];
        }

        usort($out, static fn (array $a, array $b): int => $b['edition']['year'] <=> $a['edition']['year']);

        return $out;
    }

    /** For the admin warning. @return array{state: string, missing_images: list<string>} */
    public function verify(int $editionId): array {
        $result = $this->read($editionId);
        $missing = [];

        if ($result['state'] === 'ok') {
            $paths = [$result['data']['edition']['hero']['image'] ?? null];

            foreach ($result['data']['categories'] as $category) {
                array_push($paths, $category['image'], ...array_column($category['nominees'], 'image'));
            }

            foreach (array_unique(array_filter($paths)) as $path) {
                $this->images->intact((string) $path) || $missing[] = (string) $path;
            }
        }

        return ['state' => $result['state'], 'missing_images' => $missing];
    }

    /** @return array{state: string, data: null} */
    private function damaged(int $editionId): array {
        Logger::error(new \RuntimeException("ANAA: the public snapshot of edition {$editionId} failed verification."));
        return ['state' => 'damaged', 'data' => null];
    }
}