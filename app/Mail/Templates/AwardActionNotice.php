<?php
namespace App\Mail\Templates;

class AwardActionNotice {
    /** @param list<string> $summary Counts and outcomes only. Every value is escaped here regardless. */
    public static function render(string $name, string $did, array $summary, string $when, string $actorLabel): string {
        $e = static fn (string $value): string => htmlspecialchars($value, ENT_QUOTES | ENT_SUBSTITUTE, 'UTF-8');
        $name = $e($name);
        $did = $e($did);
        $when = $e($when);
        $actor = $e($actorLabel);
        $items = '';

        foreach ($summary as $line) {
            $items .= '<li style="margin: 0 0 6px;">' . $e((string) $line) . '</li>';
        }

        $list = $items === '' ? '' : '<ul style="margin: 0 0 20px; padding-left: 20px; color: #a1a1aa; font-size: 14px; line-height: 1.6;">' . $items . '</ul>';

        return <<<HTML
            <!DOCTYPE html>
            <html lang="en">
            <head>
                <meta charset="UTF-8">
                <meta name="viewport" content="width=device-width, initial-scale=1.0">
                <title>Anime Awards security notice</title>
            </head>
            <body style="margin: 0; padding: 0; background-color: #050505; color: #f2f2f2; font-family: -apple-system, BlinkMacSystemFont, 'Segoe UI', Roboto, Helvetica, Arial, sans-serif;">
                <table role="presentation" width="100%" cellpadding="0" cellspacing="0" border="0" style="background-color: #050505;">
                    <tr>
                        <td align="center" style="padding: 20px 10px;">
                            <table role="presentation" width="100%" cellpadding="0" cellspacing="0" border="0" style="max-width: 600px; background-color: #121214; border-radius: 12px; overflow: hidden; border: 1px solid #232326;">
                                <tr><td style="height: 4px; background-color: #DF9A1B; font-size: 1px; line-height: 1px;">&nbsp;</td></tr>
                                <tr>
                                    <td align="center" style="padding: 28px 32px 8px;">
                                        <h1 style="margin: 0; color: #ffffff; font-size: 22px; font-weight: 800;">Anime <span style="color: #DF9A1B;">Nigeria</span></h1>
                                        <p style="margin: 6px 0 0; color: #888888; font-size: 13px;">Anime Awards security notice</p>
                                    </td>
                                </tr>
                                <tr>
                                    <td style="padding: 16px 28px 28px;">
                                        <p style="margin: 0 0 16px; color: #a1a1aa; font-size: 15px; line-height: 1.6;">Hi <strong style="color: #ffffff;">{$name}</strong>,</p>
                                        <p style="margin: 0 0 16px; color: #a1a1aa; font-size: 15px; line-height: 1.6;">
                                            Your account ({$actor}) was used to <strong style="color: #ffffff;">{$did}</strong> on {$when}, after you verified your identity.
                                        </p>
                                        {$list}
                                        <p style="margin: 0 0 16px; color: #a1a1aa; font-size: 13px; line-height: 1.6;">
                                            This was an Anime Awards administrative action. It is not a change to system settings such as email delivery, sign-in or maintenance mode.
                                        </p>
                                        <hr style="border: none; border-top: 1px solid #232326; margin: 20px 0;">
                                        <p style="margin: 0; color: #888888; font-size: 12px; line-height: 1.6;">
                                            If this was you, no action is needed. If it was not, change your password now and tell another administrator straight away.
                                        </p>
                                    </td>
                                </tr>
                            </table>
                            <p style="margin: 20px 0 0; color: #666666; font-size: 11px;">This is an automated email. Please do not reply to this message.</p>
                        </td>
                    </tr>
                </table>
            </body>
            </html>
        HTML;
    }
}