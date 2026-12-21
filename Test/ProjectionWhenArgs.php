<?php

declare(strict_types=1);

namespace Xm\SymfonyBundle\Test;

trait ProjectionWhenArgs
{
    private function whenArgs(array $projectedEvents): callable
    {
        return static function ($eventHandlers) use ($projectedEvents): bool {
            if (!\is_array($eventHandlers)) {
                return false;
            }

            // make sure all events in list are used
            foreach ($projectedEvents as $event) {
                if (!\array_key_exists($event, $eventHandlers)) {
                    return false;
                }
            }

            return array_all($eventHandlers, static fn ($handler, $event): bool => \in_array($event, $projectedEvents, true));
        };
    }
}
