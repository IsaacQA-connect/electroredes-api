<?php

namespace App\Enums;

enum LogisticsStatus: string
{
    case PREPARING = 'PREPARING';
    case READY_FOR_DISPATCH = 'READY_FOR_DISPATCH';
    case SHIPPED = 'SHIPPED';
    case DELIVERED = 'DELIVERED';
}