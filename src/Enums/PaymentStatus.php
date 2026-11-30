<?php

namespace Workytip\EgyptPayments\Enums;

/**
 * The state of a payment, the same for every gateway (each gateway's own words are mapped
 * to these in its class).
 */
enum PaymentStatus: string
{
    /** Started, not finished (customer still paying, wallet or kiosk payment waiting). */
    case Pending = 'pending';

    /** The money was taken. */
    case Succeeded = 'succeeded';

    /** Declined, cancelled or expired. The customer can try again with a new checkout. */
    case Failed = 'failed';

    /** Money given back, fully or partly (see the amount). */
    case Refunded = 'refunded';

    /** Cancelled before settlement (same day); no money moved. */
    case Voided = 'voided';

    /** A notification that is not a payment result (a saved-card token, an event type this package does not use). */
    case Ignored = 'ignored';

    public function isFinal(): bool
    {
        return $this !== self::Pending && $this !== self::Ignored;
    }
}
