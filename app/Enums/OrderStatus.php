<?php

declare(strict_types=1);

namespace App\Enums;

enum OrderStatus: string
{
    case Pending = 'pending';
    case Confirmed = 'confirmed';
    case Processing = 'processing';
    case Shipped = 'shipped';
    case Delivered = 'delivered';
    case Cancelled = 'cancelled';

    /**
     * @return array<int, string>
     */
    public static function values(): array
    {
        return array_column(self::cases(), 'value');
    }

    /**
     * Where an order may go from here.
     *
     * The lifecycle only moves forwards, and cancellation is available until
     * the parcel is with the courier. Allowing a shipped order back to
     * "processing", or a delivered one to "cancelled", would let the record
     * contradict what physically happened — and the history table would show
     * an order travelling backwards in time.
     *
     * @return array<int, self>
     */
    public function allowedTransitions(): array
    {
        return match ($this) {
            self::Pending => [self::Confirmed, self::Cancelled],
            self::Confirmed => [self::Processing, self::Cancelled],
            self::Processing => [self::Shipped, self::Cancelled],
            self::Shipped => [self::Delivered],

            // Both final: nothing follows a delivery or a cancellation.
            self::Delivered, self::Cancelled => [],
        };
    }

    public function canTransitionTo(self $status): bool
    {
        return in_array($status, $this->allowedTransitions(), true);
    }

    /**
     * Delivered and cancelled are the two ways an order stops moving.
     */
    public function isFinal(): bool
    {
        return $this->allowedTransitions() === [];
    }

    /**
     * Cancelling is the only transition that puts stock back on the shelf.
     */
    public function releasesStock(): bool
    {
        return $this === self::Cancelled;
    }

    public function label(): string
    {
        return ucfirst($this->value);
    }
}
