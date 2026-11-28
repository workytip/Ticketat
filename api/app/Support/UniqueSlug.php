<?php

namespace App\Support;

use Illuminate\Database\Eloquent\Builder;
use Illuminate\Support\Str;

/**
 * "Cairo Jazz" → cairo-jazz, then cairo-jazz-2, cairo-jazz-3... if taken.
 */
final class UniqueSlug
{
    /**
     * @param  Builder<*>  $query  Query on the table that holds the slugs (without tenant scope when slugs are global).
     */
    public static function for(string $text, Builder $query, string $fallback = 'item'): string
    {
        $base = Str::slug($text) ?: $fallback;
        $slug = $base;

        for ($i = 2; (clone $query)->where('slug', $slug)->exists(); $i++) {
            $slug = "{$base}-{$i}";
        }

        return $slug;
    }
}
