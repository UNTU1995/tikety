<?php

namespace HiEvents\Services\Application\Handlers\Order\Payment\Selcom;

use HiEvents\DomainObjects\Generated\SelcomPaymentDomainObjectAbstract;
use HiEvents\DomainObjects\SelcomPaymentDomainObject;
use HiEvents\Exceptions\UnauthorizedException;
use HiEvents\Repository\Interfaces\OrderRepositoryInterface;
use HiEvents\Repository\Interfaces\SelcomPaymentsRepositoryInterface;
use HiEvents\Services\Application\Handlers\Order\Payment\Selcom\DTO\SelcomPaymentStatusResponseDTO;
use HiEvents\Services\Domain\Payment\Selcom\SelcomPaymentVerificationService;
use HiEvents\Services\Infrastructure\Session\CheckoutSessionManagementService;
use Throwable;

readonly class GetSelcomPaymentStatusHandler
{
    public function __construct(
        private OrderRepositoryInterface          $orderRepository,
        private SelcomPaymentsRepositoryInterface $selcomPaymentsRepository,
        private SelcomPaymentVerificationService  $verificationService,
        private CheckoutSessionManagementService  $sessionIdentifierService,
    )
    {
    }

    /**
     * @throws UnauthorizedException
     * @throws Throwable
     */
    public function handle(string $orderShortId): SelcomPaymentStatusResponseDTO
    {
        $order = $this->orderRepository->findByShortId($orderShortId);

        if (!$order || !$this->sessionIdentifierService->verifySession($order->getSessionId())) {
            throw new UnauthorizedException(__('Sorry, we could not verify your session. Please create a new order.'));
        }

        /** @var SelcomPaymentDomainObject|null $selcomPayment */
        $selcomPayment = $this->selcomPaymentsRepository
            ->findWhere([
                SelcomPaymentDomainObjectAbstract::ORDER_ID => $order->getId(),
            ])
            ->sortByDesc(static fn(SelcomPaymentDomainObject $payment) => $payment->getId())
            ->first();

        if (!$selcomPayment) {
            return new SelcomPaymentStatusResponseDTO(
                paymentStatus: SelcomPaymentVerificationService::STATUS_PENDING,
            );
        }

        return new SelcomPaymentStatusResponseDTO(
            paymentStatus: $this->verificationService->verifyAndCompleteIfPaid($selcomPayment),
        );
    }
}
