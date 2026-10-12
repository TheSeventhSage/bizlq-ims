<?php
declare(strict_types=1);

namespace Bizlq\Core\Kernel;

// Every setting a module declares: type, default, allowed values, ability.
final class SettingsSchema
{
    public const TYPES = ['bool', 'int', 'money', 'string', 'enum', 'list', 'json'];

    /** @var array<string,array{type:string,default:mixed,allowed:?array,ability:string,section:string,label:string,help:string,min:?int,max:?int}> */
    private array $defs = [];

    public function define(string $key, string $type, mixed $default, string $section, string $label, string $ability = 'settings.manage',
                           ?array $allowed = null, string $help = '', ?int $min = null, ?int $max = null): self
    {
        if (!in_array($type, self::TYPES, true)) throw new \InvalidArgumentException("Unknown setting type '{$type}'.");
        if (isset($this->defs[$key])) throw new \LogicException("Setting '{$key}' is declared twice.");
        if ($type === 'enum' && !$allowed) throw new \LogicException("Enum setting '{$key}' needs allowed values.");
        $this->defs[$key] = compact('type', 'default', 'allowed', 'ability', 'section', 'label', 'help', 'min', 'max');
        [$ok] = $this->validate($key, $default);
        if (!$ok) throw new \LogicException("Default of '{$key}' fails its own rule.");
        return $this;
    }

    public function has(string $key): bool { return isset($this->defs[$key]); }

    /** @return array{type:string,default:mixed,allowed:?array,ability:string,section:string,label:string,help:string,min:?int,max:?int} */
    public function def(string $key): array
    {
        return $this->defs[$key] ?? throw new \InvalidArgumentException("Unknown setting '{$key}'.");
    }

    /** @return array<string,array> */
    public function all(): array { return $this->defs; }

    /** @return array{0:bool,1:mixed} ok and the clean value, or false and an error message */
    public function validate(string $key, mixed $value): array
    {
        $d = $this->def($key);
        switch ($d['type']) {
            case 'bool':
                if (is_bool($value)) return [true, $value];
                if ($value === null) return [true, false];
                if (in_array($value, [1, 0, '1', '0', 'on', 'off', 'true', 'false', ''], true)) return [true, in_array($value, [1, '1', 'on', 'true'], true)];
                return [false, 'must be on or off'];
            case 'int':
            case 'money':
                if (is_string($value) && preg_match('/^-?\d{1,15}$/', trim($value))) $value = (int)$value;
                if (!is_int($value)) return [false, 'must be a whole number'];
                if ($d['min'] !== null && $value < $d['min']) return [false, "must be at least {$d['min']}"];
                if ($d['max'] !== null && $value > $d['max']) return [false, "must be at most {$d['max']}"];
                return [true, $value];
            case 'string':
                if (!is_scalar($value)) return [false, 'must be text'];
                $value = trim((string)$value);
                if ($d['max'] !== null && mb_strlen($value) > $d['max']) return [false, "must be at most {$d['max']} characters"];
                return [true, $value];
            case 'enum':
                foreach ($d['allowed'] as $a) if ((string)$a === (is_scalar($value) ? (string)$value : null)) return [true, $a];
                return [false, 'is not one of the allowed choices'];
            case 'list':
                if (!is_array($value) || array_filter($value, fn($v) => !is_string($v))) return [false, 'must be a list of text'];
                $value = array_values(array_unique(array_filter(array_map('trim', $value), fn($v) => $v !== '')));
                if ($d['allowed'] && array_diff($value, $d['allowed'])) return [false, 'contains a value that is not allowed'];
                return [true, $value];
            default:
                return [true, $value];
        }
    }
}
