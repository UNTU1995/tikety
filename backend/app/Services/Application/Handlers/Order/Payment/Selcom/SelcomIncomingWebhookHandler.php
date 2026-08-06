<?php

namespace HiEvents\Services\Application\Handlers\Order\Payment\Selcom;

use HiEvents\DomainObjects\Generated\SelcomPaymentDomainObjectAbstract;
use HiEvents\DomainObjects\SelcomPaymentDomainObject;
use HiEvents\Repository\Interfaces\SelcomPaymentsRepositoryInterface;
use HiEvents\Services\Domain\Payment\Selcom\SelcomPaymentVerificationService;
use Psr\Log\LoggerInterface;
use Throwable;

readonly class SelcomIncomingWebhookHandler
{
    public function __construct(
        private SelcomPaymentsRepositoryInterface $selcomPaymentsRepository,
        private SelcomPaymentVerificationService  $verificationService,
        private LoggerInterface                   $logger,
    )
    {
    }

    /**
     * The webhook body is attacker-controllable, so it is only used as a trigger.
     * The true payment status is always confirmed directly with Selcom.
     *
     * @throws Throwable
     */
    public function handle(array $payload): void
    {
        $selcomOrderId = $payload['order_id'] ?? $payload['orderid'] ?? null;

        if (!$selcomOrderId) {
            $this->logger->warning('Selcom webhook received without order_id', [
                'payload' => $payload,
            ]);

            return;
        }

        /** @var SelcomPaymentDomainObject|null $selcomPayment */
        $selcomPayment = $this->selcomPaymentsRepository->findFirstWhere([
            SelcomPaymentDomainObjectAbstract::SELCOM_ORDER_ID => $selcomOrderId,
        ]);

        if (!$selcomPayment) {
            $this->logger->warning('Selcom webhook received for unknown order', [
                'selcom_order_id' => $selcomOrderId,
            ]);

            return;
        }

        $this->verificationService->verifyAndCompleteIfPaid($selcomPayment);
    }
}
