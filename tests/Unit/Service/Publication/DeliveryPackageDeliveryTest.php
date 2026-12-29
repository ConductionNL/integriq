<?php

/**
 * SPDX-FileCopyrightText: 2026 Conduction B.V. <info@conduction.nl>
 * SPDX-License-Identifier: EUPL-1.2
 */

declare(strict_types=1);

namespace OCA\Integriq\Tests\Unit\Service\Publication;

use OCA\Integriq\Service\CallServiceInterface;
use OCA\Integriq\Service\ConnectionStoreInterface;
use OCA\Integriq\Service\Publication\DeliveryPackageDelivery;
use OCA\OpenRegister\Db\ObjectEntity;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\TestCase;
use Psr\Log\NullLogger;
use RuntimeException;

/**
 * A built package is delivered through a configured, here stubbed, source (REQ-WOOM-006).
 */
#[CoversClass(\OCA\Integriq\Service\Publication\DeliveryPackageDelivery::class)]
class DeliveryPackageDeliveryTest extends TestCase {

	/**
	 * The calls the stubbed source received.
	 *
	 * @var list<array{endpoint: string, method: string, config: array<string,mixed>}>
	 */
	private array $calls = [];

	/**
	 * A delivery over a stubbed source.
	 *
	 * @param array<string,mixed>|RuntimeException|null $answer The call log's object, a failure, or null for no source.
	 *
	 * @return DeliveryPackageDelivery
	 */
	private function delivery(array|RuntimeException|null $answer): DeliveryPackageDelivery {
		$source = new ObjectEntity();
		$source->setUuid('source-1');

		$connections = $this->createMock(originalClassName: ConnectionStoreInterface::class);
		$known = [];
		if ($answer !== null) {
			$known['national-register'] = $source;
		}

		$connections->method('findSourceBySlug')->willReturnCallback(
			static fn (string $slug): ?ObjectEntity => ($known[$slug] ?? null)
		);
		$connections->method('readSourceRaw')->willReturnArgument(0);

		$calls = $this->createMock(originalClassName: CallServiceInterface::class);
		$calls->method('call')->willReturnCallback(
			function (ObjectEntity $source, string $endpoint = '', string $method = 'GET', array $config = []) use ($answer): ObjectEntity {
				$this->calls[] = ['endpoint' => $endpoint, 'method' => $method, 'config' => $config];
				if ($answer instanceof RuntimeException) {
					throw $answer;
				}

				$log = new ObjectEntity();
				$log->setObject((array)$answer);

				return $log;
			}
		);

		return new DeliveryPackageDelivery(connections: $connections, calls: $calls, logger: new NullLogger());
	}//end delivery()

	/**
	 * A built package.
	 *
	 * @param array<string,mixed> $extra Extra fields.
	 *
	 * @return array<string,mixed>
	 */
	private function package(array $extra = []): array {
		return $extra + [
			'sourceSlug' => 'national-register',
			'deliveryEndpoint' => '/deliveries',
			'title' => 'Statutes 2026',
			'document' => 'doc-1',
			'versions' => ['v1'],
		];
	}//end package()

	/**
	 * GIVEN a built package and a configured delivery source WHEN the register
	 * accepts it THEN the register's reference is returned.
	 *
	 * @return void
	 */
	public function testAnAcceptedDeliveryKeepsTheReference(): void {
		$outcome = $this->delivery(answer: ['statusCode' => 201, 'response' => ['body' => '{"reference":"CVDR123"}']])
			->deliver(package: $this->package(), uuid: 'p-1');

		$this->assertSame(expected: ['reference' => 'CVDR123', 'error' => ''], actual: $outcome);
		$this->assertSame(expected: '/deliveries', actual: $this->calls[0]['endpoint']);
		$this->assertSame(expected: 'POST', actual: $this->calls[0]['method']);
		$this->assertSame(
			expected: ['package' => 'p-1', 'title' => 'Statutes 2026', 'document' => 'doc-1', 'versions' => ['v1']],
			actual: $this->calls[0]['config']['json']
		);
	}//end testAnAcceptedDeliveryKeepsTheReference()

	/**
	 * The answer field that holds the reference is package data.
	 *
	 * @return void
	 */
	public function testTheReferenceFieldIsConfigurable(): void {
		$outcome = $this->delivery(answer: ['statusCode' => 200, 'response' => ['body' => ['id' => 42]]])
			->deliver(package: $this->package(extra: ['remoteReferenceField' => 'id']), uuid: 'p-1');

		$this->assertSame(expected: '42', actual: $outcome['reference']);
	}//end testTheReferenceFieldIsConfigurable()

	/**
	 * No source, a failed call, a refusal and an answer without a reference
	 * each come back as an error, never as a reference.
	 *
	 * @return void
	 */
	public function testWhatIsNotADeliveryIsAnError(): void {
		$noSource = $this->delivery(answer: null)->deliver(package: $this->package(), uuid: 'p-1');
		$this->assertStringContainsString(needle: 'national-register', haystack: $noSource['error']);
		$this->assertSame(expected: [], actual: $this->calls);

		$unnamed = $this->delivery(answer: [])->deliver(package: $this->package(extra: ['sourceSlug' => ' ']), uuid: 'p-1');
		$this->assertNotSame(expected: '', actual: $unnamed['error']);

		$failed = $this->delivery(answer: new RuntimeException('timeout'))->deliver(package: $this->package(), uuid: 'p-1');
		$this->assertStringContainsString(needle: 'timeout', haystack: $failed['error']);

		$refused = $this->delivery(answer: ['statusCode' => 422, 'response' => ['body' => '{"detail":"Schema invalid"}']])
			->deliver(package: $this->package(), uuid: 'p-1');
		$this->assertSame(expected: ['reference' => '', 'error' => 'Schema invalid'], actual: $refused);

		$bare = $this->delivery(answer: ['statusCode' => 500])->deliver(package: $this->package(), uuid: 'p-1');
		$this->assertSame(expected: 'The register answered HTTP 500.', actual: $bare['error']);

		$silent = $this->delivery(answer: ['statusCode' => 202, 'response' => ['body' => '{}']])->deliver(package: $this->package(), uuid: 'p-1');
		$this->assertSame(expected: '', actual: $silent['reference']);
		$this->assertStringContainsString(needle: '"reference"', haystack: $silent['error']);
	}//end testWhatIsNotADeliveryIsAnError()
}//end class
