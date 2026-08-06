<?php

namespace HiEvents\DomainObjects;

use HiEvents\DomainObjects\Generated\SelcomPaymentDomainObjectAbstract;

class SelcomPaymentDomainObject extends SelcomPaymentDomainObjectAbstract
{
    private ?OrderDomainObject $order = null;

    public function getOrder(): ?OrderDomainObject
    {
        return $this->order;
    }

    public function setOrder(?OrderDomainObject $order): self
    {
        $this->order = $order;
        return $this;
    }
}
