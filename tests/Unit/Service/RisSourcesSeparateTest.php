<?php

/**
 * Separate iBabs and NotuBiz sources each carry their own configuration.
 *
 * @category Test
 * @package  OCA\Integriq\Tests\Unit\Service
 *
 * @author    Conduction Development Team <info@conduction.nl>
 * @copyright 2026 Conduction B.V.
 * @license   EUPL-1.2 https://joinup.ec.europa.eu/collection/eupl/eupl-text-eupl-12
 *
 * @link https://www.Integriq.nl
 *
 * @spec openspec/specs/ibabs-notubiz-connector/spec.md#scenario-configure-separate-ibabs-and-notubiz-sources
 *
 * SPDX-FileCopyrightText: 2026 Conduction B.V. <info@conduction.nl>
 * SPDX-License-Identifier: EUPL-1.2
 */

declare(strict_types=1);

namespace OCA\Integriq\Tests\Unit\Service;

use OCA\Integriq\Service\AuthenticationService;
use OCA\Integriq\Service\CallService;
use OCA\Integriq\Service\IBabsConnectorService;
use OCA\Integriq\Service\ProposalDocuments;
use OCA\Integriq\Service\NotuBizConnectorService;
use OCA\Integriq\Tests\Helpers\ObjectServiceMockBuilder;
use OCA\OpenRegister\Db\ObjectEntity;
use OCP\Files\IRootFolder;
use PHPUnit\Framework\TestCase;
use Psr\Log\LoggerInterface;

/**
 * Two sources, one per RIS, used through one call service, never read each other's settings.
 *
 * @spec openspec/specs/ibabs-notubiz-connector/spec.md#scenario-configure-separate-ibabs-and-notubiz-sources
 */
class RisSourcesSeparateTest extends TestCase {

	/**
	 * Every call the shared call service received, as [source uuid, endpoint].
	 *
	 * @var list<array{0: string, 1: string}>
	 */
	private array $calls = [];

	/**
	 * A call service shared by both connectors, answering per source.
	 *
	 * @param array<string, int> $statusBySource The HTTP status each source answers with.
	 *
	 * @return CallService
	 */
	private function callService(array $statusBySource): CallService {
		$callService = $this->createStub(CallService::class);
		$callService->method('call')->willReturnCallback(
			function (ObjectEntity $source, string $endpoint) use ($statusBySource): ObjectEntity {
				$this->calls[] = [$source->getUuid(), $endpoint];
				$status = $statusBySource[$source->getUuid()];

				return ObjectServiceMockBuilder::objectEntity(
					$this,
					['statusCode' => $status, 'response' => ['statusCode' => $status, 'body' => '{"naam": "Gemeente B"}']],
					'call-log-'.count($this->calls)
				);
			}
		);

		return $callService;

	}//end callService()

	/**
	 * Each connector calls its own source at its own organisation, and one failing leaves the other working.
	 *
	 * @return void
	 *
	 * @spec openspec/specs/ibabs-notubiz-connector/spec.md#scenario-configure-separate-ibabs-and-notubiz-sources
	 */
	public function testEachSourceKeepsItsOwnConfigurationAndWorksAlone(): void {
		$ibabsSource = ObjectServiceMockBuilder::objectEntity(
			$this,
			['name' => 'iBabs college', 'location' => 'https://api.ibabs.example', 'configuration' => ['organisatieId' => 'gemeente-a']],
			'ibabs-source'
		);
		$notubizSource = ObjectServiceMockBuilder::objectEntity(
			$this,
			['name' => 'NotuBiz raad', 'location' => 'https://api.notubiz.example', 'configuration' => ['organisatieId' => 'gemeente-b']],
			'notubiz-source'
		);

		$callService = $this->callService(statusBySource: ['ibabs-source' => 200, 'notubiz-source' => 200]);
		$logger      = $this->createStub(LoggerInterface::class);
		$ibabs       = new IBabsConnectorService($callService, $logger, $this->createStub(IRootFolder::class), $this->createStub(ProposalDocuments::class));
		$notubiz     = new NotuBizConnectorService($callService, $this->createStub(AuthenticationService::class), $logger);

		$this->assertTrue($ibabs->testConnection($ibabsSource)['success']);
		$this->assertSame('Connection successful — organisation: Gemeente B', $notubiz->testConnection($notubizSource)['message']);
		$this->assertSame(
			[
				['ibabs-source', '/api/v1/organisations/gemeente-a/vergaderingen'],
				['notubiz-source', '/api/v1/organisations/gemeente-b'],
			],
			$this->calls,
			'each connector calls only its own source, at the organisation that source configures'
		);

		// Used independently: NotuBiz refusing its credentials does not touch the iBabs source.
		$this->calls = [];
		$callService = $this->callService(statusBySource: ['ibabs-source' => 200, 'notubiz-source' => 401]);
		$ibabs       = new IBabsConnectorService($callService, $logger, $this->createStub(IRootFolder::class), $this->createStub(ProposalDocuments::class));
		$notubiz     = new NotuBizConnectorService($callService, $this->createStub(AuthenticationService::class), $logger);

		$this->assertFalse($notubiz->testConnection($notubizSource)['success']);
		$this->assertTrue($ibabs->testConnection($ibabsSource)['success']);
		$this->assertSame(['organisatieId' => 'gemeente-a'], $ibabsSource->getObject()['configuration'], 'the iBabs source is not changed by the other');
		$this->assertSame(['organisatieId' => 'gemeente-b'], $notubizSource->getObject()['configuration']);

	}//end testEachSourceKeepsItsOwnConfigurationAndWorksAlone()

}//end class
