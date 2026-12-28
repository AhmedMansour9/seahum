<?php

namespace App\Enums;

enum AdsBalanceLevel: int
{
    case Normal = 0;
    case Warning = 1;
    case Urgent = 2;
}
