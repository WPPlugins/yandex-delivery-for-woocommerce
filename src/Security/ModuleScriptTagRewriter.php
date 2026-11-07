<?php

declare(strict_types=1);

namespace Yandex\Delivery\WooCommerce\Security;

/** Fail-closed rewriter for one complete external script with an exact source. */
final class ModuleScriptTagRewriter
{
    private function __construct()
    {
    }

    public static function rewrite(string $html, string $canonicalSource, bool $prependWhenMissing = false): string
    {
        if ('' === $html || '' === $canonicalSource) {
            return $html;
        }

        $target = self::canonicalScriptOpening($html, $canonicalSource);
        if (null === $target) {
            return $html;
        }

        $opening = substr($html, $target['start'], $target['end'] - $target['start'] + 1);
        if (null === $target['type']) {
            $replacement = $prependWhenMissing
                ? substr_replace($opening, ' type="module"', 7, 0)
                : substr($opening, 0, -1) . ' type="module">';
        } else {
            $type = $target['type'];
            $replacement = substr($opening, 0, $type['name_start'] - $target['start'])
                . 'type="module"'
                . substr($opening, $type['end'] - $target['start']);
        }

        return substr($html, 0, $target['start']) . $replacement . substr($html, $target['end'] + 1);
    }

    /**
     * Locate exactly one complete normal external script element with the exact
     * canonical src. Inline bodies are opaque, so their strings are never tags.
     *
     * @return array{start:int,end:int,type:array{name:string,value:string,name_start:int,end:int}|null}|null
     */
    private static function canonicalScriptOpening(string $html, string $canonicalSource): ?array
    {
        $length = strlen($html);
        $position = 0;
        $target = null;
        while ($position < $length) {
            while ($position < $length && ctype_space($html[ $position ])) {
                ++$position;
            }
            if ($position === $length) {
                break;
            }

            $parsed = self::scriptTagAttributes($html, $position);
            if (null === $parsed) {
                return null;
            }
            $names = [];
            $source = null;
            $type = null;
            foreach ($parsed['attributes'] as $attribute) {
                $name = strtolower($attribute['name']);
                if (isset($names[ $name ])) {
                    return null;
                }
                $names[ $name ] = true;
                if ('src' === $name) {
                    $source = $attribute;
                }
                if ('type' === $name) {
                    $type = $attribute;
                }
            }

            $closingEnd = self::scriptClosingTagEnd($html, $parsed['end'] + 1);
            if (null === $closingEnd) {
                return null;
            }
            if (null !== $source) {
                if ($canonicalSource !== $source['value'] || null !== $target) {
                    return null;
                }
                $target = [ 'start' => $position, 'end' => $parsed['end'], 'type' => $type ];
            }
            $position = $closingEnd + 1;
        }

        return $target;
    }

    /** @return int|null Index of a complete normal closing script tag's >. */
    private static function scriptClosingTagEnd(string $html, int $position): ?int
    {
        $length = strlen($html);
        while ($position < $length) {
            if ('<' !== $html[ $position ]) {
                ++$position;
                continue;
            }
            if (0 !== substr_compare($html, '</script', $position, 8)) {
                ++$position;
                continue;
            }
            $end = $position + 8;
            if ($end === $length) {
                return null;
            }
            if (! ctype_space($html[ $end ]) && '>' !== $html[ $end ]) {
                ++$position;
                continue;
            }
            while ($end < $length && ctype_space($html[ $end ])) {
                ++$end;
            }

            return $end < $length && '>' === $html[ $end ] ? $end : null;
        }

        return null;
    }

    /**
     * @return array{end:int,attributes:array<int,array{name:string,value:string,name_start:int,end:int}>}|null
     */
    private static function scriptTagAttributes(string $html, int $start): ?array
    {
        if (
            0 !== substr_compare($html, '<script', $start, 7)
            || (isset($html[ $start + 7 ]) && ! ctype_space($html[ $start + 7 ]) && '>' !== $html[ $start + 7 ])
        ) {
            return null;
        }

        $attributes = [];
        $length = strlen($html);
        $position = $start + 7;
        while ($position < $length) {
            while ($position < $length && ctype_space($html[ $position ])) {
                ++$position;
            }
            if ($position >= $length || '<' === $html[ $position ] || '/' === $html[ $position ]) {
                return null;
            }
            if ('>' === $html[ $position ]) {
                return [ 'end' => $position, 'attributes' => $attributes ];
            }

            $nameStart = $position;
            while (
                $position < $length
                && ! ctype_space($html[ $position ])
                && ! in_array($html[ $position ], [ '=', '>', '/', '<' ], true)
            ) {
                ++$position;
            }
            if ($nameStart === $position) {
                return null;
            }
            $name = substr($html, $nameStart, $position - $nameStart);
            $nameEnd = $position;
            while ($position < $length && ctype_space($html[ $position ])) {
                ++$position;
            }
            if ($position >= $length || '=' !== $html[ $position ]) {
                $attributes[] = [ 'name' => $name, 'value' => '', 'name_start' => $nameStart, 'end' => $nameEnd ];
                continue;
            }

            ++$position;
            while ($position < $length && ctype_space($html[ $position ])) {
                ++$position;
            }
            if ($position >= $length) {
                return null;
            }
            $quote = $html[ $position ];
            if ('"' === $quote || "'" === $quote) {
                ++$position;
                $valueStart = $position;
                while ($position < $length && $quote !== $html[ $position ]) {
                    ++$position;
                }
                if ($position >= $length) {
                    return null;
                }
                $value = substr($html, $valueStart, $position - $valueStart);
                ++$position;
            } else {
                $valueStart = $position;
                while ($position < $length && ! ctype_space($html[ $position ]) && '>' !== $html[ $position ]) {
                    if (in_array($html[ $position ], [ '<', '"', "'", '`' ], true)) {
                        return null;
                    }
                    ++$position;
                }
                $value = substr($html, $valueStart, $position - $valueStart);
            }

            $attributes[] = [
                'name'       => $name,
                'value'      => html_entity_decode($value, ENT_QUOTES | ENT_HTML5, 'UTF-8'),
                'name_start' => $nameStart,
                'end'        => $position,
            ];
        }

        return null;
    }
}
