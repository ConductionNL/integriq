<?php

/**
 * ExchangeTargetDispatcher: records reach the right adapter, one at a time.
 *
 * @category Test
 * @package  OCA\Integriq\Tests\Unit\Service\Exchange
 *
 * @author    Conduction Development Team <info@conduction.nl>
 * @copyright 2026 Conduction B.V.
 * @license   EUPL-1.2 https://joinup.ec.europa.eu/collection/eupl/eupl-text-eupl-12
 *
 * SPDX-FileCopyrightText: 2026 Conduction B.V. <info@conduction.nl>
 * SPDX-License-Identifier: EUPL-1.2
 *
 * @link https://www.Integriq.nl
 */

declare(strict_types=1);

namespace OCA\Integriq\Tests\Unit\Service\Exchange;

use OCA\Integriq\Adapters\Swv\SwvHandoffClient;
use OCA\Integriq\Exception\RodProviderException;
use OCA\Integriq\Exception\VerzuimloketTranslationException;
use OCA\Integriq\Service\Exchange\ExchangeHandOff;
use OCA\Integriq\Service\Exchange\ExchangeTargetDispatcher;
use OCA\Integriq\Service\OsoService;
use OCA\Integriq\Service\RodService;
use OCA\Integriq\Service\UwlrEduVService;
use OCA\Integriq\Service\VerzuimloketService;
use OCA\Integriq\Sources\Swv\SwvHandoffSourceAdapter;
use OCP\IAppConfig;
use PHPUnit\Framework\MockObject\MockObject;
use PHPUnit\Framework\TestCase;
use Psr\Log\LoggerInterface;

/**
 * REQ-005 scenarios.
 */
class ExchangeTargetDispatcherTest extends TestCase {

	/**
	 * @var RodService&MockObject
	 */
	private $rod;

	/**
	 * @var VerzuimloketService&MockObject
	 */
	private $verzuimloket;

	/**
	 * @var OsoService&MockObject
	 */
	private $oso;

	/**
	 * @var UwlrEduVService&MockObject
	 */
	private $uwlr;

	/**
	 * @var SwvHandoffClient&MockObject
	 */
	private $swvClient;

	/**
	 * The dispatcher under test.
	 *
	 * @var ExchangeTargetDispatcher
	 */
	private ExchangeTargetDispatcher $dispatcher;

	/**
	 * Set up adapter doubles. The SWV facade is final, so it is built for real
	 * around a client double.
	 *
	 * @return void
	 */
	protected function setUp(): void {
		parent::setUp();

		$this->rod = $this->createMock(RodService::class);
		$this->verzuimloket = $this->createMock(VerzuimloketService::class);
		$this->oso = $this->createMock(OsoService::class);
		$this->uwlr = $this->createMock(UwlrEduVService::class);
		$this->swvClient = $this->createMock(SwvHandoffClient::class);

		$swv = new SwvHandoffSourceAdapter(
			$this->createMock(IAppConfig::class),
			$this->createMock(LoggerInterface::class),
			$this->swvClient
		);

		$this->dispatcher = new ExchangeTargetDispatcher(
			$this->rod,
			$this->verzuimloket,
			$this->oso,
			$this->uwlr,
			$swv,
			$this->createMock(\OCP\EventDispatcher\IEventDispatcher::class),
			$this->createMock(LoggerInterface::class)
		);

	}//end setUp()

	/**
	 * Two allowed learner records.
	 *
	 * @return array<int, array<string, mixed>> The records.
	 */
	private function records(): array {
		return [
			['recordId' => 'a', 'sourceKind' => 'learner-profile', 'data' => ['voornamen' => 'Sanne', 'bsn' => '111']],
			['recordId' => 'b', 'sourceKind' => 'learner-profile', 'data' => ['voornamen' => 'Daan', 'bsn' => '222']],
		];

	}//end records()

	/**
	 * A ROD export sends one bericht per record with the scope's berichtsoort
	 * and the kenmerk job:record.
	 *
	 * @return void
	 *
	 * @spec openspec/specs/exchange-jobs/spec.md#scenario-a-rod-export-sends-one-bericht-per-record
	 */
	public function testARodExportSendsOneBerichtPerRecord(): void {
		$calls = [];
		$this->rod->expects($this->exactly(2))->method('sendBericht')->willReturnCallback(
			static function (string $berichtsoort, string $kenmerk, array $payload) use (&$calls): array {
				$calls[] = [$berichtsoort, $kenmerk, $payload['voornamen']];
				return ['ref' => $kenmerk, 'berichtsoort' => $berichtsoort, 'status' => 'sent'];
			}
		);

		$outcome = $this->dispatcher->dispatch(new ExchangeHandOff('job-1', 'bron-rod', 'export', ['berichtsoort' => 'inschrijving'], $this->records()));

		$this->assertSame(['a', 'b'], $outcome['accepted']);
		$this->assertSame([], $outcome['rejected']);
		$this->assertSame([['inschrijving', 'job-1:a', 'Sanne'], ['inschrijving', 'job-1:b', 'Daan']], $calls);

	}//end testARodExportSendsOneBerichtPerRecord()

