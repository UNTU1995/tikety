<?php

namespace HiEvents\Services\Domain\Payment\Selcom;

use HiEvents\DomainObjects\Generated\SelcomPaymentDomainObjectAbstract;
use HiEvents\DomainObjects\SelcomPaymentDomainObject;
use HiEvents\Exceptions\Selcom\SelcomPaymentFailedException;
use HiEvents\Repository\Interfaces\SelcomPaymentsRepositoryInterface;
use HiEvents\Services\Infrastructure\Selcom\SelcomProxyClient;
use Psr\Log\LoggerInterface;
use Throwable;

class SelcomPaymentVerificationService
{
    public const STATUS_COMPLETED = 'COMPLETED';
    public const STATUS_PENDING = 'PENDING';
    public const STATUS_CANCELLED = 'CANCELLED';

    public function __construct(
        private readonly SelcomProxyClient                 $selcomProxyClient,
        private readonly SelcomPaymentsRepositoryInterface $selcomPaymentsRepository,
        private readonly SelcomOrderCompletionService      $orderCompletionService,
        private readonly LoggerInterface                   $logger,
    )
    {
    }

    /**
     * Confirm the TRUE payment status directly with Selcom (never trust the webhook body),
     * and complete the order if the payment is confirmed.
     *
     * @throws Throwable
     */
    public function verifyAndCompleteIfPaid(SelcomPaymentDomainObject $selcomPayment): string
    {
        if ($selcomPayment->getPaymentStatus() === self::STATUS_COMPLETED) {
            return self::STATUS_COMPLETED;
        }

        try {
            $statusResponse = $this->selcomProxyClient->getOrderStatus($selcomPayment->getSelcomOrderId());
        } catch (SelcomPaymentFailedException $exception) {
            $this->logger->warning('Selcom order status check failed', [
                'selcom_order_id' => $selcomPayment->getSelcomOrderId(),
                'error' => $exception->getMessage(),
            ]);

            return self::STATUS_PENDING;
        }

        $inner = $statusResponse['data'][0] ?? [];
        $paymentStatus = strtoupper((string)($inner['payment_status'] ?? ''));

        if ($paymentStatus === self::STATUS_COMPLETED) {
            $this->orderCompletionService->completeOrder(
                selcomPayment: $selcomPayment,
                transid: $inner['transid'] ?? null,
                reference: $inner['reference'] ?? null,
            );

            return self::STATUS_COMPLETED;
        }

        if (in_array($paymentStatus, ['CANCEL', 'CANCELLED'], true)) {
            $this->selcomPaymentsRepository->updateWhere(
                attributes: [
                    SelcomPaymentDomainObjectAbstract::PAYMENT_STATUS => self::STATUS_CANCELLED,
                ],
                where: [
                    SelcomPaymentDomainObjectAbstract::ID => $selcomPayment->getId(),
                ],
            );

            return self::STATUS_CANCELLED;
        }

        return self::STATUS_PENDING;
    }
}
