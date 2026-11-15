<?php
declare(strict_types=1);

if (PHP_SAPI !== 'cli') {
    fwrite(STDERR, "This script must be run from the command line.\n");
    exit(1);
}

require_once __DIR__ . '/../vendor/autoload.php';

use App\Services\Awards\DailyWindow;

$pass = 0;
$fail = 0;

$check = function (string $name, bool $ok) use (&$pass, &$fail): void {
    $ok ? $pass++ : $fail++;
    fwrite($ok ? STDOUT : STDERR, ($ok ? '  PASS  ' : '  FAIL  ') . $name . PHP_EOL);
};

$throws = static function (callable $fn): bool {
    try {
        $fn();
        return false;
    } catch (\InvalidArgumentException) {
        return true;
    }
};

$period = DailyWindow::periodFromDays('2026-11-10', '2026-11-12');
$check('period opens at first day 06:00 UTC', $period['opens_at'] === '2026-11-10 06:00:00');
$check('period closes at last day + 1 00:00 UTC', $period['closes_at'] === '2026-11-13 00:00:00');

$opens = DailyWindow::parse($period['opens_at']);
$closes = DailyWindow::parse($period['closes_at']);
$at = static fn (string $now, ?string $early = null): array => DailyWindow::state(
    $opens, $closes, $early === null ? null : DailyWindow::parse($early), DailyWindow::parse($now)
);

$s = $at('2026-11-09 23:59:59');
$check('before the period: scheduled, not accepting, next open is first day 06:00',
    $s['period'] === 'scheduled' && !$s['accepting'] && $s['next_opens_at'] === '2026-11-10T06:00:00Z');

$s = $at('2026-11-10 05:59:59');
$check('first day 05:59:59 is still scheduled', $s['period'] === 'scheduled' && !$s['accepting']);

$s = $at('2026-11-10 06:00:00');
$check('first day 06:00:00 accepts, closes at midnight, next open tomorrow 06:00',
    $s['accepting'] && $s['day'] === '2026-11-10'
    && $s['window_closes_at'] === '2026-11-11T00:00:00Z' && $s['next_opens_at'] === '2026-11-11T06:00:00Z');

$check('23:59:59 still accepts', $at('2026-11-10 23:59:59')['accepting']);

$s = $at('2026-11-11 00:00:00');
$check('00:00:00 is between windows: active period, not accepting, next open 06:00',
    $s['period'] === 'active' && !$s['accepting'] && $s['window_closes_at'] === null
    && $s['next_opens_at'] === '2026-11-11T06:00:00Z');

$check('05:59:59 does not accept', !$at('2026-11-11 05:59:59')['accepting']);
$check('06:00:00 accepts again', $at('2026-11-11 06:00:00')['accepting']);

$s = $at('2026-11-12 23:59:59');
$check('last day 23:59:59 accepts and there is no next opening',
    $s['accepting'] && $s['window_closes_at'] === '2026-11-13T00:00:00Z' && $s['next_opens_at'] === null);

$s = $at('2026-11-13 00:00:00');
$check('closes_at itself is closed', $s['period'] === 'closed' && !$s['accepting'] && $s['next_opens_at'] === null);

$s = $at('2026-11-11 11:59:59', '2026-11-11 12:00:00');
$check('early close shortens the current window',
    $s['accepting'] && $s['window_closes_at'] === '2026-11-11T12:00:00Z' && $s['next_opens_at'] === null);
$check('the early close instant is closed', $at('2026-11-11 12:00:00', '2026-11-11 12:00:00')['period'] === 'closed');
$check('an early-close value after closes_at is ignored',
    $at('2026-11-13 00:00:00', '2026-11-20 00:00:00')['period'] === 'closed'
    && $at('2026-11-12 23:00:00', '2026-11-20 00:00:00')['accepting']);

$lagos = new DateTimeZone('Africa/Lagos');
$check('Lagos 07:30 is 06:30 UTC: accepting',
    DailyWindow::state($opens, $closes, null, new DateTimeImmutable('2026-11-11 07:30:00', $lagos))['accepting']);
$check('Lagos 06:30 is 05:30 UTC: not accepting',
    !DailyWindow::state($opens, $closes, null, new DateTimeImmutable('2026-11-11 06:30:00', $lagos))['accepting']);

$late = DailyWindow::state($opens, $closes, null, new DateTimeImmutable('2026-11-11 00:30:00', $lagos));
$check('Lagos 00:30 on the 11th is 23:30 UTC on the 10th: day is the UTC date', $late['day'] === '2026-11-10' && $late['accepting']);
$check('dayOf() converts to UTC', DailyWindow::dayOf(new DateTimeImmutable('2026-11-11 00:30:00', $lagos)) === '2026-11-10');

$check('last day before first day is rejected', $throws(fn () => DailyWindow::periodFromDays('2026-11-12', '2026-11-10')));
$check('impossible day is rejected', $throws(fn () => DailyWindow::parseDay('2026-02-31')));
$check('date without a time is rejected by parse()', $throws(fn () => DailyWindow::parse('2026-11-10')));

echo PHP_EOL . "Passed: {$pass}, Failed: {$fail}" . PHP_EOL;
exit($fail === 0 ? 0 : 1);