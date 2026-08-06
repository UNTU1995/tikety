<?php

namespace HiEvents\Services\Domain\Payment\Selcom;

use Carbon\Carbon;
use HiEvents\DomainObjects\Enums\PaymentProviders;
use HiEvents\DomainObjects\EventSettingDomainObject;
use HiEvents\DomainObjects\Generated\EventSettingDomainObjectAbstract;
use HiEvents\DomainObjects\Generated\OrderDomainObjectAbstract;
use HiEvents\DomainObjects\Generated\SelcomPaymentDomainObjectAbstract;
use HiEvents\DomainObjects\OrderDomainObject;
use HiEvents\DomainObjects\OrderItemDomainObject;
use HiEvents\DomainObjects\SelcomPaymentDomainObject;
use HiEvents\DomainObjects\Status\AttendeeStatus;
use HiEvents\DomainObjects\Status\OrderApplicationFeeStatus;
use HiEvents\DomainObjects\Status\OrderPaymentStatus;
use HiEvents\DomainObjects\Status\OrderStatus;
use HiEvents\Events\OrderStatusChangedEvent;
use HiEvents\Repository\Interfaces\AffiliateRepositoryInterface;
use HiEvents\Repository\Interfaces\AttendeeRepositoryInterface;
use HiEvents\Repository\Interfaces\EventSettingsRepositoryInterface;
use HiEvents\Repository\Interfaces\OrderRepositoryInterface;
use HiEvents\Repository\Interfaces\SelcomPaymentsRepositoryInterface;
use HiEvents\Services\Domain\Order\OrderApplicationFeeService;
use HiEvents\Services\Domain\Product\ProductQuantityUpdateService;
use HiEvents\Services\Infrastructure\DomainEvents\DomainEventDispatcherService;
use HiEvents\Services\Infrastructure\DomainEvents\Enums\DomainEventType;
use HiEvents\Services\Infrastructure\DomainEvents\Events\OrderEvent;
use Illuminate\Cache\Repository;
use Illuminate\Database\DatabaseManager;
use Psr\Log\LoggerInterface;
use Throwable;

class SelcomOrderCompletionService
{
    public function __construct(
        private readonly OrderRepositoryInterface          $orderRepository,
        private readonly SelcomPaymentsRepositoryInterface $selcomPaymentsRepository,
        private readonly AffiliateRepositoryInterface      $affiliateRepository,
        private readonly ProductQuantityUpdateService      $quantityUpdateService,
        private readonly AttendeeRepositoryInterface       $attendeeRepository,
        private readonly DatabaseManager                   $databaseManager,
        private readonly LoggerInterface                   $logger,
        private readonly Repository                        $cache,
        private readonly DomainEventDispatcherService      $domainEventDispatcherService,
        private readonly OrderApplicationFeeService        $orderApplicationFeeService,
        private readonly EventSettingsRepositoryInterface  $eventSettingsRepository,
    )
    {
    }