	/**
	 * A record's own parameter beats the scope's.
	 *
	 * @return void
	 */
	public function testARecordParameterBeatsTheScope(): void {
		$this->rod->expects($this->once())->method('sendBericht')
			->with('uitschrijving', 'job-1:a', $this->anything())
			->willReturn(['status' => 'sent']);

		$this->dispatcher->dispatch(new ExchangeHandOff(
			'job-1',
			'bron-rod',
			'export',
			['berichtsoort' => 'inschrijving'],
			[['recordId' => 'a', 'sourceKind' => 'learner-profile', 'data' => ['berichtsoort' => 'uitschrijving']]]
		));

	}//end testARecordParameterBeatsTheScope()

	/**
	 * One record fails translation, the other is sent.
	 *
	 * @return void
	 *
	 * @spec openspec/specs/exchange-jobs/spec.md#scenario-one-record-fails-translation
	 */
	public function testOneRecordFailsTranslation(): void {
		$this->verzuimloket->method('sendMelding')->willReturnCallback(
			static function (string $type, string $kenmerk, array $payload): array {
				if ($kenmerk === 'job-2:b') {
					throw new VerzuimloketTranslationException('Required field "bsn" is missing for eerste-melding.');
				}

				return ['status' => 'sent'];
			}
		);

		$outcome = $this->dispatcher->dispatch(new ExchangeHandOff('job-2', 'leerplicht', 'export', [], $this->records()));

		$this->assertSame(['a'], $outcome['accepted']);
		$this->assertCount(1, $outcome['rejected']);
		$this->assertSame('translation-failed', $outcome['rejected'][0]['errorCode']);
		$this->assertSame(['bsn'], $outcome['rejected'][0]['offendingFields']);
		$this->assertSame('b', $outcome['rejected'][0]['recordId']);

	}//end testOneRecordFailsTranslation()

	/**
	 * A transport failure is send-failed, with no field names.
	 *
	 * @return void
	 */
	public function testATransportFailureIsSendFailed(): void {
		$this->rod->method('sendBericht')->willThrowException(new RodProviderException('No active ROD source'));

		$outcome = $this->dispatcher->dispatch(new ExchangeHandOff('job-3', 'bron-rod', 'export', [], $this->records()));

		$this->assertSame([], $outcome['accepted']);
		$this->assertSame('send-failed', $outcome['rejected'][0]['errorCode']);
		$this->assertSame([], $outcome['rejected'][0]['offendingFields']);

	}//end testATransportFailureIsSendFailed()

	/**
	 * The UWLR, Edu-V, Basispoort, Entree and OSO handlers call their own sends.
	 *
	 * @return void
	 */
	public function testTheOtherHandledTargetsCallTheirAdapters(): void {
		$record = [['recordId' => 'a', 'sourceKind' => 'learner-profile', 'data' => ['eckId' => 'x']]];

		$this->uwlr->expects($this->once())->method('sendUwlrExport')->with('j:a', 'group', $this->anything())->willReturn([]);
		$this->uwlr->expects($this->once())->method('sendEduVExport')->with('j:a', 'onderwijsdeelnemers', $this->anything())->willReturn([]);
		$this->uwlr->expects($this->once())->method('syncBasispoort')->willReturn([]);
		$this->uwlr->expects($this->once())->method('syncEntreeContent')->willReturn([]);
		$this->oso->expects($this->once())->method('sendExport')->with('j:a', ['eckId' => 'x'])->willReturn([]);

		$this->assertSame(['a'], $this->dispatcher->dispatch(new ExchangeHandOff('j', 'uwlr', 'export', ['subtype' => 'group'], $record))['accepted']);
		$this->assertSame(['a'], $this->dispatcher->dispatch(new ExchangeHandOff('j', 'edu-v', 'export', [], $record))['accepted']);
		$this->assertSame(['a'], $this->dispatcher->dispatch(new ExchangeHandOff('j', 'basispoort', 'sync', [], $record))['accepted']);
		$this->assertSame(['a'], $this->dispatcher->dispatch(new ExchangeHandOff('j', 'entree-content', 'sync', [], $record))['accepted']);
		$this->assertSame(['a'], $this->dispatcher->dispatch(new ExchangeHandOff('j', 'oso', 'export', [], $record))['accepted']);

	}//end testTheOtherHandledTargetsCallTheirAdapters()

