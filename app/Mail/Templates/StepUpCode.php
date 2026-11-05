<?php
namespace App\Mail\Templates;

final class StepUpCode {
    public static function render(string $name, string $code, string $purposeVerb, int $minutes): string {
        $e = [SecurityLayout::class, 'e'];

        $body = '<p style="margin:0 0 12px;">Hi ' . $e($name) . ',</p>'
            . '<p style="margin:0 0 16px;">Use this code to confirm it&rsquo;s you and ' . $e($purposeVerb) . '.</p>'
            . '<p style="margin:0 0 16px;padding:16px;text-align:center;background:#09090b;border-radius:10px;'
            . 'font-family:Consolas,Menlo,monospace;font-size:32px;letter-spacing:10px;color:#f5f5f2;">' . $e($code) . '</p>'
            . '<p style="margin:0 0 12px;">The code expires in <strong style="color:#f5f5f2;">' . $minutes . ' minutes</strong> and works once.</p>'
            . '<p style="margin:0 0 12px;"><strong style="color:#f5f5f2;">Never share this code</strong> with anyone. Anime Nigeria staff will never ask for it.</p>'
            . '<p style="margin:0;">If you didn&rsquo;t start this, you can ignore this email. Nothing will change.</p>';

        return SecurityLayout::wrap('Your verification code', $body);
    }
}