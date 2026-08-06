<?php

namespace HiEvents\Services\Application\Handlers\Order\Payment\Selcom\DTO;

use HiEvents\DataTransferObjects\BaseDataObject;

class CreateSelcomCheckoutResponseDTO extends BaseDataObject
{
    public function __construct(
        public readonly string $paymentGatewayUrl,
        public readonly string $selcomOrderId,
    )
    {
    }
}
