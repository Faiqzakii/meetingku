<?php

/**
 * The goal of this file is to allow developers a location
 * where they can overwrite core procedural functions and
 * replace them with their own. This file is loaded during
 * the bootstrap process and is called during the framework's
 * execution.
 *
 * This can be looked at as a `master helper` file that is
 * loaded early on, and may also contain additional functions
 * that you'd like to use throughout your entire application
 *
 * @see: https://codeigniter.com/user_guide/extending/common.html
 */

if (! function_exists('bool_val')) {
    /**
     * Normalize a boolean-like value from any source (Postgres, MySQL, form input).
     *
     * Postgres BOOLEAN columns return as the strings 't'/'f' through PDO, while
     * MySQL TINYINT(1) returns as '0'/'1'. A naive (bool) cast on 'f' yields true
     * because non-empty strings are truthy in PHP, which has caused authorization
     * bypass bugs in this project. Use this helper anywhere a DB-backed boolean
     * may be evaluated.
     *
     * Recognized truthy: true, 1, '1', 't', 'true', 'y', 'yes', 'on'.
     * Recognized falsy:  false, 0, '0', 'f', 'false', 'n', 'no', 'off', '', null.
     */
    function bool_val(mixed $value): bool
    {
        if (is_bool($value)) {
            return $value;
        }

        if ($value === null) {
            return false;
        }

        if (is_int($value) || is_float($value)) {
            return (int) $value !== 0;
        }

        if (is_string($value)) {
            $normalized = strtolower(trim($value));

            return in_array($normalized, ['1', 't', 'true', 'y', 'yes', 'on'], true);
        }

        return (bool) $value;
    }
}

if (! function_exists('user_initials')) {
    /**
     * Extract 1–2 display initials from a user name safely across Unicode,
     * grapheme clusters (emoji/ZWJ), whitespace, and generational suffixes.
     */
    function user_initials(?string $name): string
    {
        $clean = trim((string) preg_replace('/\s+/u', ' ', (string) $name));
        if ($clean === '') {
            return '?';
        }

        $firstGrapheme = static function (string $word): string {
            if (function_exists('grapheme_substr')) {
                $g = grapheme_substr($word, 0, 1);
                if (is_string($g) && $g !== '') {
                    return mb_strtoupper($g, 'UTF-8');
                }
            }
            if (preg_match('/\X/u', $word, $m)) {
                return mb_strtoupper($m[0], 'UTF-8');
            }
            return mb_strtoupper(mb_substr($word, 0, 1, 'UTF-8'), 'UTF-8');
        };

        $words = preg_split('/\s+/u', $clean, -1, PREG_SPLIT_NO_EMPTY) ?: [];
        // Drop trailing generational suffixes (Jr, Sr, II, III, IV) when multiple words exist
        $suffixes = ['jr', 'jr.', 'sr', 'sr.', 'ii', 'iii', 'iv', 'v'];
        while (count($words) > 1 && in_array(mb_strtolower(end($words), 'UTF-8'), $suffixes, true)) {
            array_pop($words);
        }

        // Skip leading non-letter emoji/symbol tokens if a real word follows
        $letterWords = array_values(array_filter(
            $words,
            static fn(string $w): bool => (bool) preg_match('/\p{L}/u', $w)
        ));
        if ($letterWords !== []) {
            $words = $letterWords;
        }

        if (count($words) >= 2) {
            return $firstGrapheme($words[0]) . $firstGrapheme($words[count($words) - 1]);
        }

        // Single word (e.g. "Jo", "J", "王秀英"): up to 2 graphemes
        $word = $words[0];
        if (preg_match_all('/\X/u', $word, $matches) && ! empty($matches[0])) {
            $slice = array_slice($matches[0], 0, 2);
            return mb_strtoupper(implode('', $slice), 'UTF-8');
        }

        return mb_strtoupper(mb_substr($word, 0, 2, 'UTF-8'), 'UTF-8');
    }
}
