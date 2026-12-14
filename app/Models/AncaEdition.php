<?php
namespace App\Models;

use App\Services\Anca\AncaPhase;
use PDO;

class AncaEdition {
    private const COLUMNS = 'id, award_year, is_active, phase, description, winners_announce_on, winners_published_at,
        archived_at, created_by, created_at, updated_at';

    /** The only columns update() will write. Phase and publication stamps have their own methods. */
    private const EDITABLE = ['award_year', 'description', 'winners_announce_on'];

    public function __construct(private PDO $db) {}

    /** $lock takes a row lock (FOR UPDATE); only meaningful inside a transaction. */
    public function find(int $id, bool $lock = false): ?array {
        $stmt = $this->db->prepare('SELECT ' . self::COLUMNS . ' FROM anca_editions WHERE id = :id LIMIT 1'
            . ($lock ? ' FOR UPDATE' : ''));
        $stmt->execute([':id' => $id]);
        $row = $stmt->fetch(PDO::FETCH_ASSOC);

        return $row === false ? null : $row;
    }

    public function findByYear(int $year): ?array {
        $stmt = $this->db->prepare('SELECT ' . self::COLUMNS . ' FROM anca_editions WHERE award_year = :year LIMIT 1');
        $stmt->execute([':year' => $year]);
        $row = $stmt->fetch(PDO::FETCH_ASSOC);

        return $row === false ? null : $row;
    }

    public function active(): ?array {
        $row = $this->db->query('SELECT ' . self::COLUMNS . ' FROM anca_editions WHERE is_active = 1 LIMIT 1')
            ->fetch(PDO::FETCH_ASSOC);

        return $row === false ? null : $row;
    }

    /** The active edition with a shared row lock, for member submissions (an admin transition waits for them). */
    public function activeShared(): ?array {
        $row = $this->db->query('SELECT ' . self::COLUMNS . ' FROM anca_editions WHERE is_active = 1 LIMIT 1 LOCK IN SHARE MODE')
            ->fetch(PDO::FETCH_ASSOC);

        return $row === false ? null : $row;
    }

    /** Newest year first. */
    public function all(): array {
        return $this->db->query('SELECT ' . self::COLUMNS . ' FROM anca_editions ORDER BY award_year DESC')
            ->fetchAll(PDO::FETCH_ASSOC);
    }

    public function hasUnarchived(): bool {
        return $this->db->query("SELECT 1 FROM anca_editions WHERE phase <> 'archived' LIMIT 1")->fetchColumn() !== false;
    }

    /** A new edition is always the active one (is_active = 1; the unique index is the guard). */
    public function create(array $row): int {
        $this->db->prepare('INSERT INTO anca_editions (award_year, is_active, description, winners_announce_on, created_by)
            VALUES (:award_year, 1, :description, :winners_announce_on, :created_by)')
            ->execute([
                ':award_year' => $row['award_year'],
                ':description' => $row['description'],
                ':winners_announce_on' => $row['winners_announce_on'],
                ':created_by' => $row['created_by'],
            ]);

        return (int) $this->db->lastInsertId();
    }

    public function update(int $id, array $fields): void {
        $sets = [];
        $params = [':id' => $id];

        foreach ($fields as $column => $value) {
            if (!in_array($column, self::EDITABLE, true)) {
                throw new \InvalidArgumentException("Column '{$column}' cannot be updated here.");
            }

            $sets[] = "{$column} = :{$column}";
            $params[":{$column}"] = $value;
        }

        if ($sets !== []) {
            $this->db->prepare('UPDATE anca_editions SET ' . implode(', ', $sets) . ' WHERE id = :id')->execute($params);
        }
    }

    /** Moves the phase only if it is still $from, so a double submission or a race changes nothing the second time. */
    public function advance(int $id, string $from, string $to): bool {
        if (!AncaPhase::isValid($from) || !AncaPhase::isValid($to)) {
            throw new \InvalidArgumentException('Unknown phase.');
        }

        $stmt = $this->db->prepare('UPDATE anca_editions SET phase = :to WHERE id = :id AND phase = :from');
        $stmt->execute([':to' => $to, ':id' => $id, ':from' => $from]);

        return $stmt->rowCount() === 1;
    }

    // =========================================================================
    // Periods
    // =========================================================================
    /** @return array<string, array<string, mixed>> keyed by kind ('nominations', 'voting') */
    public function periods(int $editionId): array {
        $stmt = $this->db->prepare('SELECT id, edition_id, kind, first_day, last_day, opens_at, closes_at, closed_early_at,
                closed_early_reason, review_confirmed_at
            FROM anca_periods WHERE edition_id = :edition_id');
        $stmt->execute([':edition_id' => $editionId]);
        $periods = [];

        foreach ($stmt->fetchAll(PDO::FETCH_ASSOC) as $row) {
            $periods[(string) $row['kind']] = $row;
        }

        return $periods;
    }

    /** Creates the period or moves its dates. Early-close and review stamps are never touched here. */
    public function savePeriod(int $editionId, string $kind, string $firstDay, string $lastDay,
        string $opensAt, string $closesAt
    ): void {
        $this->db->prepare('INSERT INTO anca_periods (edition_id, kind, first_day, last_day, opens_at, closes_at)
            VALUES (:edition_id, :kind, :first_day, :last_day, :opens_at, :closes_at)
            ON DUPLICATE KEY UPDATE first_day = VALUES(first_day), last_day = VALUES(last_day),
                opens_at = VALUES(opens_at), closes_at = VALUES(closes_at)')
            ->execute([
                ':edition_id' => $editionId,
                ':kind' => $kind,
                ':first_day' => $firstDay,
                ':last_day' => $lastDay,
                ':opens_at' => $opensAt,
                ':closes_at' => $closesAt,
            ]);
    }
}