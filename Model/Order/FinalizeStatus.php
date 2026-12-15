<?php
declare(strict_types=1);

namespace Amwal\Payments\Model\Order;

enum FinalizeStatus: string
{
    /** Order placed and invoiced (now or earlier). */
    case Paid = 'paid';

    /** Payment not final yet (pending at the bank, or another request is processing it). */
    case Pending = 'pending';

    /** The payment failed; nothing was created. */
    case Failed = 'failed';

    /** Paid, then refunded (fully) on Amwal's side; the order is closed. */
    case Refunded = 'refunded';

    /** Paid at Amwal but needs manual review (amount mismatch, cart changed, ...). */
    case Review = 'review';
}
