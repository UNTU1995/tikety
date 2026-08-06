<?php

namespace HiEvents\Http\Actions\Orders\Payment\Selcom;

use HiEvents\Exceptions\UnauthorizedException;
use HiEvents\Http\Actions\BaseAction;
use HiEvents\Services\Application\Handlers\Order\Payment\Selcom\GetSelcomPaymentStatusHandler;
use HiEvents\Services\Domain\Payment\Selcom\SelcomPaymentVerificationService;
use Illuminate\Http\JsonResponse;
use Throwable;

class GetSelcomPaymentStatusActionPublic extends BaseAction
{
    public function __construct(
        private readonly GetSelcomPaymentStatusHandler $getSelcomPaymentStatusHandler,
    )
    {
    }

    /**
     * @throws UnauthorizedException
     */
    public function __invoke(int $eventId, string $orderShortId): JsonResponse
    {
        try {
            $status = $this->getSelcomPaymentStatusHandler->handle($orderShortId);
            $paymentStatus = $status->paymentStatus;
        } catch (UnauthorizedException $exception) {
            throw $exception;
        } catch (Throwable $exception) {
            // The browser polls this endpoint. A transient failure while completing the order
            // must not surface as a 500 — report "still pending" and let the next poll retry.
            logger()->error('Failed to resolve Selcom payment status', [
                'order_short_id' => $orderShortId,
                'exception' => $exception,
            ]);

            $paymentStatus = SelcomPaymentVerificationService::STATUS_PENDING;
        }

        return $this->jsonResponse([
            'payment_status' => $paymentStatus,
        ]);
    }
}
