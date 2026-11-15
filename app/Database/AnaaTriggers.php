<?php
declare(strict_types=1);

namespace App\Database;

use App\Models\AnaaProtectionEvent;
use PDO;

/**
 * Database-level protection for completed ANAA editions. The application protects them too; these
 * triggers mean even a direct SQL change cannot rewrite history.
 *
 *  - Evidence tables: INSERT, UPDATE and DELETE are refused once the edition is in winners or archived.
 *    anaa_winners may be written only while the edition is in voting (publishing writes them, then moves
 *    the phase). A result revision may only ever receive its one confirmation stamp.
 *  - anaa_edition_snapshots: inserts are allowed, UPDATE and DELETE never.
 *  - anaa_editions: the phase cannot move back from winners or archived.
 *  - anaa_protection_events: append-only.
 *
 * Foreign-key actions (an account purge setting user_id to NULL) do not fire triggers, by design.
 */
final class AnaaTriggers {
    private const ORDER = "'coming_soon', 'nominations', 'voting', 'winners', 'archived'";

    /** table => how its rows lead to the edition: a direct edition_id, via the runoff, or via the revision */
    private const EVIDENCE = [
        'anaa_votes' => 'edition',
        'anaa_runoff_votes' => 'edition',
        'anaa_runoffs' => 'edition',
        'anaa_runoff_nominees' => 'runoff',
        'anaa_result_revisions' => 'edition',
        'anaa_result_categories' => 'revision',
        'anaa_results' => 'revision',
        'anaa_winner_resolutions' => 'edition',
        'anaa_winners' => 'edition',
        'anaa_vote_invalidations' => 'edition',
        'anaa_official_nominees' => 'edition',
        'anaa_nomination_snapshots' => 'edition',
    ];

    /** @return array<string, string> trigger name => CREATE TRIGGER statement */
    public static function definitions(): array {
        $defs = [];

        foreach (array_keys(self::EVIDENCE) as $table) {
            $defs += self::evidence($table);
        }

        $defs += self::alwaysImmutable('anaa_edition_snapshots', 'ANAA: edition snapshots are never changed or deleted');
        $defs += self::alwaysImmutable('anaa_protection_events', 'ANAA: protection events are append-only');
        $order = self::ORDER;
        $defs['trg_anaa_editions_bu'] = self::create('trg_anaa_editions_bu', 'BEFORE UPDATE', 'anaa_editions',
            self::guard("OLD.phase IN ('winners', 'archived') AND FIELD(NEW.phase, {$order}) < FIELD(OLD.phase, {$order})",
                'ANAA: an edition cannot move back from winners or archived'));

        return $defs;
    }

    /** @return list<string> */
    public static function names(): array {
        return array_keys(self::definitions());
    }

    /** Drops and re-creates every trigger, so running it again is safe. Throws a PDOException on failure. */
    public static function install(PDO $pdo): int {
        $defs = self::definitions();

        foreach ($defs as $name => $statement) {
            $pdo->exec("DROP TRIGGER IF EXISTS {$name}");
            $pdo->exec($statement);
        }

        return count($defs);
    }

    public static function drop(PDO $pdo): void {
        foreach (self::names() as $name) {
            $pdo->exec("DROP TRIGGER IF EXISTS {$name}");
        }
    }

