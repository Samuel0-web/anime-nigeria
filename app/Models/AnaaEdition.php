<?php
namespace App\Models;
use PDO;

class AnaaEdition {
    private const COLUMNS = 'id, award_year, is_active, phase, description, hero_image, hero_image_alt,
        eligibility_start, eligibility_end, default_shortlist_size, default_official_limit,
        reminder_lead_hours, periodic_email_days, runoff_voter_scope, runoff_duration_days,
        runoff_fallback_method, runoff_configured_at, shortlist_published_at, winners_published_at,
        archived_at, created_by, created_at, updated_at';

    /** The only columns update() will write. Phase and publication stamps have their own methods. */
    private const EDITABLE = ['award_year', 'description', 'hero_image', 'hero_image_alt',
        'eligibility_start', 'eligibility_end', 'default_shortlist_size', 'default_official_limit',
        'reminder_lead_hours', 'periodic_email_days', 'runoff_voter_scope', 'runoff_duration_days',
        'runoff_fallback_method', 'runoff_configured_at'];

    public function __construct(private PDO $db) {}

    /** $lock takes a row lock (FOR UPDATE); only meaningful inside a transaction. */
    public function find(int $id, bool $lock = false): ?array {
        $stmt = $this->db->prepare('SELECT ' . self::COLUMNS . ' FROM anaa_editions WHERE id = :id LIMIT 1'
            . ($lock ? ' FOR UPDATE' : ''));
        $stmt->execute([':id' => $id]);
        $row = $stmt->fetch(PDO::FETCH_ASSOC);

        return $row === false ? null : $row;
    }

    public function findByYear(int $year): ?array {
        $stmt = $this->db->prepare('SELECT ' . self::COLUMNS . ' FROM anaa_editions WHERE award_year = :year LIMIT 1');
        $stmt->execute([':year' => $year]);
        $row = $stmt->fetch(PDO::FETCH_ASSOC);

        return $row === false ? null : $row;
    }

    public function active(): ?array {
        $row = $this->db->query('SELECT ' . self::COLUMNS . ' FROM anaa_editions WHERE is_active = 1 LIMIT 1')
            ->fetch(PDO::FETCH_ASSOC);

        return $row === false ? null : $row;
    }

    public function otherActiveExists(int $exceptId): bool {
        $stmt = $this->db->prepare('SELECT 1 FROM anaa_editions WHERE is_active = 1 AND id <> :id LIMIT 1');
        $stmt->execute([':id' => $exceptId]);

        return $stmt->fetchColumn() !== false;
    }

    /** Newest year first. */
    public function all(): array {
        return $this->db->query('SELECT ' . self::COLUMNS . ' FROM anaa_editions ORDER BY award_year DESC')
            ->fetchAll(PDO::FETCH_ASSOC);
    }

    /** $row['is_active'] true stores 1, false stores NULL. Never 0 (see migration 041). */
    public function create(array $row): int {
        $stmt = $this->db->prepare('INSERT INTO anaa_editions
                (award_year, is_active, description, hero_image, hero_image_alt, eligibility_start,
                 eligibility_end, default_shortlist_size, default_official_limit, reminder_lead_hours,
                 periodic_email_days, runoff_voter_scope, runoff_duration_days, runoff_fallback_method,
                 created_by)
            VALUES (:award_year, :is_active, :description, :hero_image, :hero_image_alt, :eligibility_start,
                 :eligibility_end, :default_shortlist_size, :default_official_limit, :reminder_lead_hours,
                 :periodic_email_days, :runoff_voter_scope, :runoff_duration_days, :runoff_fallback_method,
                 :created_by)');
        $stmt->execute([
            ':award_year' => $row['award_year'],
            ':is_active' => !empty($row['is_active']) ? 1 : null,
            ':description' => $row['description'],
            ':hero_image' => $row['hero_image'],
            ':hero_image_alt' => $row['hero_image_alt'],
            ':eligibility_start' => $row['eligibility_start'],
            ':eligibility_end' => $row['eligibility_end'],
            ':default_shortlist_size' => $row['default_shortlist_size'],
            ':default_official_limit' => $row['default_official_limit'],
            ':reminder_lead_hours' => $row['reminder_lead_hours'],
            ':periodic_email_days' => $row['periodic_email_days'],
            ':runoff_voter_scope' => $row['runoff_voter_scope'],
            ':runoff_duration_days' => $row['runoff_duration_days'],
            ':runoff_fallback_method' => $row['runoff_fallback_method'],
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

        if ($sets === []) {
            return;
        }

        $this->db->prepare('UPDATE anaa_editions SET ' . implode(', ', $sets) . ' WHERE id = :id')
            ->execute($params);
    }

    /**
     * The active edition with a shared row lock. Participation takes this so an admin transition
     * (FOR UPDATE) waits for in-flight submissions. Only meaningful inside a transaction.
     */
    public function activeShared(): ?array {
        $row = $this->db->query('SELECT ' . self::COLUMNS . ' FROM anaa_editions WHERE is_active = 1 LIMIT 1 LOCK IN SHARE MODE')
            ->fetch(PDO::FETCH_ASSOC);

        return $row === false ? null : $row;
    }

    public function setPhase(int $id, string $phase): void {
        if (!in_array($phase, ['coming_soon', 'nominations', 'voting', 'winners', 'archived'], true)) {
            throw new \InvalidArgumentException('Unknown phase.');
        }

        $this->db->prepare('UPDATE anaa_editions SET phase = :phase WHERE id = :id')
            ->execute([':phase' => $phase, ':id' => $id]);
    }

    /** $at is a UTC 'Y-m-d H:i:s', or null to unpublish. */
    public function setShortlistPublished(int $id, ?string $at): void {
        $this->db->prepare('UPDATE anaa_editions SET shortlist_published_at = :at WHERE id = :id')
            ->execute([':at' => $at, ':id' => $id]);
    }

    /** true stores 1, false stores NULL. Never 0. */
    public function setActive(int $id, bool $active): void {
        $sql = $active
            ? 'UPDATE anaa_editions SET is_active = 1 WHERE id = :id'
            : 'UPDATE anaa_editions SET is_active = NULL WHERE id = :id';

        $this->db->prepare($sql)->execute([':id' => $id]);
    }

    /** Winners to archived in one write. Never stores 0 in is_active. $at is UTC. */
    public function archive(int $id, string $at): void {
        $this->db->prepare("UPDATE anaa_editions SET phase = 'archived', archived_at = :at, is_active = NULL WHERE id = :id")
            ->execute([':at' => $at, ':id' => $id]);
    }

    /** $at is a UTC 'Y-m-d H:i:s'. */
    public function setWinnersPublished(int $id, string $at): void {
        $this->db->prepare('UPDATE anaa_editions SET winners_published_at = :at WHERE id = :id')
            ->execute([':at' => $at, ':id' => $id]);
    }
}