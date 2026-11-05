<?php
namespace App\Mail\Templates;

/** Plain, table-based layout shared by the security emails (inline styles for mail clients). */
final class SecurityLayout {
    public static function e(string $value): string {
        return htmlspecialchars($value, ENT_QUOTES | ENT_SUBSTITUTE, 'UTF-8');
    }

    public static function wrap(string $heading, string $bodyHtml): string {
        $heading = self::e($heading);

        return '<!DOCTYPE html><html lang="en"><body style="margin:0;padding:24px;background:#09090b;'
            . 'font-family:Arial,Helvetica,sans-serif;color:#f5f5f2;">'
            . '<table role="presentation" width="100%" cellpadding="0" cellspacing="0"><tr><td align="center">'
            . '<table role="presentation" width="560" cellpadding="0" cellspacing="0" style="max-width:560px;width:100%;'
            . 'background:#131317;border:1px solid #2a2a31;border-radius:14px;">'
            . '<tr><td style="padding:28px 28px 8px;"><div style="font-size:12px;letter-spacing:1px;'
            . 'text-transform:uppercase;color:#DF9A1B;">Anime Nigeria</div>'
            . '<h1 style="margin:8px 0 0;font-size:22px;line-height:1.3;color:#f5f5f2;">' . $heading . '</h1></td></tr>'
            . '<tr><td style="padding:12px 28px 28px;font-size:15px;line-height:1.6;color:#b3b3af;">' . $bodyHtml . '</td></tr>'
            . '</table></td></tr></table></body></html>';
    }
}