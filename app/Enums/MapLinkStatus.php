<?php

namespace App\Enums;

enum MapLinkStatus: string
{
    case Found = 'found';
    case NoLocation = 'no_location';
    case Failed = 'failed';
}