	/**
	 * An SWV hand-off needs a receiver; with one, an acknowledgement counts.
	 *
	 * @return void
	 *
	 * @spec openspec/specs/exchange-jobs/spec.md#scenario-an-swv-hand-off-without-a-receiver
	 */
	public function testAnSwvHandOffNeedsAReceiver(): void {
		$record = [['recordId' => 's', 'sourceKind' => 'support-request', 'data' => ['hulpvraagDomein' => 'gedrag']]];

		$this->assertSame('source-missing', $this->dispatcher->dispatch(new ExchangeHandOff('j', 'swv', 'export', [], $record))['refusal']);

		$this->swvClient->expects($this->once())->method('handOff')->with('swv-kindkans', ['hulpvraagDomein' => 'gedrag'])
			->willReturn(['acceptedStatus' => 'received']);
		$outcome = $this->dispatcher->dispatch(new ExchangeHandOff('j', 'swv', 'export', ['receiverId' => 'swv-kindkans'], $record));
		$this->assertSame(['s'], $outcome['accepted']);

	}//end testAnSwvHandOffNeedsAReceiver()

	/**
	 * An unreachable SWV receiver: the dossier is not accepted but rejected as
	 * send-failed, so the job runner keeps it as a rejection to resubmit, and the
	 * other dossier of the job still goes through.
	 *
	 * @return void
	 *
	 * @spec openspec/specs/swv-handoff/spec.md#scenario-a-failed-hand-off-is-kept
	 */
	public function testAnUnreachableSwvReceiverKeepsTheDossierAsASendFailure(): void {
		$records = [
			['recordId' => 's-1', 'sourceKind' => 'support-request', 'data' => ['hulpvraagDomein' => 'gedrag']],
			['recordId' => 's-2', 'sourceKind' => 'support-request', 'data' => ['hulpvraagDomein' => 'leren']],
		];
		$this->swvClient->expects($this->exactly(2))->method('handOff')->willReturnCallback(
			static function (string $receiverId, array $dossier): array {
				if ($dossier['hulpvraagDomein'] === 'gedrag') {
					throw new \OCA\Integriq\Adapters\Support\SupplierCallException(message: 'swv-kindkans answered /handoff with status 503.');
				}

				return ['referenceId' => 'SWV-9', 'acceptedStatus' => 'received'];
			}
		);

		$outcome = $this->dispatcher->dispatch(new ExchangeHandOff('job-swv', 'swv', 'export', ['receiverId' => 'swv-kindkans'], $records));

		$this->assertNull($outcome['refusal']);
		$this->assertSame(['s-2'], $outcome['accepted'], 'the reachable hand-off still goes through');
		$this->assertCount(1, $outcome['rejected']);
		$this->assertSame('s-1', $outcome['rejected'][0]['recordId'], 'the failed dossier is kept for a resubmission');
		$this->assertSame('support-request', $outcome['rejected'][0]['sourceKind']);
		$this->assertSame('send-failed', $outcome['rejected'][0]['errorCode'], 'the failure is recorded');

	}//end testAnUnreachableSwvReceiverKeepsTheDossierAsASendFailure()

	/**
	 * A target without an adapter has no handler; the three landed imports do.
	 *
	 * @return void
	 *
	 * @spec openspec/specs/exchange-jobs/spec.md#requirement-req-010-an-import-job-hands-its-records-to-the-owning-app
	 */
	public function testATargetWithoutAnAdapter(): void {
		$this->assertFalse($this->dispatcher->supports('surfconext', 'sync'));
		$this->assertFalse($this->dispatcher->supports('uwlr', 'import'));
		$this->assertSame('no-handler', $this->dispatcher->dispatch(new ExchangeHandOff('j', 'hr', 'import', [], []))['refusal']);
		foreach (['lvs-results', 'oso', 'migration-import', 'class-roster'] as $target) {
			$this->assertTrue($this->dispatcher->supports($target, 'import'), $target);
		}

		$this->assertSame(['export', 'import'], $this->dispatcher->handledDirections('oso'));
		$this->assertTrue($this->dispatcher->supports('oso', 'export'));

	}//end testATargetWithoutAnAdapter()
}//end class
