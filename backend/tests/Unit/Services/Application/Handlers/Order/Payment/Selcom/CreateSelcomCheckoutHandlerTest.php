<?php

namespace Tests\Unit\Services\Application\Handlers\Order\Payment\Selcom;

use HiEvents\DomainObjects\OrderDomainObject;
use HiEvents\DomainObjects\SelcomPaymentDomainObject;
use HiEvents\DomainObjects\Status\OrderPaymentStatus;
use HiEvents\DomainObjects\Status\OrderStatus;
use HiEvents\Exceptions\ResourceConflictException;
use HiEvents\Exceptions\UnauthorizedException;
use HiEvents\Repository\Interfaces\OrderRepositoryInterface;
use HiEvents\Services\Application\Handlers\Order\Payment\Selcom\CreateSelcomCheckoutHandler;
use HiEvents\Services\Domain\Payment\Selcom\SelcomCheckoutService;
use HiEvents\Services\Infrastructure\Session\CheckoutSessionManagementService;
use Illuminate\Support\Carbon;
use Mockery as m;
use Tests\TestCase;

class CreateSelcomCheckoutHandlerTest extends TestCase
{
    private OrderRepositoryInterface $orderRepository;
    private SelcomCheckoutService $selcomCheckoutService;
    private CheckoutSessionManagementService $sessionIdentifierService;
    private CreateSelcomCheckoutHandler $handler;

    protected function setUp(): void
    {
        parent::setUp();

        config(['app.frontend_url' => 'https://tikety.test/']);

        $this->orderRepository = m::mock(OrderRepositoryInterface::class);
        $this->selcomCheckoutService = m::mock(SelcomCheckoutService::class);
        $this->sessionIdentifierService = m::mock(CheckoutSessionManagementService::class);

        $this->orderRepository->shouldReceive('loadRelation')->andReturnSelf();

        $this->handler = new CreateSelcomCheckoutHandler(
            $this->orderRepository,
            $this->selcomCheckoutService,
            $this->sessionIdentifierService,
            $this->app->make('config'),
        );
    }

    private function reservedOrder(): OrderDomainObject
    {
        return (new OrderDomainObject())
            ->setId(12)
            ->setEventId(3)
            ->setShortId('ORD123')
            ->setStatus(OrderStatus::RESERVED->name)
            ->setReservedUntil(Carbon::now()->addMinutes(10)->toDateTimeString())
            ->setSessionId('session-abc')
            ->setCurrency('TZS')
            ->setTotalGross(25000);
    }

    public function test_throws_when_the_order_cannot_be_found(): void
    {
        $this->orderRepository->shouldReceive('findByShortId')->once()->andReturnNull();

        $this->expectException(UnauthorizedException::class);

        $this->handler->handle('ORD123');
    }

    public function test_throws_when_the_session_cannot_be_verified(): void
    {
        $this->orderRepository->shouldReceive('findByShortId')->once()->andReturn($this->reservedOrder());
        $this->sessionIdentifierService->shouldReceive('verifySession')->once()->andReturnFalse();

        $this->expectException(UnauthorizedException::class);

        $this->handler->handle('ORD123');
    }

    public function test_throws_when_the_order_has_not_reached_the_payment_step(): void
    {
        $order = $this->reservedOrder();

        $this->orderRepository->shouldReceive('findByShortId')->once()->andReturn($order);
        $this->sessionIdentifierService->shouldReceive('verifySession')->once()->andReturnTrue();
        $this->selcomCheckoutService->shouldNotReceive('createCheckout');

        $this->expectException(ResourceConflictException::class);
        $this->expectExceptionMessage(__('Sorry, this order is not ready for payment.'));

        $this->handler->handle('ORD123');
    }

    public function test_throws_when_the_order_has_no_email(): void
    {
        $order = $this->reservedOrder()
            ->setPaymentStatus(OrderPaymentStatus::AWAITING_PAYMENT->name);

        $this->orderRepository->shouldReceive('findByShortId')->once()->andReturn($order);
        $this->sessionIdentifierService->shouldReceive('verifySession')->once()->andReturnTrue();
        $this->selcomCheckoutService->shouldNotReceive('createCheckout');

        $this->expectException(ResourceConflictException::class);

        $this->handler->handle('ORD123');
    }

    public function test_creates_a_checkout_with_frontend_redirect_urls(): void
    {
        $order = $this->reservedOrder()
            ->setPaymentStatus(OrderPaymentStatus::AWAITING_PAYMENT->name)
            ->setEmail('amina@example.test');

        $this->orderRepository->shouldReceive('findByShortId')->once()->andReturn($order);
        $this->sessionIdentifierService->shouldReceive('verifySession')->once()->andReturnTrue();

        $selcomPayment = (new SelcomPaymentDomainObject())
            ->setId(9)
            ->setOrderId(12)
            ->setSelcomOrderId('TORD123-AAAA')
            ->setPaymentGatewayUrl('https://pay.selcom.test/checkout/abc');

        $this->selcomCheckoutService
            ->shouldReceive('createCheckout')
            ->once()
            ->withArgs(function (
                OrderDomainObject $passedOrder,
                ?string           $buyerPhone,
                ?string           $redirectUrl,
                ?string           $cancelUrl,
            ) use ($order) {
                return $passedOrder === $order
                    && $buyerPhone === '0754123456'
                    && $redirectUrl === 'https://tikety.test/checkout/3/ORD123/summary'
                    && $cancelUrl === 'https://tikety.test/checkout/3/ORD123/payment';
            })
            ->andReturn($selcomPayment);

        $response = $this->handler->handle('ORD123', '0754123456');

        $this->assertSame('https://pay.selcom.test/checkout/abc', $response->paymentGatewayUrl);
        $this->assertSame('TORD123-AAAA', $response->selcomOrderId);
    }

    protected function tearDown(): void
    {
        m::close();
        parent::tearDown();
    }
}
