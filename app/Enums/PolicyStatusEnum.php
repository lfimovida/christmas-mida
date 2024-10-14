<?php

namespace App\Enums;


enum PolicyStatusEnum: int
{
    case APPROVED = 1;
    case CANCELED = 2;
    case PENDING_ACCEPTANCE = 3;
    case PENDING_MEDICAL = 4;
    case PENDING_ELEMENTS = 5;
    case REFUSED = 6;
}
