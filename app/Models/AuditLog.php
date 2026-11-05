<?php
namespace App\Models;
use PDO;

/** Append-only: there is deliberately no update or delete method. */
class AuditLog {
    private const COLUMNS = 'id, UNIX_TIMESTAMP(created_at) AS created_ts, request_id, actor_user_id, actor_label,
        actor_role, action, resource_type, resource_id, outcome, metadata, ip_address';

    public function __construct(private PDO $db) {}

    public function insert(array $row): int {
        $stmt = $this->db->prepare('INSERT INTO admin_audit_logs
                (request_id, actor_user_id, actor_label, actor_role, action, resource_type, resource_id,
                 outcome, metadata, ip_address)
            VALUES (:request_id, :actor_user_id, :actor_label, :actor_role, :action, :resource_type,
                :resource_id, :outcome, :metadata, :ip_address)');
        $stmt->execute([
            ':request_id' => $row['request_id'],
            ':actor_user_id' => $row['actor_user_id'],
            ':actor_label' => $row['actor_label'],
            ':actor_role' => $row['actor_role'],
            ':action' => $row['action'],
            ':resource_type' => $row['resource_type'],
            ':resource_id' => $row['resource_id'],
            ':outcome' => $row['outcome'],
            ':metadata' => $row['metadata'],
            ':ip_address' => $row['ip_address'],
        ]);

        return (int) $this->db->lastInsertId();
    }

    public function search(array $filters, int $limit, int $offset): array {
        [$where, $params] = $this->where($filters);
        $stmt = $this->db->prepare('SELECT ' . self::COLUMNS . " FROM admin_audit_logs {$where}
            ORDER BY id DESC LIMIT :limit OFFSET :offset");

        foreach ($params as $name => $value) {
            $stmt->bindValue($name, $value);
        }

        $stmt->bindValue(':limit', $limit, PDO::PARAM_INT);
        $stmt->bindValue(':offset', $offset, PDO::PARAM_INT);
        $stmt->execute();

        return $stmt->fetchAll(PDO::FETCH_ASSOC);
    }

    public function count(array $filters): int {
        [$where, $params] = $this->where($filters);
        $stmt = $this->db->prepare("SELECT COUNT(*) FROM admin_audit_logs {$where}");
        $stmt->execute($params);

        return (int) $stmt->fetchColumn();
    }

    /** Every value is bound; nothing from the request is ever placed in the SQL text. */
    private function where(array $filters): array {
        $parts = [];
        $params = [];

        if (!empty($filters['q'])) {
            $like = '%' . str_replace(['!', '%', '_'], ['!!', '!%', '!_'], $filters['q']) . '%';
            $parts[] = "(actor_label LIKE :q1 ESCAPE '!' OR action LIKE :q2 ESCAPE '!' OR resource_id LIKE :q3 ESCAPE '!')";
            $params[':q1'] = $params[':q2'] = $params[':q3'] = $like;
        }

        foreach (['action' => 'action', 'resource' => 'resource_type', 'outcome' => 'outcome'] as $key => $column) {
            if (!empty($filters[$key])) {
                $parts[] = "{$column} = :{$key}";
                $params[":{$key}"] = $filters[$key];
            }
        }

        if (!empty($filters['from'])) {
            $parts[] = 'created_at >= :from_at';
            $params[':from_at'] = $filters['from'];
        }

        if (!empty($filters['to'])) {
            $parts[] = 'created_at < :to_at';
            $params[':to_at'] = $filters['to'];
        }

        return [$parts ? 'WHERE ' . implode(' AND ', $parts) : '', $params];
    }
}