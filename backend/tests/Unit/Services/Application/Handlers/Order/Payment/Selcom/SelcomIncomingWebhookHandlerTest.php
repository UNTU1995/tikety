<?php

namespace Tests\Unit\Services\Application\Handlers\Order\Payment\Selcom;

use HiEvents\DomainObjects\Generated\SelcomPaymentDomainObjectAbstract;
use HiEvents\DomainObjects\SelcomPaymentDomainObject;
use HiEvents\Repository\Interfaces\SelcomPaymentsRepositoryInterface;
use HiEvents\Services\Application\Handlers\Order\Payment\Selcom\SelcomIncomingWebhookHandler;
use HiEvents\Services\Domain\Payment\Selcom\SelcomPaymentVerificationService;
use Mockery as m;
use Psr\Log\LoggerInterface;
use Tests\TestCase;

class SelcomIncomingWebhookHandlerTest extends TestCase
{
    private SelcomPaymentsRepositoryInterface $selcomPaymentsRepository;
    private SelcomPaymentVerificationService $verificationService;
    private LoggerInterface $logger;
    private SelcomIncomingWebhookHandler $handler;

    protected function setUp(): void
    {
        parent::setUp();

        $this->selcomPaymentsRepository = m::mock(SelcomPaymentsRepositoryInterface::class);
        $this->verificationService = m::mock(SelcomPaymentVerificationService::class);
        $this->logger = m::mock(LoggerInterface::class)->shouldIgnoreMissing();

        $this->handler = new SelcomIncomingWebhookHandler(
            $this->selcomPaymentsRepository,
            $this->verificationService,
            $this->logger,
        );
    }

    private function pendingPayment(): SelcomPaymentDomainObject
    {
        return (new SelcomPaymentDomainObject())
            ->setId(77)
            ->setOrderId(12)
            ->setSelcomOrderId('TABC1234-XY9Z')
            ->setPaymentStatus(SelcomPaymentVerificationService::STATUS_PENDING);
    }

    public function test_missing_order_id_is_handled_gracefully(): void
    {
        $this->logger->shouldReceive('warning')->once();
        $this->selcomPaymentsRepository->shouldNotReceive('findFirstWhere');
        $this->verificationService->shouldNotReceive('verifyAndCompleteIfPaid');

        $this->handler->handle(['payment_status' => 'COMPLETED']);

        $this->assertTrue(true);
    }

    public function test_unknown_order_id_is_handled_gracefully(): void
    {
        $this->logger->shouldReceive('warning')->once();

        $this->selcomPaymentsRepository
            ->shouldReceive('findFirstWhere')
            ->once()
            ->with([SelcomPaymentDomainObjectAbstract::SELCOM_ORDER_ID => 'DOES-NOT-EXIST'])
            ->andReturnNull();

        $this->verificationService->shouldNotReceive('verifyAndCompleteIfPaid');

        $this->handler->handle(['order_id' => 'DOES-NOT-EXIST', 'payment_status' => 'COMPLETED']);

        $this->assertTrue(true);
    }

    public function test_known_order_triggers_verification_and_never_trusts_the_payload_status(): void
    {
        $payment = $this->pendingPayment();

        $this->selcomPaymentsRepository
            ->shouldReceive('findFirstWhere')
            ->once()
            ->with([SelcomPaymentDomainObjectAbstract::SELCOM_ORDER_ID => 'TABC1234-XY9Z'])
            ->andReturn($payment);

        $this->selcomPaymentsRepository->shouldNotReceive('updateWhere');
        $this->selcomPaymentsRepository->shouldNotReceive('updateFromArray');

        $this->verificationService
            ->shouldReceive('verifyAndCompleteIfPaid')
            ->once()
            ->with($payment)
            ->andReturn(SelcomPaymentVerificationService::STATUS_PENDING);

        $this->handler->handle([
            'order_id' => 'TABC1234-XY9Z',
            'payment_status' => 'COMPLETED',
            'transid' => 'ATTACKER-SUPPLIED',
        ]);

        $this->assertSame(
            SelcomPaymentVerificationService::STATUS_PENDING,
            $payment->getPaymentStatus(),
        );
    }

    public function test_legacy_orderid_key_is_also_accepted(): void
    {
        $payment = $this->pendingPayment();

        $this->selcomPaymentsRepository
            ->shouldReceive('findFirstWhere')
            ->once()
            ->with([SelcomPaymentDomainObjectAbstract::SELCOM_ORDER_ID => 'TABC1234-XY9Z'])
            ->andReturn($payment);

        $this->verificationService
            ->shouldReceive('verifyAndCompleteIfPaid')
            ->once()
            ->andReturn(SelcomPaymentVerificationService::STATUS_COMPLETED);

        $this->handler->handle(['orderid' => 'TABC1234-XY9Z']);

        $this->assertTrue(true);
    }

    protected function tearDown(): void
    {
        m::close();
        parent::tearDown();
    }
}
