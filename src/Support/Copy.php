<?php

namespace MM\Aeris\Support;

use InvalidArgumentException;
use Stringable;

class Copy
{
    /**
     * Resolve plain-text interface copy and substitute named placeholders.
     *
     * @param  string  $key  Page and element key below aeris-copy.
     * @param  array<string, scalar|Stringable|null>  $replace  Values for :name placeholders.
     * @return string Unescaped text; Blade callers must escape the result.
     */
    public static function text(string $key, array $replace = []): string
    {
        $text = config('aeris-copy.'.$key);
        if (! is_string($text)) {
            throw new InvalidArgumentException('Aeris copy must be a string: '.$key);
        }
        $replacements = [];
        foreach ($replace as $name => $value) {
            if (! is_scalar($value) && ! $value instanceof Stringable && $value !== null) {
                throw new InvalidArgumentException('Invalid Aeris copy replacement: '.$name);
            }
            $replacements[':'.$name] = (string) $value;
        }

        return strtr($text, $replacements);
    }
}
