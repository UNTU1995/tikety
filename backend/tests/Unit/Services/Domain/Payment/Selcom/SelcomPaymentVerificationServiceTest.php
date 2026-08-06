<?php

namespace Tests\Unit\Services\Domain\Payment\Selcom;

use HiEvents\DomainObjects\Generated\SelcomPaymentDomainObjectAbstract;
use HiEvents\DomainObjects\SelcomPaymentDomainObject;
use HiEvents\Exceptions\Selcom\SelcomPaymentFailedException;
use HiEvents\Repository\Interfaces\SelcomPaymentsRepositoryInterface;
use HiEvents\Services\Domain\Payment\Selcom\SelcomOrderCompletionService;
use HiEvents\Services\Domain\Payment\Selcom\SelcomPaymentVerificationService;
use HiEvents\Services\Infrastructure\Selcom\SelcomProxyClient;
use Mockery as m;
use Psr\Log\LoggerInterface;
use Tests\TestCase;

class SelcomPaymentVerificationServiceTest extends TestCase
{
    private SelcomProxyClient $selcomProxyClient;
    private SelcomPaymentsRepositoryInterface $selcomPaymentsRepository;
    private SelcomOrderCompletionService $orderCompletionService;
    private LoggerInterface $logger;
    private SelcomPaymentVerificationService $service;

    protected function setUp(): void
    {
        parent::setUp();

        $this->selcomProxyClient = m::mock(SelcomProxyClient::class);
        $this->selcomPaymentsRepository = m::mock(SelcomPaymentsRepositoryInterface::class);
        $this->orderCompletionService = m::mock(SelcomOrderCompletionService::class);
        $this->logger = m::mock(LoggerInterface::class)->shouldIgnoreMissing();

        $this->service = new SelcomPaymentVerificationService(
            $this->selcomProxyClient,
            $this->selcomPaymentsRepository,
            $this->orderCompletionService,
            $this->logger,
        );
    }

    private function pendingPayment(): SelcomPaymentDomainObject
    {
        return (new SelcomPaymentDomainObject())
            ->setId(77)
            ->setOrderId(12)
            ->setSelcomOrderId('TABC1234-XY9Z')
            ->setPaymentStatus(SelcomPaymentVerificationService::STATUS_PENDING)
            ->setCurrency('TZS')
            ->setAmount(25000);
    }

    private function statusResponse(string $paymentStatus, array $extra = []): array
    {
        return [
            'resultcode' => '000',
            'data' => [
                array_merge(['payment_status' => $paymentStatus], $extra),
            ],
        ];
    }

    public function test_completed_status_completes_the_order(): void
    {
        $payment = $this->pendingPayment();

        $this->selcomProxyClient
            ->shouldReceive('getOrderStatus')
            ->once()
            ->with('TABC1234-XY9Z')
            ->andReturn($this->statusResponse('COMPLETED', [
                'transid' => 'TX-9001',
                'reference' => 'REF-9001',
            ]));

        $this->orderCompletionService
            ->shouldReceive('completeOrder')
            ->once()
            ->with($payment, 'TX-9001', 'REF-9001');

        $this->selcomPaymentsRepository->shouldNotReceive('updateWhere');

        $result = $this->service->verifyAndCompleteIfPaid($payment);

        $this->assertSame(SelcomPaymentVerificationService::STATUS_COMPLETED, $result);
    }

    public function test_lowercase_completed_status_is_normalised_and_completes_the_order(): void
    {
        $payment = $this->pendingPayment();

        $this->selcomProxyClient
            ->shouldReceive('getOrderStatus')
            ->once()
            ->andReturn($this->statusResponse('completed'));

        $this->orderCompletionService
            ->shouldReceive('completeOrder')
            ->once();

        $this->assertSame(
            SelcomPaymentVerificationService::STATUS_COMPLETED,
            $this->service->verifyAndCompleteIfPaid($payment),
        );
    }

