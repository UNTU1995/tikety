<?php

namespace Tests\Unit\Services\Infrastructure\Selcom;

use HiEvents\Exceptions\Selcom\SelcomPaymentFailedException;
use HiEvents\Services\Infrastructure\Selcom\SelcomProxyClient;
use Illuminate\Http\Client\Factory as HttpFactory;
use Illuminate\Http\Client\Request;
use Illuminate\Support\Facades\Http;
use Mockery as m;
use Psr\Log\LoggerInterface;
use Tests\TestCase;

class SelcomProxyClientTest extends TestCase
{
    private const PROXY_URL = 'https://proxy.selcom.test/api/';
    private const PROXY_SECRET = 'proxy-secret-value';
    private const WEBHOOK_URL = 'https://tikety.test/api/public/webhooks/selcom';

    private LoggerInterface $logger;

    protected function setUp(): void
    {
        parent::setUp();

        $this->logger = m::mock(LoggerInterface::class)->shouldIgnoreMissing();

        Http::preventStrayRequests();

        config([
            'services.selcom.vendor' => 'VENDOR123',
            'services.selcom.proxy_url' => self::PROXY_URL,
            'services.selcom.proxy_secret' => self::PROXY_SECRET,
            'services.selcom.webhook_secret' => null,
            'services.selcom.webhook_url' => self::WEBHOOK_URL,
        ]);
    }

    private function makeClient(): SelcomProxyClient
    {
        return new SelcomProxyClient(
            $this->app->make(HttpFactory::class),
            $this->app->make('config'),
            $this->logger,
        );
    }

    private function successResponseBody(string $gatewayUrl = 'https://pay.selcom.test/checkout/abc123'): array
    {
        return [
            'resultcode' => '000',
            'result' => 'SUCCESS',
            'message' => __('Order created'),
            'reference' => 'REF-001',
            'data' => [
                [
                    'payment_gateway_url' => base64_encode($gatewayUrl),
                ],
            ],
        ];
    }

    private function createOrder(SelcomProxyClient $client, string $phone = '0754123456'): array
    {
        return $client->createOrder(
            selcomOrderId: 'TABC1234-XY9Z',
            amount: 25000,
            currency: 'TZS',
            buyerName: 'Amina Juma',
            buyerEmail: 'amina@example.test',
            buyerPhone: $phone,
        );
    }

    public function test_normalise_msisdn_prefixes_nine_digit_number(): void
    {
        $this->assertSame('255754123456', SelcomProxyClient::normalizeMsisdn('754123456'));
    }

    public function test_normalise_msisdn_replaces_leading_zero(): void
    {
        $this->assertSame('255754123456', SelcomProxyClient::normalizeMsisdn('0754123456'));
    }

    public function test_normalise_msisdn_leaves_already_prefixed_number_untouched(): void
    {
        $this->assertSame('255754123456', SelcomProxyClient::normalizeMsisdn('255754123456'));
    }

    public function test_normalise_msisdn_strips_spaces_plus_and_punctuation(): void
    {
        $this->assertSame('255754123456', SelcomProxyClient::normalizeMsisdn('+255 754 123 456'));
        $this->assertSame('255754123456', SelcomProxyClient::normalizeMsisdn('+255-754-123-456'));
        $this->assertSame('255754123456', SelcomProxyClient::normalizeMsisdn(' 0754 123 456 '));
        $this->assertSame('255754123456', SelcomProxyClient::normalizeMsisdn('(0) 754 123 456'));
    }

    public function test_is_configured_returns_false_when_any_credential_is_missing(): void
    {
        $client = $this->makeClient();
        $this->assertTrue($client->isConfigured());

        config(['services.selcom.proxy_secret' => null]);
        $this->assertFalse((bool)$this->makeClient()->isConfigured());

        config(['services.selcom.proxy_secret' => self::PROXY_SECRET, 'services.selcom.vendor' => null]);
        $this->assertFalse((bool)$this->makeClient()->isConfigured());

        config(['services.selcom.vendor' => 'VENDOR123', 'services.selcom.proxy_url' => null]);
        $this->assertFalse((bool)$this->makeClient()->isConfigured());
    }

    public function test_create_order_sends_proxy_secret_header(): void
    {
        Http::fake(['proxy.selcom.test/*' => Http::response($this->successResponseBody(), 200)]);

        $this->createOrder($this->makeClient());

        Http::assertSent(
            static fn(Request $request) => $request->hasHeader('X-Proxy-Secret', self::PROXY_SECRET)
        );
    }

    public function test_create_order_posts_to_checkout_endpoint_with_normalised_msisdn_and_integer_amount(): void
    {
        Http::fake(['proxy.selcom.test/*' => Http::response($this->successResponseBody(), 200)]);

        $this->createOrder($this->makeClient(), '+255 754 123 456');

        Http::assertSent(static function (Request $request) {
            return $request->method() === 'POST'
                && $request->url() === 'https://proxy.selcom.test/api/checkout'
                && $request['buyer_phone'] === '255754123456'
                && $request['amount'] === 25000
                && $request['currency'] === 'TZS'
                && $request['vendor'] === 'VENDOR123'
                && $request['order_id'] === 'TABC1234-XY9Z';
        });
    }

    public function test_create_order_base64_encodes_the_webhook_url(): void
    {
        Http::fake(['proxy.selcom.test/*' => Http::response($this->successResponseBody(), 200)]);

        $this->createOrder($this->makeClient());

        Http::assertSent(static function (Request $request) {
            return $request['webhook'] === base64_encode(self::WEBHOOK_URL)
                && base64_decode($request['webhook'], true) === self::WEBHOOK_URL;
        });
    }

