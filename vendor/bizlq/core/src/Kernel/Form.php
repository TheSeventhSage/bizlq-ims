<?php
declare(strict_types=1);

namespace Bizlq\Core\Kernel;

use Bizlq\Core\Money;
use Bizlq\Core\Phone;

// Validates input against rules; keeps old input and errors.
final class Form
{
    public const OLD_KEY = 'form_old';
    public const ERR_KEY = 'form_errors';

    /** @var array<string,mixed> */
    public array $values = [];
    /** @var array<string,string> */
    public array $errors = [];

    /**
     * Rules per field, e.g. 'required|int|min:1' or 'money' or 'in:cash,pos'.
     * @param array<string,string> $rules
     * @param array<string,string> $labels
     */
    public static function check(array $input, array $rules, array $labels = []): self
    {
        $f = new self();
        foreach ($rules as $field => $spec) {
            $label = $labels[$field] ?? ucfirst(str_replace('_', ' ', $field));
            $raw = $input[$field] ?? null;
            $parts = explode('|', $spec);
            $required = in_array('required', $parts, true);
            if (is_array($raw) && !in_array('array', $parts, true)) { $f->errors[$field] = "{$label} is not valid."; continue; }
            $value = is_string($raw) ? trim($raw) : $raw;
            if ($value === null || $value === '') {
                if ($required) $f->errors[$field] = "{$label} is required.";
                else $f->values[$field] = null;
                continue;
            }
            foreach ($parts as $rule) {
                [$name, $arg] = array_pad(explode(':', $rule, 2), 2, null);
                $err = self::apply($name, $arg, $value, $label);
                if ($err !== null) { $f->errors[$field] = $err; continue 2; }
            }
            $f->values[$field] = $value;
        }
        return $f;
    }

    public function ok(): bool { return !$this->errors; }

    public function get(string $field, mixed $default = null): mixed { return $this->values[$field] ?? $default; }

    // Store for the next request so the form can redisplay.
    public function flashTo(Session $s, array $input): void
    {
        $s->set(self::OLD_KEY, array_map(fn($v) => is_scalar($v) ? (string)$v : $v, array_diff_key($input, ['csrf_token' => 1, 'password' => 1, 'password_confirm' => 1])));
        $s->set(self::ERR_KEY, $this->errors);
    }

    /** @return array{0:array,1:array} old input and errors from the last failed post */
    public static function recall(Session $s): array
    {
        return [(array)$s->pull(self::OLD_KEY, []), (array)$s->pull(self::ERR_KEY, [])];
    }

    private static function apply(string $name, ?string $arg, mixed &$value, string $label): ?string
    {
        switch ($name) {
            case 'required':
            case 'array':
                return null;
            case 'int':
                if (!preg_match('/^-?\d{1,15}$/', (string)$value)) return "{$label} must be a whole number.";
                $value = (int)$value;
                return null;
            case 'qty':
                if (!preg_match('/^\d+(\.\d{1,4})?$/', (string)$value)) return "{$label} must be a number with at most 4 decimals.";
                return null;
            case 'money':
                // Money::parse strips junk silently; check the shape first.
                $plain = str_replace([' ', '₦'], '', (string)$value);
                if (!preg_match('/^-?(\d{1,3}(,\d{3})+|\d+)(\.\d{1,2})?$/', $plain) || strlen(preg_replace('/\D/', '', $plain)) > 15) return "{$label} is not a valid amount.";
                $value = Money::parse(str_replace(['₦', ','], '', (string)$value));
                return null;
            case 'min':
                return (is_int($value) || is_float($value) ? $value : (float)$value) < (float)$arg ? "{$label} must be at least {$arg}." : null;
            case 'max':
                return (is_int($value) || is_float($value) ? $value : (float)$value) > (float)$arg ? "{$label} must be at most {$arg}." : null;
            case 'len':
                return mb_strlen((string)$value) > (int)$arg ? "{$label} must be at most {$arg} characters." : null;
            case 'in':
                return in_array((string)$value, explode(',', (string)$arg), true) ? null : "{$label} is not one of the allowed choices.";
            case 'date':
                $d = \DateTimeImmutable::createFromFormat('!Y-m-d', (string)$value);
                return $d && $d->format('Y-m-d') === $value ? null : "{$label} must be a date (YYYY-MM-DD).";
            case 'email':
                if (!filter_var((string)$value, FILTER_VALIDATE_EMAIL)) return "{$label} must be an email address.";
                $value = strtolower((string)$value);
                return null;
            case 'phone':
                $p = Phone::normalize((string)$value);
                if ($p === null) return "{$label} is not a valid Nigerian mobile number.";
                $value = $p;
                return null;
            default:
                throw new \InvalidArgumentException("Unknown rule '{$name}'.");
        }
    }
}