    public function test_pending_status_does_not_complete_the_order(): void
    {
        $payment = $this->pendingPayment();

        $this->selcomProxyClient
            ->shouldReceive('getOrderStatus')
            ->once()
            ->andReturn($this->statusResponse('PENDING'));

        $this->orderCompletionService->shouldNotReceive('completeOrder');
        $this->selcomPaymentsRepository->shouldNotReceive('updateWhere');

        $this->assertSame(
            SelcomPaymentVerificationService::STATUS_PENDING,
            $this->service->verifyAndCompleteIfPaid($payment),
        );
    }

    public function test_missing_payment_status_is_treated_as_pending(): void
    {
        $payment = $this->pendingPayment();

        $this->selcomProxyClient
            ->shouldReceive('getOrderStatus')
            ->once()
            ->andReturn(['resultcode' => '000']);

        $this->orderCompletionService->shouldNotReceive('completeOrder');

        $this->assertSame(
            SelcomPaymentVerificationService::STATUS_PENDING,
            $this->service->verifyAndCompleteIfPaid($payment),
        );
    }

    public function test_cancel_status_marks_the_payment_as_cancelled(): void
    {
        $payment = $this->pendingPayment();

        $this->selcomProxyClient
            ->shouldReceive('getOrderStatus')
            ->once()
            ->andReturn($this->statusResponse('CANCEL'));

        $this->orderCompletionService->shouldNotReceive('completeOrder');

        $this->selcomPaymentsRepository
            ->shouldReceive('updateWhere')
            ->once()
            ->with(
                [SelcomPaymentDomainObjectAbstract::PAYMENT_STATUS => SelcomPaymentVerificationService::STATUS_CANCELLED],
                [SelcomPaymentDomainObjectAbstract::ID => 77],
            )
            ->andReturn(1);

        $this->assertSame(
            SelcomPaymentVerificationService::STATUS_CANCELLED,
            $this->service->verifyAndCompleteIfPaid($payment),
        );
    }

    public function test_cancelled_status_marks_the_payment_as_cancelled(): void
    {
        $payment = $this->pendingPayment();

        $this->selcomProxyClient
            ->shouldReceive('getOrderStatus')
            ->once()
            ->andReturn($this->statusResponse('CANCELLED'));

        $this->orderCompletionService->shouldNotReceive('completeOrder');

        $this->selcomPaymentsRepository
            ->shouldReceive('updateWhere')
            ->once()
            ->andReturn(1);

        $this->assertSame(
            SelcomPaymentVerificationService::STATUS_CANCELLED,
            $this->service->verifyAndCompleteIfPaid($payment),
        );
    }

    public function test_failing_status_call_returns_pending_and_does_not_complete_the_order(): void
    {
        $payment = $this->pendingPayment();

        $this->selcomProxyClient
            ->shouldReceive('getOrderStatus')
            ->once()
            ->andThrow(new SelcomPaymentFailedException(__('Selcom request failed with status :status', ['status' => 502])));

        $this->orderCompletionService->shouldNotReceive('completeOrder');
        $this->selcomPaymentsRepository->shouldNotReceive('updateWhere');

        $this->assertSame(
            SelcomPaymentVerificationService::STATUS_PENDING,
            $this->service->verifyAndCompleteIfPaid($payment),
        );
    }

    public function test_already_completed_payment_short_circuits(): void
    {
        $payment = $this->pendingPayment()
            ->setPaymentStatus(SelcomPaymentVerificationService::STATUS_COMPLETED);

        $this->selcomProxyClient->shouldNotReceive('getOrderStatus');
        $this->orderCompletionService->shouldNotReceive('completeOrder');
        $this->selcomPaymentsRepository->shouldNotReceive('updateWhere');

        $this->assertSame(
            SelcomPaymentVerificationService::STATUS_COMPLETED,
            $this->service->verifyAndCompleteIfPaid($payment),
        );
    }

    protected function tearDown(): void
    {
        m::close();
        parent::tearDown();
    }
}
