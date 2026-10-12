<?php
declare(strict_types=1);

namespace Bizlq\Core\Kernel;

// Synchronous dispatcher; listeners run inside the caller's transaction.
final class Events
{
    /** @var array<class-string,list<callable>> */
    private array $listeners = [];

    /** @param class-string $event */
    public function listen(string $event, callable $listener): void
    {
        $this->listeners[$event][] = $listener;
    }

    // Exact class first, then parents and interfaces.
    public function dispatch(object $event): object
    {
        $types = array_merge([get_class($event)], array_values(class_parents($event)), array_values(class_implements($event)));
        foreach ($types as $t) {
            foreach ($this->listeners[$t] ?? [] as $l) $l($event);
        }
        return $event;
    }

    /** @param class-string $event */
    public function hasListeners(string $event): bool { return !empty($this->listeners[$event]); }
}
