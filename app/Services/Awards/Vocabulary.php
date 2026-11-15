<?php
declare(strict_types=1);

namespace App\Services\Awards;

/** The fixed vocabularies shared by the category and catalogue services. One place, no drift. */
final class Vocabulary {
    public const ENTRY_TYPES = ['anime', 'character', 'openingEnding', 'fight'];
    public const ACCENTS = ['sakura', 'teal', 'crimson', 'gold', 'violet', 'ember'];
    public const GENDERS = ['male', 'female', 'other'];
    public const ROLES = ['lead', 'supporting'];
    public const OE_KINDS = ['opening', 'ending'];
    public const FIGHT_KINDS = ['fight', 'moment'];
    public const ANIME_FORMATS = ['TV Series', 'Movie', 'OVA', 'ONA', 'Special'];

    /** Category filter options per entry type: option => allowed values, or 'bool'. These are the frontend's filter keys. */
    public const FILTERS = [
        'anime' => ['isNew' => 'bool'],
        'character' => ['gender' => self::GENDERS, 'role' => self::ROLES],
        'openingEnding' => ['kind' => self::OE_KINDS],
        'fight' => ['kind' => self::FIGHT_KINDS],
    ];

    /**
     * Does an entry satisfy a category's filter? 'isNew' comes from the edition's eligibility row,
     * every other option from the entry's attributes.
     *
     * @param array<string, mixed>|null $filter
     * @param array<string, mixed> $attributes
     */
    public static function matchesFilter(?array $filter, array $attributes, bool $isNew): bool {
        foreach ($filter ?? [] as $key => $expected) {
            $actual = $key === 'isNew' ? $isNew : ($attributes[$key] ?? null);

            if ($actual !== $expected) {
                return false;
            }
        }

        return true;
    }

    public static function slugify(string $name): string {
        $slug = preg_replace('/[^a-z0-9]+/', '-', mb_strtolower(trim($name))) ?? '';

        return trim($slug, '-');
    }

    /** The identity used to stop duplicate catalogue entries: lowercased, whitespace collapsed, 190 chars. */
    public static function titleKey(string $title): string {
        $key = preg_replace('/\s+/u', ' ', trim($title)) ?? '';

        return mb_substr(mb_strtolower($key), 0, 190);
    }
}