<?php

namespace App\Enums;

enum CashMovementKind: string
{
    case Deposit = 'deposit';
    case Withdrawal = 'withdrawal';
    case Handover = 'handover';
    case Transfer = 'transfer';
    case Count = 'count';
    case SupplierPayment = 'supplier_payment';
    case OnlinePayment = 'online_payment';
}
