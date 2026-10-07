<?php
declare(strict_types=1);

namespace Bizlq\Core;

use RuntimeException;

/**
 * Schema - a small JSON-Schema subset for the golden contract files in contracts/v1/. Both apps validate
 * what they send and what they accept against the same files, so the two sides cannot drift apart silently.
 *
 * Supported keywords: type (one or a list of object, array, string, integer, number, boolean, null),
 * required, properties, items, enum, pattern, minimum, minLength. Unknown properties are allowed on purpose:
 * within a contract major version changes are additive and receivers ignore fields they do not know.
 */
final class Schema
{
    private static ?string $dir = null;

    public static function setDirectory(string $dir): void
    {
        self::$dir = rtrim($dir, '/\\');
    }

    /** Load a contract by name, e.g. "sale.upserted". */
    public static function load(string $name): array
    {
        $dir = self::$dir ?? dirname(__DIR__) . '/contracts/v1';
        $file = $dir . '/' . $name . '.json';
        if (!is_file($file)) throw new RuntimeException("Unknown contract '{$name}'.");
        $d = json_decode((string)file_get_contents($file), true);
        if (!is_array($d)) throw new RuntimeException("Contract '{$name}' is not valid JSON.");
        return $d;
    }

    /** Validate data against a named contract. Returns a list of problems; empty means valid. */
    public static function validate(string $name, mixed $data): array
    {
        $errors = [];
        self::check(self::load($name)['schema'] ?? self::load($name), $data, '$', $errors);
        return $errors;
    }

    /** The golden example stored in a contract file (what a conforming message looks like). */
    public static function example(string $name): mixed
    {
        return self::load($name)['example'] ?? null;
    }

    private static function check(array $schema, mixed $v, string $path, array &$errors): void
    {
        if (isset($schema['type'])) {
            $types = (array)$schema['type'];
            if (!array_filter($types, fn($t) => self::isType($t, $v))) {
                $errors[] = "{$path}: expected " . implode('|', $types) . ', got ' . self::typeName($v);
                return;
            }
        }
        if (isset($schema['enum']) && !in_array($v, $schema['enum'], true)) {
            $errors[] = "{$path}: must be one of " . json_encode($schema['enum']);
        }
        if (is_string($v)) {
            if (isset($schema['pattern']) && !preg_match('/' . str_replace('/', '\/', $schema['pattern']) . '/', $v)) $errors[] = "{$path}: does not match {$schema['pattern']}";
            if (isset($schema['minLength']) && mb_strlen($v) < $schema['minLength']) $errors[] = "{$path}: too short";
        }
        if ((is_int($v) || is_float($v)) && isset($schema['minimum']) && $v < $schema['minimum']) $errors[] = "{$path}: below {$schema['minimum']}";
        if (is_array($v) && self::isAssoc($v)) {
            foreach ($schema['required'] ?? [] as $req) {
                if (!array_key_exists($req, $v)) $errors[] = "{$path}.{$req}: required";
            }
            foreach ($schema['properties'] ?? [] as $k => $sub) {
                if (array_key_exists($k, $v)) self::check($sub, $v[$k], "{$path}.{$k}", $errors);
            }
        } elseif (is_array($v) && isset($schema['items'])) {
            foreach ($v as $i => $item) self::check($schema['items'], $item, "{$path}[{$i}]", $errors);
        }
    }

    private static function isType(string $t, mixed $v): bool
    {
        return match ($t) {
            'object'  => is_array($v) && ($v === [] || self::isAssoc($v)),
            'array'   => is_array($v) && ($v === [] || !self::isAssoc($v)),
            'string'  => is_string($v),
            'integer' => is_int($v),
            'number'  => is_int($v) || is_float($v),
            'boolean' => is_bool($v),
            'null'    => $v === null,
            default   => false,
        };
    }

    private static function typeName(mixed $v): string
    {
        return $v === null ? 'null' : (is_array($v) ? (self::isAssoc($v) ? 'object' : 'array') : gettype($v));
    }

    private static function isAssoc(array $a): bool
    {
        return $a !== [] && array_keys($a) !== range(0, count($a) - 1);
    }
}
