<?php

namespace HiEvents\Http\Actions\Common\Webhooks;

use HiEvents\Http\Actions\BaseAction;
use HiEvents\Http\ResponseCodes;
use HiEvents\Services\Application\Handlers\Order\Payment\Selcom\SelcomIncomingWebhookHandler;
use Illuminate\Http\Request;
use Illuminate\Http\Response;
use Throwable;

class SelcomIncomingWebhookAction extends BaseAction
{
    public function __invoke(Request $request): Response
    {
        $webhookSecret = config('services.selcom.webhook_secret');
        $token = $request->query('token');

        // Fail closed: an unset secret would otherwise leave this endpoint open to anyone,
        // letting them enumerate Selcom order ids and flood the queue with proxy calls.
        if (!is_string($webhookSecret) || $webhookSecret === ''
            || !is_string($token) || !hash_equals($webhookSecret, $token)) {
            return $this->noContentResponse(ResponseCodes::HTTP_FORBIDDEN);
        }

        try {
            $payload = $request->json()->all() ?: $request->all();

            dispatch(static function (SelcomIncomingWebhookHandler $handler) use ($payload) {
                $handler->handle($payload);
            })->catch(function (Throwable $exception) use ($payload) {
                logger()->error(__('Failed to handle incoming Selcom webhook'), [
                    'exception' => $exception,
                    'payload' => $payload,
                ]);
            });
        } catch (Throwable $exception) {
            logger()?->error($exception->getMessage(), $exception->getTrace());
            return $this->noContentResponse(ResponseCodes::HTTP_BAD_REQUEST);
        }

        return $this->noContentResponse();
    }
}
