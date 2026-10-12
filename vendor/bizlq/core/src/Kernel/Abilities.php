<?php
declare(strict_types=1);

namespace Bizlq\Core\Kernel;

// A user's granted abilities, expanded through the app's implication map.
final class Abilities
{
    /** @var array<string,true> */
    private array $set = [];

    /**
     * @param list<string> $granted
     * @param array<string,list<string>> $implies ability => abilities it includes
     * @param array<string,mixed> $limits ability => limit value
     */
    public function __construct(array $granted, array $implies = [], private bool $all = false, private array $limits = [])
    {
        $queue = $granted;
        while ($queue) {
            $a = array_pop($queue);
            if (isset($this->set[$a])) continue;
            $this->set[$a] = true;
            foreach ($implies[$a] ?? [] as $b) $queue[] = $b;
        }
    }

    public static function none(): self { return new self([]); }

    public function has(string $ability): bool { return $this->all || isset($this->set[$ability]); }

    public function isAll(): bool { return $this->all; }

    // Null means no limit; owners have none.
    public function limit(string $ability): mixed
    {
        if ($this->all) return null;
        return $this->limits[$ability] ?? null;
    }

    /** @return list<string> */
    public function toList(): array { return array_keys($this->set); }
}
