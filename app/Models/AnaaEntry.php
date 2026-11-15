<?php
namespace App\Models;
use PDO;

class AnaaEntry {
    private const COLUMNS = 'id, entry_type, parent_entry_id, parent_scope, title, title_key, release_date,
        image, description, attributes, archived_at, created_by, created_at, updated_at';

    private const EDITABLE = ['parent_entry_id', 'parent_scope', 'title', 'title_key', 'release_date',
        'image', 'description', 'attributes', 'archived_at'];

    /** Entry plus its parent's title and its eligibility in one edition. :edition_id appears once. */
    private const SELECT = 'e.id, e.entry_type, e.parent_entry_id, e.title, e.release_date, e.image,
        e.description, e.attributes, e.archived_at, e.created_at, e.updated_at,
        p.title AS parent_title, el.is_eligible, el.is_new, el.note AS eligibility_note';

    private const FROM = 'FROM anaa_entries e
        LEFT JOIN anaa_entries p ON p.id = e.parent_entry_id
        LEFT JOIN anaa_entry_eligibility el ON el.entry_id = e.id AND el.edition_id = :edition_id';

    public function __construct(private PDO $db) {}

    public function find(int $id, bool $lock = false): ?array {
        $stmt = $this->db->prepare('SELECT ' . self::COLUMNS . ' FROM anaa_entries WHERE id = :id LIMIT 1'
            . ($lock ? ' FOR UPDATE' : ''));
        $stmt->execute([':id' => $id]);
        $row = $stmt->fetch(PDO::FETCH_ASSOC);

        return $row === false ? null : $row;
    }

    /** One entry joined with its eligibility in $editionId (0 = none). */
    public function findForEdition(int $id, int $editionId): ?array {
        $stmt = $this->db->prepare('SELECT ' . self::SELECT . ' ' . self::FROM . ' WHERE e.id = :id LIMIT 1');
        $stmt->execute([':edition_id' => $editionId, ':id' => $id]);
        $row = $stmt->fetch(PDO::FETCH_ASSOC);

        return $row === false ? null : $row;
    }

    public function findIdentity(string $type, int $parentScope, string $titleKey): ?array {
        $stmt = $this->db->prepare('SELECT ' . self::COLUMNS . ' FROM anaa_entries
            WHERE entry_type = :type AND parent_scope = :scope AND title_key = :key LIMIT 1');
        $stmt->execute([':type' => $type, ':scope' => $parentScope, ':key' => $titleKey]);
        $row = $stmt->fetch(PDO::FETCH_ASSOC);

        return $row === false ? null : $row;
    }

    public function hasEligibility(int $id): bool {
        $stmt = $this->db->prepare('SELECT 1 FROM anaa_entry_eligibility WHERE entry_id = :id LIMIT 1');
        $stmt->execute([':id' => $id]);

        return $stmt->fetchColumn() !== false;
    }

    public function create(array $row): int {
        $stmt = $this->db->prepare('INSERT INTO anaa_entries
                (entry_type, parent_entry_id, parent_scope, title, title_key, release_date, image,
                 description, attributes, created_by)
            VALUES (:entry_type, :parent_entry_id, :parent_scope, :title, :title_key, :release_date, :image,
                 :description, :attributes, :created_by)');
        $stmt->execute([
            ':entry_type' => $row['entry_type'],
            ':parent_entry_id' => $row['parent_entry_id'],
            ':parent_scope' => $row['parent_scope'],
            ':title' => $row['title'],
            ':title_key' => $row['title_key'],
            ':release_date' => $row['release_date'],
            ':image' => $row['image'],
            ':description' => $row['description'],
            ':attributes' => $row['attributes'],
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
            $this->db->prepare('UPDATE anaa_entries SET ' . implode(', ', $sets) . ' WHERE id = :id')->execute($params);
        }
    }

    /**
     * Filters: q, entry_type, parent_id, status (eligible|ineligible|unset, needs an edition),
     * include_archived.
     */
    public function search(array $filters, int $editionId, int $offset, int $limit): array {
        $params = [':edition_id' => $editionId];
        $where = $this->where($filters, $params);
        $stmt = $this->db->prepare('SELECT ' . self::SELECT . ' ' . self::FROM . $where
            . ' ORDER BY e.title ASC, e.id ASC LIMIT :limit OFFSET :offset');

        foreach ($params as $name => $value) {
            $stmt->bindValue($name, $value, is_int($value) ? PDO::PARAM_INT : PDO::PARAM_STR);
        }

        $stmt->bindValue(':limit', $limit, PDO::PARAM_INT);
        $stmt->bindValue(':offset', $offset, PDO::PARAM_INT);
        $stmt->execute();

        return $stmt->fetchAll(PDO::FETCH_ASSOC);
    }

    public function count(array $filters, int $editionId): int {
        $params = [':edition_id' => $editionId];
        $where = $this->where($filters, $params);
        $stmt = $this->db->prepare('SELECT COUNT(*) ' . self::FROM . $where);

        foreach ($params as $name => $value) {
            $stmt->bindValue($name, $value, is_int($value) ? PDO::PARAM_INT : PDO::PARAM_STR);
        }

        $stmt->execute();

        return (int) $stmt->fetchColumn();
    }

    private function where(array $filters, array &$params): string {
        $where = [];

        if (!empty($filters['q'])) {
            // LIKE wildcards typed by the admin are escaped so they match literally.
            $where[] = 'e.title LIKE :q';
            $params[':q'] = '%' . addcslashes((string) $filters['q'], '%_\\') . '%';
        }

        if (!empty($filters['entry_type'])) {
            $where[] = 'e.entry_type = :entry_type';
            $params[':entry_type'] = (string) $filters['entry_type'];
        }

        if (!empty($filters['parent_id'])) {
            $where[] = 'e.parent_entry_id = :parent_id';
            $params[':parent_id'] = (int) $filters['parent_id'];
        }

        if (empty($filters['include_archived'])) {
            $where[] = 'e.archived_at IS NULL';
        }

        $where[] = match ($filters['status'] ?? null) {
            'eligible' => 'el.is_eligible = 1',
            'ineligible' => 'el.is_eligible = 0',
            'unset' => 'el.id IS NULL',
            default => '1 = 1',
        };

        return ' WHERE ' . implode(' AND ', $where);
    }
}