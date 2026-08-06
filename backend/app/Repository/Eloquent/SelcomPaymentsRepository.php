<?php

namespace HiEvents\Repository\Eloquent;

use HiEvents\DomainObjects\SelcomPaymentDomainObject;
use HiEvents\Models\SelcomPayment;
use HiEvents\Repository\Interfaces\SelcomPaymentsRepositoryInterface;

/**
 * @extends BaseRepository<SelcomPaymentDomainObject>
 */
class SelcomPaymentsRepository extends BaseRepository implements SelcomPaymentsRepositoryInterface
{
    protected function getModel(): string
    {
        return SelcomPayment::class;
    }

    public function getDomainObject(): string
    {
        return SelcomPaymentDomainObject::class;
    }
}
