<?php

/**
 * Edge cases of the CloudEvents HTTP binding: empty bodies and odd attribute values.
 *
 * @category Test
 * @package  OCA\Integriq\Tests\Unit\Broker
 *
 * @author    Conduction Development Team <info@conduction.nl>
 * @copyright 2026 Conduction B.V.
 * @license   EUPL-1.2 https://joinup.ec.europa.eu/collection/eupl/eupl-text-eupl-12
 *
 * SPDX-FileCopyrightText: 2026 Conduction B.V. <info@conduction.nl>
 * SPDX-License-Identifier: EUPL-1.2
 */

declare(strict_types=1);

namespace OCA\Integriq\Tests\Unit\Broker;

use OCA\Integriq\Broker\CloudEventHttpBinding;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\TestCase;

/**
 * Covers the empty-body and fallback branches of CloudEventHttpBinding.
 */
#[CoversClass(CloudEventHttpBinding::class)]
final class CloudEventHttpBindingEdgeTest extends TestCase {

	/**
	 * The required attributes of every event in this test.
	 *
	 * @return array<string, string>
	 */
	private function attributes(): array {
		return ['specversion' => '1.0', 'id' => 'e1', 'source' => '/s', 'type' => 't'];
	}//end attributes()

	/**
	 * A binary event without a body decodes to its header attributes only.
	 *
	 * @return void
	 */
	public function testBinaryDecodeWithoutBodyCarriesNoData(): void {
		$headers = [
			'ce-specversion' => '1.0',
			'ce-id' => 'e1',
			'ce-source' => '/s',
			'ce-type' => 't',
		];
		$decoded = (new CloudEventHttpBinding())->decode('', static fn (string $name) => $headers[$name] ?? '');

		$this->assertSame($this->attributes(), $decoded);
	}//end testBinaryDecodeWithoutBodyCarriesNoData()

	/**
	 * Binary rendering defaults to JSON, writes booleans as words and leaves out arrays.
	 *
	 * @return void
	 */
	public function testBinaryRenderDefaultsAndBooleans(): void {
		$event = $this->attributes() + ['flag' => false, 'on' => true, 'count' => 3, 'nested' => ['x' => 1]];

		$rendered = (new CloudEventHttpBinding())->render($event, CloudEventHttpBinding::MODE_BINARY);

		$this->assertSame('application/json', $rendered['headers']['Content-Type']);
		$this->assertSame('false', $rendered['headers']['ce-flag']);
		$this->assertSame('true', $rendered['headers']['ce-on']);
		$this->assertSame('3', $rendered['headers']['ce-count']);
		$this->assertArrayNotHasKey('ce-nested', $rendered['headers']);
		$this->assertSame('', $rendered['body']);
	}//end testBinaryRenderDefaultsAndBooleans()

	/**
	 * String data is sent as-is; invalid base64 data becomes an empty body.
	 *
	 * @return void
	 */
	public function testBinaryBodyForStringAndBrokenBase64(): void {
		$binding = new CloudEventHttpBinding();

		$this->assertSame(
			'plain text',
			$binding->render($this->attributes() + ['data' => 'plain text'], CloudEventHttpBinding::MODE_BINARY)['body']
		);
		$this->assertSame(
			'',
			$binding->render($this->attributes() + ['data_base64' => '!!not base64!!'], CloudEventHttpBinding::MODE_BINARY)['body']
		);
	}//end testBinaryBodyForStringAndBrokenBase64()
}//end class
