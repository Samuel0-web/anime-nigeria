<?php
namespace App\Mail\Templates;

final class ConfigChanged {
    /** @param list<string> $summary Plain descriptions of WHAT kind of setting changed, never values. */
    public static function render(string $name, string $area, array $summary, string $when, string $actorLabel): string {
        $e = [SecurityLayout::class, 'e'];
        $items = '';

        foreach ($summary as $line) {
            $items .= '<li style="margin:0 0 4px;">' . $e($line) . '</li>';
        }

        $body = '<p style="margin:0 0 12px;">Hi ' . $e($name) . ',</p>'
            . '<p style="margin:0 0 12px;">A protected system setting was changed.</p>'
            . '<table role="presentation" cellpadding="0" cellspacing="0" style="margin:0 0 12px;font-size:15px;">'
            . '<tr><td style="padding:2px 16px 2px 0;color:#6e6e6c;">Area</td><td style="color:#f5f5f2;">' . $e($area) . '</td></tr>'
            . '<tr><td style="padding:2px 16px 2px 0;color:#6e6e6c;">When</td><td style="color:#f5f5f2;">' . $e($when) . '</td></tr>'
            . '<tr><td style="padding:2px 16px 2px 0;color:#6e6e6c;">Changed by</td><td style="color:#f5f5f2;">' . $e($actorLabel) . '</td></tr>'
            . '</table>'
            . ($items !== '' ? '<ul style="margin:0 0 12px;padding-left:20px;">' . $items . '</ul>' : '')
            . '<p style="margin:0;"><strong style="color:#f5f5f2;">If you didn&rsquo;t make this change, investigate right away:</strong> '
            . 'review the Audit Logs, change your password and sign out your other sessions.</p>';

        return SecurityLayout::wrap('A system setting was changed', $body);
    }
}