<?php

/**
 * A multipart call does not carry a configured Content-Type.
 *
 * @category Test
 * @package  OCA\Integriq\Tests\Unit\Service
 *
 * @author    Conduction Development Team <info@conduction.nl>
 * @copyright 2026 Conduction B.V.
 * @license   EUPL-1.2
 *
 * @spec openspec/changes/archive/2026-12-06-connectors-case-system-document-delivery/specs/case-system-document-delivery/spec.md#requirement-a-filinq-delivery-becomes-a-document-in-the-case-system-req-csd-002
 *
 * SPDX-FileCopyrightText: 2026 Conduction B.V. <info@conduction.nl>
 * SPDX-License-Identifier: EUPL-1.2
 */

declare(strict_types=1);

namespace OCA\Integriq\Tests\Unit\Service;

use OCA\Integriq\Service\CallService;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\TestCase;
use ReflectionClass;
use ReflectionMethod;

/**
 * Every shipped ZGW set source declares `Content-Type: application/json`; a
 * Documenten API bestandsdeel is multipart and needs Guzzle's own
 * Content-Type with the boundary, or Open Zaak answers 415.
 */
#[CoversClass(\OCA\Integriq\Service\CallService::class)]
class CallServiceMultipartContentTypeTest extends TestCase {

	/**
	 * Run the request-config normaliser on an unconstructed CallService: the
	 * header handling reads no dependency.
	 *
	 * @param array<string,mixed> $config The request configuration.
	 *
	 * @return array<string,mixed> The normalised configuration.
	 */
	private function normalised(array $config): array {
		$service = (new ReflectionClass(objectOrClass: CallService::class))->newInstanceWithoutConstructor();
		$method = new ReflectionMethod(CallService::class, 'normaliseRequestConfig');

		return $method->invoke($service, $config, ['location' => 'https://open-zaak.example.nl/documenten/api/v1'])['config'];
	}//end normalised()

	/**
	 * A multipart call loses the configured Content-Type, in any case, and keeps its other headers.
	 *
	 * @return void
	 */
	public function testAMultipartCallDropsTheConfiguredContentType(): void {
		foreach (['Content-Type', 'content-type', 'CONTENT-TYPE'] as $name) {
			$config = $this->normalised(
				config: [
					'headers' => [$name => 'application/json', 'Accept' => 'application/json', 'Authorization' => 'Bearer x'],
					'multipart' => [['name' => 'inhoud', 'contents' => 'PDF', 'filename' => 'besluit.pdf']],
				]
			);

			$this->assertSame(expected: ['Accept', 'Authorization'], actual: array_keys($config['headers']), message: $name);
			$this->assertSame(expected: 'besluit.pdf', actual: $config['multipart'][0]['filename']);
		}
	}//end testAMultipartCallDropsTheConfiguredContentType()

	/**
	 * A file whose text looks like a template goes out as it is: part contents
	 * are never rendered (an unconstructed service has no Twig, so rendering
	 * them would throw here).
	 *
	 * @return void
	 */
	public function testPartContentsAreNeverRendered(): void {
		$text = "Besluit {{ source.secret }} {% for x in y %}{{ x }}{% endfor %}";
		$config = $this->normalised(
			config: ['multipart' => [['name' => 'inhoud', 'contents' => $text, 'filename' => 'besluit.txt'], ['name' => 'lock', 'contents' => 'l1']]]
		);

		$this->assertSame(expected: $text, actual: $config['multipart'][0]['contents']);
		$this->assertSame(expected: 'l1', actual: $config['multipart'][1]['contents']);
	}//end testPartContentsAreNeverRendered()

	/**
	 * Any other call keeps the Content-Type it was configured with.
	 *
	 * @return void
	 */
	public function testAJsonCallKeepsItsContentType(): void {
		$config = $this->normalised(
			config: ['headers' => ['Content-Type' => 'application/json'], 'json' => ['titel' => 'Besluit']]
		);

		$this->assertSame(expected: 'application/json', actual: $config['headers']['Content-Type']);
	}//end testAJsonCallKeepsItsContentType()
}//end class
