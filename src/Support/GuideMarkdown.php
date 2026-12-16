<?php

namespace MM\Aeris\Support;

use Illuminate\Support\Str;
use InvalidArgumentException;
use RuntimeException;
use Stringable;

final class GuideMarkdown
{
    /**
     * Render a native guide, preferring the application's Markdown override.
     *
     * @param  string  $guide  Dot-separated guide identifier.
     * @param  array<string, scalar|Stringable|null>  $replace  Plain-text values for {{ name }} placeholders.
     * @param  array<string, bool>  $conditions  Visibility of <!-- if:name --> sections.
     * @return string Safe HTML for the existing guide drawer.
     */
    public function render(string $guide, array $replace = [], array $conditions = []): string
    {
        if (! preg_match('/\A[a-z0-9_-]+(?:\.[a-z0-9_-]+)*\z/', $guide)) {
            throw new InvalidArgumentException('Invalid Aeris Markdown guide: '.$guide);
        }
        $relative = str_replace('.', '/', $guide).'.md';
        $path = resource_path('guides/vendor/aeris/'.$relative);
        if (! file_exists($path)) {
            $path = __DIR__.'/../../resources/guides/'.$relative;
        }
        if (! is_file($path) || ! is_readable($path)) {
            throw new RuntimeException('Aeris Markdown guide is missing or unreadable: '.$guide);
        }
        $markdown = file_get_contents($path);
        if ($markdown === false) {
            throw new RuntimeException('Aeris Markdown guide could not be read: '.$guide);
        }
        $markdown = preg_replace_callback('/<!-- if:([a-z][a-z0-9_]*) -->\s*(.*?)<!-- endif -->/s', function (array $match) use ($conditions, $guide): string {
            if (! array_key_exists($match[1], $conditions) || ! is_bool($conditions[$match[1]])) {
                throw new InvalidArgumentException('Missing Aeris guide condition: '.$guide.'.'.$match[1]);
            }

            return $conditions[$match[1]] ? $match[2] : '';
        }, $markdown);
        if (preg_match('/<!--\s*(?:if:|endif\b)/', $markdown)) {
            throw new InvalidArgumentException('Malformed Aeris guide condition: '.$guide);
        }
        $markdown = preg_replace_callback('/\{\{\s*([a-z][a-z0-9_]*)\s*\}\}/', function (array $match) use ($replace, $guide): string {
            if (! array_key_exists($match[1], $replace)) {
                throw new InvalidArgumentException('Missing Aeris guide placeholder: '.$guide.'.'.$match[1]);
            }
            $value = $replace[$match[1]];
            if (! is_scalar($value) && ! $value instanceof Stringable && $value !== null) {
                throw new InvalidArgumentException('Invalid Aeris guide replacement: '.$guide.'.'.$match[1]);
            }

            // Entities keep dynamic values as text, even inside Markdown links or emphasis.
            return strtr((string) $value, [
                '&' => '&amp;', '<' => '&lt;', '>' => '&gt;', '\\' => '&#92;',
                '`' => '&#96;', '*' => '&#42;', '_' => '&#95;', '[' => '&#91;',
                ']' => '&#93;', '(' => '&#40;', ')' => '&#41;', '#' => '&#35;',
                '!' => '&#33;', '|' => '&#124;', '+' => '&#43;', '-' => '&#45;',
                '.' => '&#46;', '=' => '&#61;', '~' => '&#126;', ':' => '&#58;',
                '"' => '&quot;', "'" => '&#39;', "\r" => '&#13;', "\n" => '&#10;',
            ]);
        }, $markdown);

        return Str::markdown($markdown, ['html_input' => 'strip', 'allow_unsafe_links' => false]);
    }
}
