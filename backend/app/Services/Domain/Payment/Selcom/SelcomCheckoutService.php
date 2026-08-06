<?php

namespace HiEvents\Services\Domain\Payment\Selcom;

use HiEvents\DomainObjects\Generated\SelcomPaymentDomainObjectAbstract;
use HiEvents\DomainObjects\OrderDomainObject;
use HiEvents\DomainObjects\SelcomPaymentDomainObject;
use HiEvents\Exceptions\Selcom\SelcomPaymentFailedException;
use HiEvents\Repository\Interfaces\SelcomPaymentsRepositoryInterface;
use HiEvents\Services\Infrastructure\Selcom\SelcomProxyClient;
use Illuminate\Support\Str;
use Psr\Log\LoggerInterface;

class SelcomCheckoutService
{
    private const FALLBACK_MSISDN = '255000000000';

    public function __construct(
        private readonly SelcomProxyClient                 $selcomProxyClient,
        private readonly SelcomPaymentsRepositoryInterface $selcomPaymentsRepository,
        private readonly LoggerInterface                   $logger,
    )
    {
    }

    /**
     * @throws SelcomPaymentFailedException
     */
    public function createCheckout(
        OrderDomainObject $order,
        ?string           $buyerPhone = null,
        ?string           $redirectUrl = null,
        ?string           $cancelUrl = null,
    ): SelcomPaymentDomainObject
    {
        /** @var SelcomPaymentDomainObject|null $existingPayment */
        $existingPayment = $this->selcomPaymentsRepository->findFirstWhere([
            SelcomPaymentDomainObjectAbstract::ORDER_ID => $order->getId(),
            SelcomPaymentDomainObjectAbstract::PAYMENT_STATUS => 'PENDING',
        ]);

        if ($existingPayment?->getPaymentGatewayUrl()) {
            return $existingPayment;
        }

        // Selcom is billed in whole Tanzanian shillings. Any currency with a minor unit would
        // be silently truncated (25.40 -> 25), so refuse rather than undercharge.
        $currency = strtoupper($order->getCurrency() ?? '');

        if ($currency !== 'TZS') {
            throw new SelcomPaymentFailedException(
                __('Selcom can only take payment in TZS. This order is priced in :currency.', [
                    'currency' => $currency ?: __('an unknown currency'),
                ])
            );
        }

        $selcomOrderId = sprintf('T%s-%s', $order->getShortId(), Str::upper(Str::random(4)));
        $amount = (int)round($order->getTotalGross());
        $buyerName = trim($order->getFirstName() . ' ' . $order->getLastName()) ?: __('Customer');

        $response = $this->selcomProxyClient->createOrder(
            selcomOrderId: $selcomOrderId,
            amount: $amount,
            currency: $currency,
            buyerName: $buyerName,
            buyerEmail: $order->getEmail(),
            buyerPhone: $buyerPhone ?: self::FALLBACK_MSISDN,
            redirectUrl: $redirectUrl,
            cancelUrl: $cancelUrl,
        );

        $paymentGatewayUrl = SelcomProxyClient::decodePaymentGatewayUrl($response);

        if (!$paymentGatewayUrl) {
            $this->logger->error('Selcom checkout created without payment gateway URL', [
                'selcom_order_id' => $selcomOrderId,
                'response' => $response,
            ]);

            throw new SelcomPaymentFailedException(__('Selcom did not return a payment page URL.'));
        }

        /** @var SelcomPaymentDomainObject $selcomPayment */
        $selcomPayment = $this->selcomPaymentsRepository->create([
            SelcomPaymentDomainObjectAbstract::ORDER_ID => $order->getId(),
            SelcomPaymentDomainObjectAbstract::SELCOM_ORDER_ID => $selcomOrderId,
            SelcomPaymentDomainObjectAbstract::REFERENCE => $response['reference'] ?? null,
            SelcomPaymentDomainObjectAbstract::PAYMENT_GATEWAY_URL => $paymentGatewayUrl,
            SelcomPaymentDomainObjectAbstract::PAYMENT_STATUS => 'PENDING',
            SelcomPaymentDomainObjectAbstract::MSISDN => $buyerPhone
                ? SelcomProxyClient::normalizeMsisdn($buyerPhone)
                : null,
            SelcomPaymentDomainObjectAbstract::CURRENCY => $currency,
            SelcomPaymentDomainObjectAbstract::AMOUNT => $amount,
        ]);

        return $selcomPayment;
    }
}