    /** @return list<string> */
    public static function installed(PDO $pdo): array {
        return array_map('strval', $pdo->query("SELECT TRIGGER_NAME FROM information_schema.TRIGGERS
            WHERE TRIGGER_SCHEMA = DATABASE() AND TRIGGER_NAME LIKE 'trg\\_anaa\\_%'")->fetchAll(PDO::FETCH_COLUMN));
    }

    /**
     * The live state, for the deploy check and the Awards dashboard warning.
     * state: protected (every trigger exists), skipped (missing, and the latest record is a skip) or missing.
     *
     * @return array{state: string, expected: int, missing: list<string>, last_event: ?array<string, mixed>}
     */
    public static function status(PDO $pdo): array {
        $missing = array_values(array_diff(self::names(), self::installed($pdo)));
        $last = (new AnaaProtectionEvent($pdo))->latest();
        $state = $missing === [] ? 'protected' : (($last['event'] ?? '') === 'triggers_skipped' ? 'skipped' : 'missing');

        return ['state' => $state, 'expected' => count(self::names()), 'missing' => $missing, 'last_event' => $last];
    }

    /** Creates and drops a scratch trigger. Null when this database account can create triggers, else the exact error. */
    public static function probe(PDO $pdo): ?array {
        $table = 'anaa_trigger_probe';

        try {
            $pdo->exec("DROP TABLE IF EXISTS {$table}");
            $pdo->exec("CREATE TABLE {$table} (id INT NOT NULL) ENGINE=InnoDB");
            $pdo->exec("CREATE TRIGGER trg_anaa_probe BEFORE INSERT ON {$table} FOR EACH ROW BEGIN SET NEW.id = 1; END");

            return null;
        } catch (\PDOException $e) {
            return self::error($e);
        } finally {
            try {
                $pdo->exec('DROP TRIGGER IF EXISTS trg_anaa_probe');
                $pdo->exec("DROP TABLE IF EXISTS {$table}");
            } catch (\PDOException) {
                // nothing more can be done here
            }
        }
    }

    /** @return array{code: int, message: string} */
    public static function error(\PDOException $e): array {
        return ['code' => (int) ($e->errorInfo[1] ?? 0), 'message' => (string) ($e->errorInfo[2] ?? $e->getMessage())];
    }

    public static function describe(\PDOException $e): string {
        $error = self::error($e);

        return "MySQL error {$error['code']}: {$error['message']}";
    }

    /** A setting from .env, however the environment was loaded. */
    public static function env(string $key): string {
        $value = $_ENV[$key] ?? $_SERVER[$key] ?? getenv($key);

        return is_string($value) ? trim($value) : '';
    }

    // =========================================================================
    // Building the statements
    // =========================================================================
    /** @return array<string, string> */
    private static function evidence(string $table): array {
        $locked = "IN ('winners', 'archived')";
        $message = "ANAA: {$table} is read-only once an edition has winners";
        $new = self::phaseOf($table, 'NEW');
        $old = self::phaseOf($table, 'OLD');
        $insert = $table === 'anaa_winners'
            ? self::guard("IFNULL({$new}, '') <> 'voting'", 'ANAA: winners can only be written while an edition is in voting')
            : self::guard("{$new} {$locked}", $message);
        $update = self::guard("{$old} {$locked}", $message);

        if ($table === 'anaa_result_revisions') {
            $update .= ' ' . self::guard('NOT (OLD.confirmed_at IS NULL AND NEW.confirmed_at IS NOT NULL
                AND NEW.edition_id = OLD.edition_id AND NEW.revision = OLD.revision AND NEW.reason = OLD.reason
                AND NEW.invalidation_id <=> OLD.invalidation_id AND NEW.created_by <=> OLD.created_by
                AND NEW.created_at = OLD.created_at)', 'ANAA: a result revision can only be confirmed, once');
        }

        return [
            "trg_{$table}_bi" => self::create("trg_{$table}_bi", 'BEFORE INSERT', $table, $insert),
            "trg_{$table}_bu" => self::create("trg_{$table}_bu", 'BEFORE UPDATE', $table, $update),
            "trg_{$table}_bd" => self::create("trg_{$table}_bd", 'BEFORE DELETE', $table, self::guard("{$old} {$locked}", $message)),
        ];
    }

    /** @return array<string, string> */
    private static function alwaysImmutable(string $table, string $message): array {
        return [
            "trg_{$table}_bu" => self::create("trg_{$table}_bu", 'BEFORE UPDATE', $table, self::signal($message)),
            "trg_{$table}_bd" => self::create("trg_{$table}_bd", 'BEFORE DELETE', $table, self::signal($message)),
        ];
    }

    /** The SQL that reads the phase of the edition a row belongs to. $row is NEW or OLD. */
    private static function phaseOf(string $table, string $row): string {
        return match (self::EVIDENCE[$table]) {
            'runoff' => "(SELECT e.phase FROM anaa_runoffs r INNER JOIN anaa_editions e ON e.id = r.edition_id WHERE r.id = {$row}.runoff_id)",
            'revision' => "(SELECT e.phase FROM anaa_result_revisions v INNER JOIN anaa_editions e ON e.id = v.edition_id WHERE v.id = {$row}.revision_id)",
            default => "(SELECT phase FROM anaa_editions WHERE id = {$row}.edition_id)",
        };
    }

    private static function signal(string $message): string {
        return "SIGNAL SQLSTATE '45000' SET MESSAGE_TEXT = '{$message}';";
    }

    private static function guard(string $condition, string $message): string {
        return "IF {$condition} THEN " . self::signal($message) . ' END IF;';
    }

    private static function create(string $name, string $when, string $table, string $body): string {
        return "CREATE TRIGGER {$name} {$when} ON {$table} FOR EACH ROW BEGIN {$body} END";
    }
}