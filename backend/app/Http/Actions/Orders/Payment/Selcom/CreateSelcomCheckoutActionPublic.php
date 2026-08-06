<?php

namespace HiEvents\Http\Actions\Orders\Payment\Selcom;

use HiEvents\Exceptions\ResourceConflictException;
use HiEvents\Exceptions\Selcom\SelcomPaymentFailedException;
use HiEvents\Http\Actions\BaseAction;
use HiEvents\Services\Application\Handlers\Order\Payment\Selcom\CreateSelcomCheckoutHandler;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Symfony\Component\HttpFoundation\Response;

class CreateSelcomCheckoutActionPublic extends BaseAction
{
    public function __construct(
        private readonly CreateSelcomCheckoutHandler $createSelcomCheckoutHandler,
    )
    {
    }

    public function __invoke(Request $request, int $eventId, string $orderShortId): JsonResponse
    {
        $request->validate([
            'phone' => ['nullable', 'string', 'max:20'],
        ]);

        try {
            $checkout = $this->createSelcomCheckoutHandler->handle(
                orderShortId: $orderShortId,
                buyerPhone: $request->input('phone'),
            );
        } catch (SelcomPaymentFailedException|ResourceConflictException $e) {
            return $this->errorResponse($e->getMessage(), Response::HTTP_UNPROCESSABLE_ENTITY);
        }

        return $this->jsonResponse([
            'payment_gateway_url' => $checkout->paymentGatewayUrl,
            'selcom_order_id' => $checkout->selcomOrderId,
        ]);
    }
}
