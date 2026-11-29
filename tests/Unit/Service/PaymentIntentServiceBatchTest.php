<?php

/**
 * PaymentIntentService::submitBatch() unit tests
 *
 * The batch goes to the binding the source names, through the registry, and
 * the result keeps one line per submitted line in order: a line the binding
 * left unanswered, or answered with a status outside `accepted`/`refused`, is
 * reported refused so it is never taken as paid.
 *
 * @category Test
 * @package  OCA\Integriq\Tests\Unit\Service
 *
 * @author    Conduction Development Team <info@conduction.nl>
 * @copyright 2026 Conduction B.V.
 * @license   EUPL-1.2 https://joinup.ec.europa.eu/collection/eupl/eupl-text-eupl-12
 *
 * SPDX-FileCopyrightText: 2026 Conduction B.V. <info@conduction.nl>
 * SPDX-License-Identifier: EUPL-1.2
 *
 * @link https://www.Integriq.nl
 *
 * @spec openspec/changes/payment-batch-submission/specs/live-payment-providers/spec.md#requirement-req-lpp-011-a-sibling-app-submits-a-payment-batch-through-a-typed-command
 */

declare(strict_types=1);

namespace OCA\Integriq\Tests\Unit\Service;

use OCA\Integriq\Service\EventService;
use OCA\Integriq\Service\Payment\LogPaymentProvider;
use OCA\Integriq\Service\Payment\MolliePaymentProvider;
use OCA\Integriq\Service\Payment\PaymentBatchProviderInterface;
use OCA\Integriq\Service\Payment\PaymentProviderInterface;
use OCA\Integriq\Service\Payment\PaymentProviderRegistry;
use OCA\Integriq\Service\PaymentIntentService;
use OCA\Integriq\Tests\Helpers\ObjectServiceMockBuilder;
use OCA\OpenRegister\Db\ObjectEntity;
use OCP\IL10N;
use PHPUnit\Framework\TestCase;
use Psr\Log\NullLogger;

/**
 * Tests for the batch submission path of the payment service.
 */
class PaymentIntentServiceBatchTest extends TestCase {

	/**
	 * A batch binding answers only the first line and garbles the third: the
	 * second and third come back refused, in the order submitted.
	 *
	 * @return void
	 */
	public function testALineTheBindingDidNotAnswerIsReportedRefused(): void {
		$binding = new class implements PaymentProviderInterface, PaymentBatchProviderInterface {

			/**
			 * The batch the binding received.
			 *
			 * @var array<string, mixed>
			 */
			public array $received = [];

			public function getProviderId(): string {
				return 'bank';
			}

			public function createPayment(array $sourceConfiguration, array $payload): array {
				return [];
			}

			public function fetchPaymentStatus(array $sourceConfiguration, string $providerPaymentId): array {
				return [];
			}

			public function fetchSettlements(array $sourceConfiguration, string $since): array {
				return [];
			}

			public function listTerminals(array $sourceConfiguration): array {
				return [];
			}

			public function submitBatch(array $sourceConfiguration, array $batch): array {
				$this->received = $batch;
				return [
					'providerBatchId' => 'B-1',
					'lines' => [
						['lineRef' => 'L3', 'providerPaymentId' => 'x', 'status' => 'pending'],
						['lineRef' => 'L1', 'providerPaymentId' => 'CT-1', 'status' => 'accepted'],
					],
				];
			}
		};

		$objectService = ObjectServiceMockBuilder::make($this);
		$source        = new ObjectEntity();
		$source->setObject(['slug' => 'bank-live', 'type' => 'payment', 'configuration' => ['provider' => 'bank']]);
		$objectService->method('findAll')->willReturn(['results' => [$source], 'total' => 1]);
		$l = $this->createMock(IL10N::class);
		$l->method('t')->willReturnArgument(0);

		$service = new PaymentIntentService(
			$objectService,
			new LogPaymentProvider(),
			$this->createMock(MolliePaymentProvider::class),
			$this->createMock(EventService::class),
			$l,
			new NullLogger(),
			new PaymentProviderRegistry(providers: [$binding])
		);

		$line   = ['amount' => ['value' => '10.00', 'currency' => 'EUR'], 'creditorName' => 'A', 'creditorIban' => 'NL91ABNA0417164300'];
		$result = $service->submitBatch(
			payload: [
				'batchRef' => 'run-9',
				'debtorIban' => 'NL02ABNA0123456789',
				'executionDate' => '2026-12-01',
				'sourceSlug' => 'bank-live',
				'lines' => [['lineRef' => 'L1'] + $line, ['lineRef' => 'L2'] + $line, ['lineRef' => 'L3'] + $line],
			]
		);

		$this->assertSame('run-9', $binding->received['batchRef']);
		$this->assertSame('B-1', $result['providerBatchId']);
		$this->assertSame('bank', $result['provider']);
		$this->assertFalse($result['dormant']);
		$this->assertSame(
			[
				['lineRef' => 'L1', 'providerPaymentId' => 'CT-1', 'status' => 'accepted', 'reason' => ''],
				['lineRef' => 'L2', 'providerPaymentId' => '', 'status' => 'refused', 'reason' => 'The provider did not answer this line.'],
				['lineRef' => 'L3', 'providerPaymentId' => '', 'status' => 'refused', 'reason' => 'The provider did not answer this line.'],
			],
			$result['lines']
		);
	}//end testALineTheBindingDidNotAnswerIsReportedRefused()
}//end class