    public function test_create_order_base64_encodes_redirect_and_cancel_urls(): void
    {
        Http::fake(['proxy.selcom.test/*' => Http::response($this->successResponseBody(), 200)]);

        $this->makeClient()->createOrder(
            selcomOrderId: 'TABC1234-XY9Z',
            amount: 25000,
            currency: 'TZS',
            buyerName: 'Amina Juma',
            buyerEmail: 'amina@example.test',
            buyerPhone: '0754123456',
            redirectUrl: 'https://tikety.test/checkout/1/ORD123/summary',
            cancelUrl: 'https://tikety.test/checkout/1/ORD123/payment',
        );

        Http::assertSent(static function (Request $request) {
            return $request['redirect_url'] === base64_encode('https://tikety.test/checkout/1/ORD123/summary')
                && $request['cancel_url'] === base64_encode('https://tikety.test/checkout/1/ORD123/payment');
        });
    }

    public function test_webhook_url_appends_the_webhook_secret_token(): void
    {
        config(['services.selcom.webhook_secret' => 'wh secret/+']);

        $this->assertSame(
            self::WEBHOOK_URL . '?token=' . urlencode('wh secret/+'),
            $this->makeClient()->getWebhookUrl(),
        );
    }

    public function test_webhook_url_falls_back_to_app_url_when_not_configured(): void
    {
        config([
            'services.selcom.webhook_url' => null,
            'app.url' => 'https://tikety.test/',
        ]);

        $this->assertSame(
            'https://tikety.test/api/public/webhooks/selcom',
            $this->makeClient()->getWebhookUrl(),
        );
    }

    public function test_create_order_succeeds_when_only_result_is_success(): void
    {
        Http::fake([
            'proxy.selcom.test/*' => Http::response([
                'result' => 'SUCCESS',
                'data' => [['payment_gateway_url' => base64_encode('https://pay.selcom.test/ok')]],
            ], 200),
        ]);

        $response = $this->createOrder($this->makeClient());

        $this->assertSame('SUCCESS', $response['result']);
    }

    public function test_create_order_throws_when_resultcode_indicates_failure(): void
    {
        Http::fake([
            'proxy.selcom.test/*' => Http::response([
                'resultcode' => '111',
                'result' => 'FAIL',
                'message' => 'Vendor not found',
            ], 200),
        ]);

        $this->expectException(SelcomPaymentFailedException::class);
        $this->expectExceptionMessage('Vendor not found');

        $this->createOrder($this->makeClient());
    }

    public function test_create_order_throws_when_proxy_returns_non_200(): void
    {
        Http::fake(['proxy.selcom.test/*' => Http::response(['message' => 'boom'], 502)]);

        $this->expectException(SelcomPaymentFailedException::class);

        $this->createOrder($this->makeClient());
    }

    public function test_unconfigured_gateway_throws_and_sends_no_request(): void
    {
        Http::fake();

        config([
            'services.selcom.vendor' => null,
            'services.selcom.proxy_url' => null,
            'services.selcom.proxy_secret' => null,
        ]);

        try {
            $this->createOrder($this->makeClient());
            $this->fail('Expected SelcomPaymentFailedException to be thrown for an unconfigured gateway.');
        } catch (SelcomPaymentFailedException $exception) {
            $this->assertSame(__('Selcom payment gateway is not configured.'), $exception->getMessage());
        }

        Http::assertNothingSent();
    }

    public function test_get_order_status_throws_when_gateway_is_not_configured(): void
    {
        Http::fake();

        config(['services.selcom.proxy_secret' => null]);

        $this->expectException(SelcomPaymentFailedException::class);

        $this->makeClient()->getOrderStatus('TABC1234-XY9Z');
    }

    public function test_get_order_status_calls_order_status_endpoint(): void
    {
        Http::fake([
            'proxy.selcom.test/*' => Http::response([
                'resultcode' => '000',
                'data' => [['payment_status' => 'COMPLETED', 'transid' => 'TX-1']],
            ], 200),
        ]);

        $response = $this->makeClient()->getOrderStatus('TABC1234-XY9Z');

        $this->assertSame('COMPLETED', $response['data'][0]['payment_status']);

        Http::assertSent(static function (Request $request) {
            return $request->method() === 'GET'
                && $request->url() === 'https://proxy.selcom.test/api/order-status?order_id=TABC1234-XY9Z'
                && $request->hasHeader('X-Proxy-Secret', self::PROXY_SECRET);
        });
    }

    public function test_decode_payment_gateway_url_decodes_base64_value(): void
    {
        $decoded = SelcomProxyClient::decodePaymentGatewayUrl([
            'data' => [['payment_gateway_url' => base64_encode('https://pay.selcom.test/checkout/abc123')]],
        ]);

        $this->assertSame('https://pay.selcom.test/checkout/abc123', $decoded);
    }

    public function test_decode_payment_gateway_url_falls_back_to_raw_value_when_not_base64(): void
    {
        $decoded = SelcomProxyClient::decodePaymentGatewayUrl([
            'data' => [['payment_gateway_url' => 'https://pay.selcom.test/checkout/abc123']],
        ]);

        $this->assertSame('https://pay.selcom.test/checkout/abc123', $decoded);
    }

    public function test_decode_payment_gateway_url_returns_null_when_absent(): void
    {
        $this->assertNull(SelcomProxyClient::decodePaymentGatewayUrl([]));
        $this->assertNull(SelcomProxyClient::decodePaymentGatewayUrl(['data' => []]));
        $this->assertNull(SelcomProxyClient::decodePaymentGatewayUrl(['data' => [['payment_gateway_url' => null]]]));
    }

    protected function tearDown(): void
    {
        m::close();
        parent::tearDown();
    }
}
