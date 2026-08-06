<?php

namespace HiEvents\Services\Application\Handlers\Order\Payment\Selcom\DTO;

use HiEvents\DataTransferObjects\BaseDataObject;

class SelcomPaymentStatusResponseDTO extends BaseDataObject
{
    public function __construct(
        public readonly string $paymentStatus,
    )
    {
    }
}
