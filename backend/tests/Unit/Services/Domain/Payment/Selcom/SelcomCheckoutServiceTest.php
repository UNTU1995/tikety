<?php

namespace Tests\Unit\Services\Domain\Payment\Selcom;

use HiEvents\DomainObjects\Generated\SelcomPaymentDomainObjectAbstract;
use HiEvents\DomainObjects\OrderDomainObject;
use HiEvents\DomainObjects\SelcomPaymentDomainObject;
use HiEvents\Exceptions\Selcom\SelcomPaymentFailedException;
use HiEvents\Repository\Interfaces\SelcomPaymentsRepositoryInterface;
use HiEvents\Services\Domain\Payment\Selcom\SelcomCheckoutService;
use HiEvents\Services\Infrastructure\Selcom\SelcomProxyClient;
use Mockery as m;
use Psr\Log\LoggerInterface;
use Tests\TestCase;

class SelcomCheckoutServiceTest extends TestCase
{
    private SelcomProxyClient $selcomProxyClient;
    private SelcomPaymentsRepositoryInterface $selcomPaymentsRepository;
    private LoggerInterface $logger;
    private SelcomCheckoutService $service;

    protected function setUp(): void
    {
        parent::setUp();

        $this->selcomProxyClient = m::mock(SelcomProxyClient::class);
        $this->selcomPaymentsRepository = m::mock(SelcomPaymentsRepositoryInterface::class);
        $this->logger = m::mock(LoggerInterface::class)->shouldIgnoreMissing();

        $this->service = new SelcomCheckoutService(
            $this->selcomProxyClient,
            $this->selcomPaymentsRepository,
            $this->logger,
        );
    }

    private function order(): OrderDomainObject
    {
        return (new OrderDomainObject())
            ->setId(12)
            ->setEventId(3)
            ->setShortId('ORD123')
            ->setTotalGross(25000.4)
            ->setCurrency('TZS')
            ->setFirstName('Amina')
            ->setLastName('Juma')
            ->setEmail('amina@example.test');
    }

    public function test_reuses_an_existing_pending_checkout_instead_of_creating_a_duplicate(): void
    {
        $existing = (new SelcomPaymentDomainObject())
            ->setId(9)
            ->setOrderId(12)
            ->setSelcomOrderId('TORD123-AAAA')
            ->setPaymentStatus('PENDING')
            ->setPaymentGatewayUrl('https://pay.selcom.test/checkout/existing');

        $this->selcomPaymentsRepository
            ->shouldReceive('findFirstWhere')
            ->once()
            ->with([
                SelcomPaymentDomainObjectAbstract::ORDER_ID => 12,
                SelcomPaymentDomainObjectAbstract::PAYMENT_STATUS => 'PENDING',
            ])
            ->andReturn($existing);

        $this->selcomProxyClient->shouldNotReceive('createOrder');
        $this->selcomPaymentsRepository->shouldNotReceive('create');

        $result = $this->service->createCheckout($this->order());

        $this->assertSame($existing, $result);
    }

    public function test_creates_a_new_checkout_when_the_existing_pending_row_has_no_gateway_url(): void
    {
        $existing = (new SelcomPaymentDomainObject())
            ->setId(9)
            ->setOrderId(12)
            ->setSelcomOrderId('TORD123-AAAA')
            ->setPaymentStatus('PENDING');

        $this->selcomPaymentsRepository
            ->shouldReceive('findFirstWhere')
            ->once()
            ->andReturn($existing);

        $this->selcomProxyClient
            ->shouldReceive('createOrder')
            ->once()
            ->andReturn([
                'resultcode' => '000',
                'reference' => 'REF-100',
                'data' => [['payment_gateway_url' => base64_encode('https://pay.selcom.test/checkout/new')]],
            ]);

        $this->selcomPaymentsRepository
            ->shouldReceive('create')
            ->once()
            ->andReturn(new SelcomPaymentDomainObject());

        $this->service->createCheckout($this->order());
    }

    public function test_creates_a_checkout_and_persists_normalised_values(): void
    {
        $this->selcomPaymentsRepository
            ->shouldReceive('findFirstWhere')
            ->once()
            ->andReturnNull();

        $this->selcomProxyClient
            ->shouldReceive('createOrder')
            ->once()
            ->withArgs(function (
                string  $selcomOrderId,
                int     $amount,
                string  $currency,
                string  $buyerName,
                string  $buyerEmail,
                string  $buyerPhone,
                ?string $redirectUrl = null,
                ?string $cancelUrl = null,
            ) {
                return str_starts_with($selcomOrderId, 'TORD123-')
                    && $amount === 25000
                    && $currency === 'TZS'
                    && $buyerName === 'Amina Juma'
                    && $buyerEmail === 'amina@example.test'
                    && $buyerPhone === '0754123456'
                    && $redirectUrl === 'https://tikety.test/summary'
                    && $cancelUrl === 'https://tikety.test/payment';
            })
            ->andReturn([
                'resultcode' => '000',
                'reference' => 'REF-100',
                'data' => [['payment_gateway_url' => base64_encode('https://pay.selcom.test/checkout/new')]],
            ]);

        $created = new SelcomPaymentDomainObject();

        $this->selcomPaymentsRepository
            ->shouldReceive('create')
            ->once()
            ->with(m::on(static function (array $attributes) {
                return $attributes[SelcomPaymentDomainObjectAbstract::ORDER_ID] === 12
                    && $attributes[SelcomPaymentDomainObjectAbstract::PAYMENT_STATUS] === 'PENDING'
                    && $attributes[SelcomPaymentDomainObjectAbstract::PAYMENT_GATEWAY_URL] === 'https://pay.selcom.test/checkout/new'
                    && $attributes[SelcomPaymentDomainObjectAbstract::REFERENCE] === 'REF-100'
                    && $attributes[SelcomPaymentDomainObjectAbstract::MSISDN] === '255754123456'
                    && $attributes[SelcomPaymentDomainObjectAbstract::CURRENCY] === 'TZS'
                    && $attributes[SelcomPaymentDomainObjectAbstract::AMOUNT] === 25000
                    && str_starts_with($attributes[SelcomPaymentDomainObjectAbstract::SELCOM_ORDER_ID], 'TORD123-');
            }))
            ->andReturn($created);

        $result = $this->service->createCheckout(
            order: $this->order(),
            buyerPhone: '0754123456',
            redirectUrl: 'https://tikety.test/summary',
            cancelUrl: 'https://tikety.test/payment',
        );

        $this->assertSame($created, $result);
    }

    public function test_throws_when_selcom_returns_no_gateway_url(): void
    {
        $this->selcomPaymentsRepository
            ->shouldReceive('findFirstWhere')
            ->once()
            ->andReturnNull();

        $this->selcomProxyClient
            ->shouldReceive('createOrder')
            ->once()
            ->andReturn([
                'resultcode' => '000',
                'data' => [[]],
            ]);

        $this->selcomPaymentsRepository->shouldNotReceive('create');

        $this->expectException(SelcomPaymentFailedException::class);
        $this->expectExceptionMessage(__('Selcom did not return a payment page URL.'));

        $this->service->createCheckout($this->order());
    }

    protected function tearDown(): void
    {
        m::close();
        parent::tearDown();
    }
}
