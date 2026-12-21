<?php

declare(strict_types=1);

namespace Xm\SymfonyBundle\Model;

/**
 * Collection built for use with classes the implement the ValueObject interface,
 * including UUIDs.
 */
abstract class ValueObjectCollection extends Collection
{
    /** @var ValueObject[] */
    protected array $data = [];

    /**
     * @param ValueObject $element
     */
    #[\Override]
    public function contains(mixed $element, bool $strict = true): bool
    {
        return array_any($this->data, static fn (ValueObject $item): bool => $item->sameValueAs($element));
    }

    /**
     * @param ValueObject $element
     */
    #[\Override]
    public function remove(mixed $element): bool
    {
        foreach ($this->data as $i => $item) {
            if ($item->sameValueAs($element)) {
                unset($this->data[$i]);

                return true;
            }
        }

        return false;
    }

    protected function getComparator(): \Closure
    {
        return static fn (ValueObject $a, ValueObject $b): int => $a->sameValueAs($b) ? 0 : -1;
    }
}
