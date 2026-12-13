<?php
namespace App\Mail\Templates;

class AwardCampaign {
    private const FOOTER = 'You are receiving this because you have an Anime Nigeria account. You can turn off optional emails in your account settings.';

    /** @param list<string> $paragraphs Plain text. Every value is escaped here regardless of where it came from. */
    public static function render(string $name, string $heading, array $paragraphs, string $ctaLabel, string $ctaUrl): string {
        $e = static fn (string $value): string => htmlspecialchars($value, ENT_QUOTES | ENT_SUBSTITUTE, 'UTF-8');
        $name = $e($name);
        $title = $e($heading);
        $label = $e($ctaLabel);
        $url = $e($ctaUrl);
        $footer = $e(self::FOOTER);
        $body = '';

        foreach ($paragraphs as $paragraph) {
            $body .= '<p style="margin: 0 0 16px; color: #a1a1aa; font-size: 15px; line-height: 1.6;">' . $e((string) $paragraph) . '</p>';
        }

        return <<<HTML
            <!DOCTYPE html>
            <html lang="en">
            <head>
                <meta charset="UTF-8">
                <meta name="viewport" content="width=device-width, initial-scale=1.0">
                <title>{$title}</title>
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
                                        <p style="margin: 6px 0 0; color: #888888; font-size: 13px;">Anime Awards</p>
                                    </td>
                                </tr>
                                <tr>
                                    <td style="padding: 16px 28px 28px;">
                                        <h2 style="margin: 0 0 16px; color: #ffffff; font-size: 20px;">{$title}</h2>
                                        <p style="margin: 0 0 16px; color: #a1a1aa; font-size: 15px; line-height: 1.6;">Hi <strong style="color: #ffffff;">{$name}</strong>,</p>
                                        {$body}
                                        <p style="margin: 24px 0;">
                                            <a href="{$url}" style="display: inline-block; padding: 12px 28px; background-color: #DF9A1B; color: #000000; font-size: 15px; font-weight: 700; text-decoration: none; border-radius: 999px;">{$label}</a>
                                        </p>
                                        <hr style="border: none; border-top: 1px solid #232326; margin: 20px 0;">
                                        <p style="margin: 0; color: #888888; font-size: 12px; line-height: 1.6;">{$footer}</p>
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

    /** @param list<string> $paragraphs */
    public static function text(string $name, string $heading, array $paragraphs, string $ctaLabel, string $ctaUrl): string {
        return implode("\n\n", array_merge(
            ["Hi {$name},", $heading],
            array_map('strval', $paragraphs),
            ["{$ctaLabel}: {$ctaUrl}", self::FOOTER]
        ));
    }
}