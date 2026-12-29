<?php

/**
 * Tail coverage tests for BerichtenboxProvider.
 *
 * @category Test
 * @package  OCA\Integriq\Tests\Unit\Service\DigitalPost
 *
 * @author    Conduction Development Team <info@conduction.nl>
 * @copyright 2026 Conduction B.V.
 * @license   EUPL-1.2
 *
 * SPDX-FileCopyrightText: 2026 Conduction B.V. <info@conduction.nl>
 * SPDX-License-Identifier: EUPL-1.2
 */

declare(strict_types=1);

namespace OCA\Integriq\Tests\Unit\Service\DigitalPost;

use OCA\Integriq\Adapters\Berichtenbox\BerichtenboxClient;
use OCA\Integriq\Adapters\Berichtenbox\BerichtenboxClientMock;
use OCA\Integriq\Adapters\Berichtenbox\BerichtenboxException;
use OCA\Integriq\Adapters\Berichtenbox\BerichtenboxLetterBuilder;
use OCA\Integriq\Service\DigitalPost\BerichtenboxProvider;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\TestCase;
use Psr\Log\LoggerInterface;
use RuntimeException;

/**
 * Covers an unexpected transport failure during send and malformed inbound fixtures.
 */
#[CoversClass(\OCA\Integriq\Service\DigitalPost\BerichtenboxProvider::class)]
class BerichtenboxProviderTail2Test extends TestCase {

	/**
	 * A complete live source.
	 *
	 * @return array<string,mixed>
	 */
	private function config(): array {
		return [
			'providerId' => 'berichtenbox',
			'certificateRef' => 'sha256:ab12',
			'senderOin' => '00000001234567890000',
			'adapterUrl' => 'http://ebms:8080/service/rest/v19/ebms',
			'cpaId' => 'cpa-1',
			'toPartyId' => '00000004003214345001',
			'service' => 'urn:osb:services:GLOBE-R',
			'wusEndpoint' => 'https://wus.example/BerichtenboxValidatieService',
			'berichtTypes' => ['besluit' => 'BESLUIT'],
		];
	}//end config()

	/**
	 * Any non-Berichtenbox failure in delivery is a transport refusal, logged once.
	 *
	 * @return void
	 */
	public function testUnexpectedDeliveryFailureIsATransportRefusal(): void {
		$client = $this->createMock(BerichtenboxClient::class);
		$client->method('flavour')->willReturn('https');
		$client->method('configurationRefusals')->willReturn([]);
		$client->method('checkSubscriptions')->willReturn(['999993653' => true]);
		$client->method('deliver')->willThrowException(new RuntimeException('connection reset'));
		$logger = $this->createMock(LoggerInterface::class);
		$logger->expects($this->once())->method('warning')
			->with('digital-post.berichtenbox.send-failed', ['error' => 'connection reset']);

		$provider = new BerichtenboxProvider($client, $logger, new BerichtenboxLetterBuilder());
		$result = $provider->send(
			['recipient' => '999993653', 'subject' => 'Besluit', 'body' => 'Beste,', 'attachments' => [], 'category' => 'besluit', 'caseRef' => 'Z-1'],
			$this->config()
		);

		$this->assertSame(BerichtenboxException::CODE_TRANSPORT, $result->getCode());
		$this->assertSame('connection reset', $result->getError());
	}//end testUnexpectedDeliveryFailureIsATransportRefusal()

	/**
	 * Inbound fixture entries that are not maps are skipped on a mock-backed source.
	 *
	 * @return void
	 */
	public function testNonMapInboundFixtureEntriesAreSkipped(): void {
		$provider = new BerichtenboxProvider(new BerichtenboxClientMock(), $this->createMock(LoggerInterface::class), new BerichtenboxLetterBuilder());

		$items = $provider->pollInbound(['inboundFixture' => ['junk', 42, ['sender' => 'burger', 'subject' => 'Vraag']]]);

		$this->assertCount(1, $items);
		$this->assertSame('burger', $items[0]['sender']);
	}//end testNonMapInboundFixtureEntriesAreSkipped()
}//end class
