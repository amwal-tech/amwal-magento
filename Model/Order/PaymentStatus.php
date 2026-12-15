<?php
declare(strict_types=1);

namespace Amwal\Payments\Model\Order;

/**
 * Lifecycle of a row in the amwal_payment table.
 */
enum PaymentStatus: string
{
    /** Payment link created, waiting for the customer / webhook. */
    case Pending = 'pending';

    /** A request (return page or webhook) is placing the order right now. */
    case Processing = 'processing';

    /** Order placed and invoiced. */
    case Paid = 'paid';

    /** Money was taken but we could not complete the order automatically; needs a human. */
    case Review = 'review';

    case Refunded = 'refunded';

    /** The payment link expired unpaid (webhook payment_link.expired). A late payment can still be claimed. */
    case Expired = 'expired';
}
