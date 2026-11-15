<?php
namespace App\Database\Migrations;
use PDO;

class AddReviewRevisionToAnaaRunoffsTable {
    public function up(PDO $pdo): void {
        // The result revision a keep or void decision was made against. A decision only counts for the
        // revision it was made against: a later revision (for example after another ban) makes it stale,
        // so the runoff must be reviewed again before the results can be confirmed.
        $pdo->exec("ALTER TABLE anaa_runoffs
            ADD COLUMN review_revision_id BIGINT UNSIGNED NULL AFTER reviewed_at,
            ADD CONSTRAINT fk_anaa_runoffs_review_revision FOREIGN KEY (review_revision_id)
                REFERENCES anaa_result_revisions(id) ON DELETE RESTRICT");
    }

    public function down(PDO $pdo): void {
        $pdo->exec("ALTER TABLE anaa_runoffs DROP FOREIGN KEY fk_anaa_runoffs_review_revision, DROP COLUMN review_revision_id");
    }
}