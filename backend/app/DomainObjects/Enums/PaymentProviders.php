<?php

namespace HiEvents\DomainObjects\Enums;

enum PaymentProviders: string
{
    use BaseEnum;

    case STRIPE = 'STRIPE';
    case SELCOM = 'SELCOM';
    case OFFLINE = 'OFFLINE';
}
