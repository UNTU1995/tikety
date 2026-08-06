<?php

namespace HiEvents\Services\Application\Handlers\Order\Payment\Selcom;

use HiEvents\DomainObjects\Enums\PaymentProviders;
use HiEvents\DomainObjects\EventSettingDomainObject;
use HiEvents\DomainObjects\Generated\EventSettingDomainObjectAbstract;
use HiEvents\DomainObjects\OrderItemDomainObject;
use HiEvents\DomainObjects\Status\OrderPaymentStatus;
use HiEvents\DomainObjects\Status\OrderStatus;
use HiEvents\Exceptions\ResourceConflictException;
use HiEvents\Exceptions\Selcom\SelcomPaymentFailedException;
use HiEvents\Exceptions\UnauthorizedException;
use HiEvents\Repository\Eloquent\Value\Relationship;
use HiEvents\Repository\Interfaces\EventSettingsRepositoryInterface;
use HiEvents\Repository\Interfaces\OrderRepositoryInterface;
use HiEvents\Services\Application\Handlers\Order\Payment\Selcom\DTO\CreateSelcomCheckoutResponseDTO;
use HiEvents\Services\Domain\Payment\Selcom\SelcomCheckoutService;
use HiEvents\Services\Infrastructure\Session\CheckoutSessionManagementService;
use Illuminate\Config\Repository;

readonly class CreateSelcomCheckoutHandler
{
    public function __construct(
        private OrderRepositoryInterface         $orderRepository,
        private SelcomCheckoutService            $selcomCheckoutService,
        private CheckoutSessionManagementService $sessionIdentifierService,
        private EventSettingsRepositoryInterface $eventSettingsRepository,
        private Repository                       $config,
    )
    {
    }

    /**
     * @throws UnauthorizedException
     * @throws ResourceConflictException
     * @throws SelcomPaymentFailedException
     */
    public function handle(string $orderShortId, ?string $buyerPhone = null): CreateSelcomCheckoutResponseDTO
    {
        $order = $this->orderRepository
            ->loadRelation(new Relationship(OrderItemDomainObject::class))
            ->findByShortId($orderShortId);

        if (!$order || !$this->sessionIdentifierService->verifySession($order->getSessionId())) {
            throw new UnauthorizedException(__('Sorry, we could not verify your session. Please create a new order.'));
        }

        if ($order->getStatus() !== OrderStatus::RESERVED->name || $order->isReservedOrderExpired()) {
            throw new ResourceConflictException(__('Sorry, this order is expired or not in a valid state.'));
        }

        $isAwaitingPayment = in_array($order->getPaymentStatus(), [
            OrderPaymentStatus::AWAITING_PAYMENT->name,
            OrderPaymentStatus::PAYMENT_FAILED->name,
        ], true);

        if (!$isAwaitingPayment || !$order->getEmail()) {
            throw new ResourceConflictException(__('Sorry, this order is not ready for payment.'));
        }

        /** @var EventSettingDomainObject $eventSettings */
        $eventSettings = $this->eventSettingsRepository->findFirstWhere([
            EventSettingDomainObjectAbstract::EVENT_ID => $order->getEventId(),
        ]);

        if (!collect($eventSettings?->getPaymentProviders())->contains(PaymentProviders::SELCOM->value)) {
            throw new UnauthorizedException(__('Selcom payments are not enabled for this event'));
        }

        $checkoutBaseUrl = sprintf(
            '%s/checkout/%d/%s',
            rtrim($this->config->get('app.frontend_url'), '/'),
            $order->getEventId(),
            $orderShortId,
        );

        // Send the customer back to payment_return, not summary: that route polls
        // /selcom/status until Selcom confirms the payment, then forwards to the summary.
        // Landing straight on summary would show a still-RESERVED order with no polling.
        $selcomPayment = $this->selcomCheckoutService->createCheckout(
            order: $order,
            buyerPhone: $buyerPhone,
            redirectUrl: $checkoutBaseUrl . '/payment_return',
            cancelUrl: $checkoutBaseUrl . '/payment',
        );

        return new CreateSelcomCheckoutResponseDTO(
            paymentGatewayUrl: $selcomPayment->getPaymentGatewayUrl(),
            selcomOrderId: $selcomPayment->getSelcomOrderId(),
        );
    }
}