    /**
     * @throws Throwable
     */
    public function completeOrder(
        SelcomPaymentDomainObject $selcomPayment,
        ?string                   $transid = null,
        ?string                   $reference = null,
    ): void
    {
        if ($this->isAlreadyHandled($selcomPayment)) {
            $this->logger->info('Selcom payment already handled', [
                'selcom_order_id' => $selcomPayment->getSelcomOrderId(),
            ]);

            return;
        }

        $this->databaseManager->transaction(function () use ($selcomPayment, $transid, $reference) {
            $order = $this->orderRepository
                ->loadRelation(OrderItemDomainObject::class)
                ->findById($selcomPayment->getOrderId());

            if (!in_array($order->getPaymentStatus(), [
                OrderPaymentStatus::AWAITING_PAYMENT->name,
                OrderPaymentStatus::PAYMENT_FAILED->name,
            ], true)) {
                $this->logger->info('Selcom payment received for order not awaiting payment', [
                    'order_id' => $order->getId(),
                    'payment_status' => $order->getPaymentStatus(),
                ]);

                // Settle the payment row anyway, otherwise it stays PENDING forever and every
                // subsequent status poll re-hits the Selcom proxy for an order already dealt with.
                $this->selcomPaymentsRepository->updateWhere(
                    attributes: [
                        SelcomPaymentDomainObjectAbstract::PAYMENT_STATUS => 'COMPLETED',
                        SelcomPaymentDomainObjectAbstract::TRANSID => $transid ?? $selcomPayment->getTransid(),
                        SelcomPaymentDomainObjectAbstract::REFERENCE => $reference ?? $selcomPayment->getReference(),
                    ],
                    where: [
                        SelcomPaymentDomainObjectAbstract::ID => $selcomPayment->getId(),
                    ],
                );

                $this->cache->put('selcom_payment_handled_' . $selcomPayment->getSelcomOrderId(), true, 3600);

                return;
            }

            if ((new Carbon($order->getReservedUntil()))->isPast()) {
                $this->logger->warning(
                    'Selcom payment received for expired order reservation - completing anyway',
                    ['order_id' => $order->getId()]
                );
            }

            $this->selcomPaymentsRepository->updateWhere(
                attributes: [
                    SelcomPaymentDomainObjectAbstract::PAYMENT_STATUS => 'COMPLETED',
                    SelcomPaymentDomainObjectAbstract::TRANSID => $transid ?? $selcomPayment->getTransid(),
                    SelcomPaymentDomainObjectAbstract::REFERENCE => $reference ?? $selcomPayment->getReference(),
                ],
                where: [
                    SelcomPaymentDomainObjectAbstract::ID => $selcomPayment->getId(),
                ],
            );

            $updatedOrder = $this->updateOrderStatuses($selcomPayment);

            $this->updateAttendeeStatuses($updatedOrder);

            $this->quantityUpdateService->updateQuantitiesFromOrder($updatedOrder);

            /** @var EventSettingDomainObject $eventSettings */
            $eventSettings = $this->eventSettingsRepository->findFirstWhere([
                EventSettingDomainObjectAbstract::EVENT_ID => $updatedOrder->getEventId(),
            ]);

            event(new OrderStatusChangedEvent($updatedOrder, createInvoice: $eventSettings->getEnableInvoicing()));

            $this->domainEventDispatcherService->dispatch(
                new OrderEvent(
                    type: DomainEventType::ORDER_CREATED,
                    orderId: $updatedOrder->getId()
                ),
            );

            $this->orderApplicationFeeService->createOrderApplicationFee(
                orderId: $updatedOrder->getId(),
                applicationFeeAmountMinorUnit: 0,
                orderApplicationFeeStatus: OrderApplicationFeeStatus::PAID,
                paymentMethod: PaymentProviders::SELCOM,
                currency: $updatedOrder->getCurrency(),
            );

            $this->markAsHandled($selcomPayment, $updatedOrder);
        });
    }

    private function updateOrderStatuses(SelcomPaymentDomainObject $selcomPayment): OrderDomainObject
    {
        $updatedOrder = $this->orderRepository
            ->loadRelation(OrderItemDomainObject::class)
            ->updateFromArray($selcomPayment->getOrderId(), [
                OrderDomainObjectAbstract::PAYMENT_STATUS => OrderPaymentStatus::PAYMENT_RECEIVED->name,
                OrderDomainObjectAbstract::STATUS => OrderStatus::COMPLETED->name,
                OrderDomainObjectAbstract::PAYMENT_PROVIDER => PaymentProviders::SELCOM->value,
            ]);

        if ($updatedOrder->getAffiliateId()) {
            $this->affiliateRepository->incrementSales(
                affiliateId: $updatedOrder->getAffiliateId(),
                amount: $updatedOrder->getTotalGross()
            );
        }

        return $updatedOrder;
    }

    private function updateAttendeeStatuses(OrderDomainObject $updatedOrder): void
    {
        $this->attendeeRepository->updateWhere(
            attributes: [
                'status' => AttendeeStatus::ACTIVE->name,
            ],
            where: [
                'order_id' => $updatedOrder->getId(),
                'status' => AttendeeStatus::AWAITING_PAYMENT->name,
            ],
        );
    }

    private function markAsHandled(SelcomPaymentDomainObject $selcomPayment, OrderDomainObject $order): void
    {
        $this->logger->info('Selcom payment completed', [
            'selcom_order_id' => $selcomPayment->getSelcomOrderId(),
            'order_id' => $order->getId(),
        ]);

        $this->cache->put('selcom_payment_handled_' . $selcomPayment->getSelcomOrderId(), true, 3600);
    }

    private function isAlreadyHandled(SelcomPaymentDomainObject $selcomPayment): bool
    {
        return $selcomPayment->getPaymentStatus() === 'COMPLETED'
            || $this->cache->has('selcom_payment_handled_' . $selcomPayment->getSelcomOrderId());
    }
}
