<?php
use App\Services\AuditService;

$page_title       = 'Audit Logs';
$page_description = 'A record of sensitive administrative activity. Read-only.';

$breadcrumbs = [
    ['label' => 'Dashboard', 'url' => '/home'],
    ['label' => 'Audit Logs', 'url' => null],
];

// The role check runs BEFORE any shell output. The navigation item is not the boundary.
$auditViewer = $auth->guest() ? null : $auth->user();

if ($auditViewer === null) {
    header('Location: /login');
    exit;
}

if (($auditViewer['role'] ?? '') !== 'admin') {
    AuditService::recordThrottled('audit.access_denied', 'audit_log', null, 'denied',
        ['surface' => 'page'], AuditService::actorFrom($auditViewer));
    http_response_code(403);

    if (($auditViewer['role'] ?? '') === 'moderator') {
        $page_title = 'Access denied';
        $page_description = 'Only administrators can view the audit log.';
        require_once __DIR__ . '/partials/header.php';
        ?>
        <main class="akd-content">
            <?php require __DIR__ . '/partials/page-header.php'; ?>
            <div class="akd-admin-panel"><p>Only administrators can view the audit log.</p></div>
        </main>
        <?php
        require_once __DIR__ . '/partials/footer.php';
    } else {
        echo 'Forbidden';
    }

    exit;
}

$page_key = 'audit-logs';

require_once __DIR__ . '/partials/header.php';
$auditCatalog = AuditService::actions();
?>

<main class="akd-content">
    <?php require __DIR__ . '/partials/page-header.php'; ?>

    <div class="akd-admin-audit" id="adminAudit" data-audit-endpoint="/admin/api/audit-logs">
        <form class="akd-admin-audit__filters" id="auditFilters" role="search" novalidate>
            <div class="akd-admin-field akd-admin-audit__q">
                <label class="akd-admin-field__label" for="auditQ">Search</label>
                <input type="search" id="auditQ" name="q" class="akd-admin-field__input" maxlength="100"
                    placeholder="Actor, event or resource" autocomplete="off">
            </div>

            <div class="akd-admin-field">
                <label class="akd-admin-field__label" for="auditAction">Event</label>
                <select id="auditAction" name="action" class="akd-admin-field__input">
                    <option value="">All events</option>
                    <?php foreach ($auditCatalog['actions'] as $key => $definition): ?>
                        <option value="<?= htmlspecialchars($key) ?>"><?= htmlspecialchars($definition['label']) ?></option>
                    <?php endforeach; ?>
                </select>
            </div>

            <div class="akd-admin-field">
                <label class="akd-admin-field__label" for="auditResource">Resource</label>
                <select id="auditResource" name="resource" class="akd-admin-field__input">
                    <option value="">All resources</option>
                    <?php foreach ($auditCatalog['resources'] as $key => $label): ?>
                        <option value="<?= htmlspecialchars($key) ?>"><?= htmlspecialchars($label) ?></option>
                    <?php endforeach; ?>
                </select>
            </div>

            <div class="akd-admin-field">
                <label class="akd-admin-field__label" for="auditOutcome">Outcome</label>
                <select id="auditOutcome" name="outcome" class="akd-admin-field__input">
                    <option value="">Any outcome</option>
                    <option value="success">Success</option>
                    <option value="failure">Failure</option>
                    <option value="denied">Denied</option>
                </select>
            </div>

            <div class="akd-admin-field">
                <label class="akd-admin-field__label" for="auditFrom">From</label>
                <input type="date" id="auditFrom" name="from" class="akd-admin-field__input">
            </div>

            <div class="akd-admin-field">
                <label class="akd-admin-field__label" for="auditTo">To</label>
                <input type="date" id="auditTo" name="to" class="akd-admin-field__input">
            </div>

            <div class="akd-admin-audit__filter-actions">
                <button type="submit" class="akd-admin-btn akd-admin-btn--primary" data-audit-apply>Apply</button>
                <button type="button" class="akd-admin-btn akd-admin-btn--ghost" data-audit-clear>Clear</button>
            </div>
        </form>

        <p class="akd-admin-audit__summary" data-audit-summary aria-live="polite"></p>
        <p class="akd-admin-form__alert" role="alert" data-audit-error hidden></p>

        <div class="akd-admin-audit__panel" data-audit-panel>
            <table class="akd-admin-audit__table">
                <caption class="visually-hidden">Administrative audit log, newest first</caption>
                <thead>
                    <tr>
                        <th scope="col">When</th>
                        <th scope="col">Actor</th>
                        <th scope="col">Event</th>
                        <th scope="col">Resource</th>
                        <th scope="col">Outcome</th>
                        <th scope="col"><span class="visually-hidden">Details</span></th>
                    </tr>
                </thead>
                <tbody data-audit-body></tbody>
            </table>

            <div class="akd-admin-audit__empty" data-audit-empty hidden>
                <i class="fa-regular fa-clipboard" aria-hidden="true"></i>
                <p>No audit records match these filters.</p>
            </div>
        </div>

        <nav class="akd-admin-audit__pager" aria-label="Audit log pages">
            <button type="button" class="akd-admin-btn" data-audit-prev disabled>
                <i class="fa-solid fa-chevron-left" aria-hidden="true"></i> Previous
            </button>
            <span data-audit-page aria-live="polite"></span>
            <button type="button" class="akd-admin-btn" data-audit-next disabled>
                Next <i class="fa-solid fa-chevron-right" aria-hidden="true"></i>
            </button>
        </nav>
    </div>
</main>

<?php require_once __DIR__ . '/partials/footer.php'; ?>

