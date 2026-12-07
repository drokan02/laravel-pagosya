<?php

namespace Drokan\PagosYa\Enums;

enum PaymentStatus: string
{
    case Pending = 'pending';
    case Processing = 'processing';
    case Completed = 'completed';
    case Expired = 'expired';
    case Failed = 'failed';
    case Cancelled = 'cancelled';
}
