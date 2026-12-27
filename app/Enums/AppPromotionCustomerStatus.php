<?php

namespace App\Enums;

/**
 * What came of messaging a customer about the customer app. A customer with no status is still waiting for the message.
 */
enum AppPromotionCustomerStatus: string
{
    case Sent = 'sent';
    case Replied = 'replied';
    case OptedOut = 'opted_out';
    case WrongNumber = 'wrong_number';

    public function meansMessaged(): bool
    {
        return in_array($this, [self::Sent, self::Replied], true);
    }
}
