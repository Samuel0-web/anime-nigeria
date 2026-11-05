<?php
namespace App\Support;

/**
 * Help Centre wrapper around the Blog sanitiser: callouts on, images off (the resolver drops every
 * image), plus the internal reading-time estimate. The stored HTML stays undecorated; decorate() runs
 * when the member-facing cache entry is built.
 */
final class HelpHtml {
    public const MAX_BYTES = BlogHtml::MAX_BYTES;

    /** @return array{html:string,text:string,words:int,headings:array,read_seconds:int} */
    public static function process(string $dirty): array {
        $r = BlogHtml::process($dirty, static fn (string $src): ?string => null, true);
        $seconds = (int) ceil($r['words'] / BlogHtml::WORDS_PER_MINUTE * 60);

        return $r + ['read_seconds' => min(65535, $seconds)];
    }

    public static function decorate(string $html): string {
        $html = strtr($html, [
            '<p>' => '<p class="akd-article__paragraph">',
            '<ul>' => '<ul class="akd-article__list">',
            '<ol>' => '<ol class="akd-article__steps">',
            '<blockquote>' => '<blockquote class="akd-article__quote">',
            '<aside data-callout="note">' => '<aside class="akd-article__note" data-callout="note">',
            '<hr>' => '<hr class="akd-article__rule">',
        ]);

        return preg_replace('/<h([23]) id=/', '<h$1 class="akd-article__heading" id=', $html) ?? $html;
    }
}