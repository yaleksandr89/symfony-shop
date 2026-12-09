<?php

declare(strict_types=1);

namespace App\Tests\TestUtils\Commerce;

use App\Commerce\Event\OrderCreatedFromCartEvent;
use RuntimeException;

final class CheckoutEventProbe
{
    /** @var list<OrderCreatedFromCartEvent> */
    private array $events = [];
    private bool $failNextDispatch = false;

    public function __invoke(OrderCreatedFromCartEvent $event): void
    {
        $this->events[] = $event;

        if ($this->failNextDispatch) {
            $this->failNextDispatch = false;

            throw new RuntimeException('Forced post-commit checkout event failure.');
        }
    }

    /** @return list<OrderCreatedFromCartEvent> */
    public function events(): array
    {
        return $this->events;
    }

    public function failNextDispatch(): void
    {
        $this->failNextDispatch = true;
    }
}
