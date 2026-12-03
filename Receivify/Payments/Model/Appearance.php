<?php
/**
 * Receivify for Magento 2 — validation and output of the picker's appearance
 * settings (accent colour and custom CSS).
 *
 * Both values reach the browser, so both are cleaned on SAVE (the backend
 * models in Model/Config/Backend) and again on OUTPUT (here), in case a value
 * was written straight to core_config_data.
 *
 * @license MIT
 */
declare(strict_types=1);

namespace Receivify\Payments\Model;

class Appearance
{
    /** The wrapper class every custom CSS rule is scoped under. */
    public const SCOPE = '.receivify-scope';

    /** Longest custom CSS kept, in bytes. */
    public const MAX_CSS = 10000;

    /** "#rrggbb" or '' (= the stylesheet's default). */
    public static function accent(?string $value): string
    {
        $value = trim((string) $value);
        return preg_match('/^#[0-9a-fA-F]{6}$/', $value) ? strtolower($value) : '';
    }

    /**
     * Custom CSS made safe to place in a <style> element: no `<` at all (so it
     * can never close the element or open a tag), no NUL bytes, no comments
     * (removed so a selector cannot hide inside one), at most MAX_CSS bytes.
     */
    public static function cleanCss(?string $css): string
    {
        $css = str_replace(["\0", '<'], '', (string) $css);
        $css = (string) preg_replace('#/\*.*?\*/#s', '', $css);
        if (strlen($css) > self::MAX_CSS) {
            $css = substr($css, 0, self::MAX_CSS);
        }
        return trim($css);
    }

    /**
     * Prefix every selector with SCOPE, so custom CSS styles the picker and
     * nothing else on the checkout page. Handles plain rules and rules inside
     * @media / @supports; other at-rules (@font-face, @keyframes) are copied
     * unchanged. A selector that already starts with SCOPE is kept as it is.
     */
    public static function scopeCss(string $css): string
    {
        $out = '';
        $len = strlen($css);
        $i = 0;
        while ($i < $len) {
            $open = strpos($css, '{', $i);
            if ($open === false) {
                break;   // trailing text without a block: dropped
            }
            $selector = trim(substr($css, $i, $open - $i));
            $close = self::matchingBrace($css, $open);
            if ($close === -1) {
                break;   // unbalanced: drop the rest rather than emit broken CSS
            }
            $body = substr($css, $open + 1, $close - $open - 1);
            $lower = strtolower($selector);
            if (strpos($lower, '@media') === 0 || strpos($lower, '@supports') === 0) {
                $out .= $selector . '{' . self::scopeCss($body) . '}';
            } elseif ($selector !== '' && $selector[0] === '@') {
                $out .= $selector . '{' . $body . '}';
            } elseif ($selector !== '') {
                $parts = [];
                foreach (explode(',', $selector) as $one) {
                    $one = trim($one);
                    if ($one === '') {
                        continue;
                    }
                    $parts[] = strpos($one, self::SCOPE) === 0 ? $one : self::SCOPE . ' ' . $one;
                }
                if ($parts) {
                    $out .= implode(', ', $parts) . '{' . $body . '}';
                }
            }
            $i = $close + 1;
        }
        return $out;
    }

    /** Position of the `}` closing the `{` at $open, or -1. */
    private static function matchingBrace(string $css, int $open): int
    {
        $depth = 0;
        $len = strlen($css);
        for ($j = $open; $j < $len; $j++) {
            if ($css[$j] === '{') {
                $depth++;
            } elseif ($css[$j] === '}') {
                $depth--;
                if ($depth === 0) {
                    return $j;
                }
            }
        }
        return -1;
    }
}
