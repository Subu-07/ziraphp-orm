<?php

declare(strict_types=1);

namespace ZiraPHP\Orm\Support;

/**
 * Naming helpers for table and key names. English rules only; set the name
 * explicitly when a guess is wrong.
 *
 * @internal
 */
final class Inflector
{
    private const IRREGULAR = [
        'person' => 'people',
        'man' => 'men',
        'woman' => 'women',
        'child' => 'children',
        'mouse' => 'mice',
        'goose' => 'geese',
    ];

    private const UNCOUNTABLE = ['data', 'equipment', 'information', 'media', 'news', 'series', 'species', 'staff'];

    /** "BlogPost" → "blog_post". */
    public static function snake(string $value): string
    {
        $value = (string) preg_replace('/(?<=[a-z0-9])(?=[A-Z])|(?<=[A-Z])(?=[A-Z][a-z])/', '_', $value);

        return strtolower((string) preg_replace('/[\s\-]+/', '_', $value));
    }

    /** "blog_post" → "blog_posts", "category" → "categories". Only the last word changes. */
    public static function plural(string $value): string
    {
        $position = strrpos($value, '_');
        $prefix = $position === false ? '' : substr($value, 0, $position + 1);
        $word = $position === false ? $value : substr($value, $position + 1);
        $lower = strtolower($word);

        if (in_array($lower, self::UNCOUNTABLE, true)) {
            return $value;
        }
        if (isset(self::IRREGULAR[$lower])) {
            return $prefix . self::IRREGULAR[$lower];
        }
        if (preg_match('/[^aeiou]y$/i', $word) === 1) {
            return $prefix . substr($word, 0, -1) . 'ies';
        }
        if (preg_match('/(s|x|z|ch|sh)$/i', $word) === 1) {
            return $prefix . $word . 'es';
        }

        return $prefix . $word . 's';
    }

    /** "App\Models\BlogPost" → "BlogPost". */
    public static function classBasename(string $class): string
    {
        $position = strrpos($class, '\\');

        return $position === false ? $class : substr($class, $position + 1);
    }
}
