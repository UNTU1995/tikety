<?php

namespace HiEvents\Services\Infrastructure\Selcom;

use HiEvents\Exceptions\Selcom\SelcomPaymentFailedException;
use Illuminate\Config\Repository;
use Illuminate\Http\Client\Factory as HttpFactory;
use Psr\Log\LoggerInterface;

class SelcomProxyClient
{
    private const TIMEOUT_SECONDS = 30;

    public function __construct(
        private readonly HttpFactory     $http,
        private readonly Repository      $config,
        private readonly LoggerInterface $logger,
    )
    {
    }

    public function isConfigured(): bool
    {
        return $this->config->get('services.selcom.proxy_url')
            && $this->config->get('services.selcom.proxy_secret')
            && $this->config->get('services.selcom.vendor');
    }

    /**
     * @throws SelcomPaymentFailedException
     */
    public function createOrder(
        string  $selcomOrderId,
        int     $amount,
        string  $currency,
        string  $buyerName,
        string  $buyerEmail,
        string  $buyerPhone,
        ?string $redirectUrl = null,
        ?string $cancelUrl = null,
    ): array
    {
        $payload = [
            'vendor' => $this->config->get('services.selcom.vendor'),
            'order_id' => $selcomOrderId,
            'buyer_email' => $buyerEmail,
            'buyer_name' => $buyerName,
            'buyer_phone' => self::normalizeMsisdn($buyerPhone),
            'amount' => $amount,
            'currency' => $currency,
            'no_of_items' => 1,
            'webhook' => base64_encode($this->getWebhookUrl()),
        ];

        if ($redirectUrl) {
            $payload['redirect_url'] = base64_encode($redirectUrl);
        }

        if ($cancelUrl) {
            $payload['cancel_url'] = base64_encode($cancelUrl);
        }

        $data = $this->request('post', '/checkout', $payload);

        if (!$this->isSuccessful($data)) {
            throw new SelcomPaymentFailedException(
                __('Selcom order creation failed: :message', [
                    'message' => $data['message'] ?? $data['error'] ?? __('unknown error'),
                ])
            );
        }

        return $data;
    }

    /**
     * @throws SelcomPaymentFailedException
     */
    public function getOrderStatus(string $selcomOrderId): array
    {
        return $this->request('get', '/order-status?order_id=' . urlencode($selcomOrderId));
    }

    public function getWebhookUrl(): string
    {
        $url = $this->config->get('services.selcom.webhook_url')
            ?: rtrim($this->config->get('app.url'), '/') . '/api/public/webhooks/selcom';

        $webhookSecret = $this->config->get('services.selcom.webhook_secret');

        if ($webhookSecret && !str_contains($url, 'token=')) {
            $url .= (str_contains($url, '?') ? '&' : '?') . 'token=' . urlencode($webhookSecret);
        }

        return $url;
    }

    public static function normalizeMsisdn(string $phone): string
    {
        $digits = preg_replace('/\D/', '', $phone);

        if (strlen($digits) === 9) {
            return '255' . $digits;
        }

        if (strlen($digits) === 10 && str_starts_with($digits, '0')) {
            return '255' . substr($digits, 1);
        }

        return $digits;
    }

    /**
     * Selcom returns this field base64-encoded, but has been seen to return it plain.
     * Only ever hand back something that is actually an http(s) URL — this value becomes
     * a browser redirect target.
     */
    public static function decodePaymentGatewayUrl(array $response): ?string
    {
        $encoded = $response['data'][0]['payment_gateway_url'] ?? null;

        if (!is_string($encoded) || $encoded === '') {
            return null;
        }

        $decoded = base64_decode($encoded, true);

        foreach ([$decoded, $encoded] as $candidate) {
            if (is_string($candidate) && preg_match('#^https?://#i', $candidate)) {
                return $candidate;
            }
        }

        return null;
    }

    private function isSuccessful(array $data): bool
    {
        return ($data['resultcode'] ?? null) === '000'
            || ($data['result'] ?? null) === 'SUCCESS'
            || ($data['status'] ?? null) === 'success';
    }

    /**
     * @throws SelcomPaymentFailedException
     */
    private function request(string $method, string $path, array $payload = []): array
    {
        if (!$this->isConfigured()) {
            throw new SelcomPaymentFailedException(__('Selcom payment gateway is not configured.'));
        }

        $url = rtrim($this->config->get('services.selcom.proxy_url'), '/') . $path;

        $request = $this->http
            ->timeout(self::TIMEOUT_SECONDS)
            ->withHeaders([
                'X-Proxy-Secret' => $this->config->get('services.selcom.proxy_secret'),
            ]);

        $response = $method === 'post'
            ? $request->post($url, $payload)
            : $request->get($url);

        if (!$response->ok()) {
            $this->logger->error('Selcom proxy request failed', [
                'path' => $path,
                'status' => $response->status(),
                'body' => $response->body(),
            ]);

            throw new SelcomPaymentFailedException(
                __('Selcom request failed with status :status', ['status' => $response->status()])
            );
        }

        return $response->json() ?? [];
    }
}
