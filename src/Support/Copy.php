<?php

namespace MM\Aeris\Support;

use InvalidArgumentException;
use Stringable;

class Copy
{
    /**
     * Merge optional package copy files under an isolated extension namespace.
     *
     * @param  string  $namespace  Config-style identifier, such as acme-support.
     * @param  array<string, string>  $files  pages/forms/guides/messages mapped to absolute PHP files.
     * @return void
     */
    public static function registerNamespace(string $namespace, array $files): void
    {
        if (! preg_match('/\A[a-z][a-z0-9_-]{0,119}\z/', $namespace) || $files === []) {
            throw new InvalidArgumentException('Invalid Aeris package copy namespace: '.$namespace);
        }
        $prefix = 'aeris-copy.extensions.'.$namespace;
        foreach ($files as $group => $path) {
            if (! in_array($group, ['pages', 'forms', 'guides', 'messages'], true) || ! is_string($path)
                || ! is_file($path) || ! is_readable($path) || pathinfo($path, PATHINFO_EXTENSION) !== 'php') {
                throw new InvalidArgumentException('Invalid Aeris package copy file: '.$namespace);
            }
            if (app()->configurationIsCached()) {
                if (! is_array(config($prefix.'.'.$group))) {
                    throw new InvalidArgumentException('Rebuild the configuration cache for Aeris package copy: '.$namespace);
                }

                continue;
            }
            $defaults = require $path;
            $file = pathinfo($path, PATHINFO_FILENAME);
            $overrides = config($file, []);
            if (! is_array($defaults) || ! is_array($overrides)) {
                throw new InvalidArgumentException('Aeris package copy must be a hierarchical array: '.$file);
            }
            config([$prefix.'.'.$group => array_replace_recursive($defaults, $overrides)]);
        }
    }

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

        $translated = __($text);

        return strtr(is_string($translated) ? $translated : $text, $replacements);
    }
}
