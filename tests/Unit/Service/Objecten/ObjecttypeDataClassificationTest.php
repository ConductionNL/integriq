<?php

/**
 * Unit tests for the declared data classification and plural name of an objecttype.
 *
 * @category Test
 * @package  OCA\Integriq\Tests\Unit\Service\Objecten
 *
 * @author    Conduction Development Team <info@conduction.nl>
 * @copyright 2026 Conduction B.V.
 * @license   EUPL-1.2 https://joinup.ec.europa.eu/collection/eupl/eupl-text-eupl-12
 *
 * SPDX-FileCopyrightText: 2026 Conduction B.V. <info@conduction.nl>
 * SPDX-License-Identifier: EUPL-1.2
 *
 * @link https://www.conduction.nl
 *
 * @spec openspec/changes/objecten-api-facade/specs/objecten-api-facade/spec.md#requirement-a-leaf-app-declares-the-objecttypes-it-publishes-req-oaf-006
 */

declare(strict_types=1);

namespace OCA\Integriq\Tests\Unit\Service\Objecten;

use OCA\Integriq\Service\Objecten\ObjecttypeEndpointHandler;
use OCA\Integriq\Service\Objecten\ObjecttypeRegistry;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

/**
 * Pins that an objecttype is served with the classification and plural name its declaration gives.
 */
#[CoversClass(ObjecttypeRegistry::class)]
#[CoversClass(ObjecttypeEndpointHandler::class)]
class ObjecttypeDataClassificationTest extends TestCase {

	/**
	 * A declaration with the given extra keys.
	 *
	 * @param array<string, mixed> $extra The extra keys.
	 *
	 * @return array<string, mixed>
	 */
	private function declaration(array $extra = []): array {
		return array_merge(['uuid' => 'aaa', 'name' => 'vergunning', 'register' => 'r', 'schema' => 's'], $extra);
	}//end declaration()

	/**
	 * The objecttype as the API shows it.
	 *
	 * @param array<string, mixed> $declaration The declaration.
	 *
	 * @return array<string, mixed>
	 */
	private function served(array $declaration): array {
		$registry = new ObjecttypeRegistry();
		$registry->load([$declaration]);

		$answer = (new ObjecttypeEndpointHandler(objecttypes: $registry))->show(uuid: 'aaa', baseUrl: 'https://x.nl/api/v2');
		$this->assertSame(200, $answer['status']);

		return $answer['body'];
	}//end served()

	/**
	 * A declaration naming no classification or plural is served as open, under its name.
	 *
	 * @return void
	 */
	public function testNoClassificationIsServedAsOpen(): void {
		$body = $this->served($this->declaration());

		$this->assertSame('open', $body['dataClassification']);
		$this->assertSame('vergunning', $body['namePlural']);
	}//end testNoClassificationIsServedAsOpen()

	/**
	 * Every classification the standard allows is served as declared, case and spaces aside.
	 *
	 * @return array<string, array{0: string, 1: string}>
	 */
	public static function classifications(): array {
		return [
			'open' => ['open', 'open'],
			'intern' => ['intern', 'intern'],
			'confidential' => ['confidential', 'confidential'],
			'strictly confidential, cased and padded' => [' Strictly_Confidential ', 'strictly_confidential'],
		];
	}//end classifications()

	/**
	 * A declared classification is served, never replaced by "open".
	 *
	 * @param string $declared The declared value.
	 * @param string $served   The value the API shows.
	 *
	 * @return void
	 */
	#[DataProvider('classifications')]
	public function testTheDeclaredClassificationIsServed(string $declared, string $served): void {
		$body = $this->served($this->declaration(['dataClassification' => $declared, 'namePlural' => ' vergunningen ']));

		$this->assertSame($served, $body['dataClassification']);
		$this->assertSame('vergunningen', $body['namePlural']);
	}//end testTheDeclaredClassificationIsServed()

	/**
	 * A classification outside the standard's list refuses the declaration instead of publishing it as open.
	 *
	 * @return void
	 */
	public function testAnUnknownClassificationIsRefused(): void {
		$registry = new ObjecttypeRegistry();
		$registry->load([$this->declaration(['dataClassification' => 'confidentail'])]);

		$this->assertSame([], $registry->all());
		$this->assertNull($registry->find(uuid: 'aaa'));
		$this->assertCount(1, $registry->refused());
		$this->assertStringContainsString('"confidentail"', $registry->refused()[0]['reason']);
		$this->assertStringContainsString('strictly_confidential', $registry->refused()[0]['reason']);
	}//end testAnUnknownClassificationIsRefused()

	/**
	 * A classification that is not a string, or a blank plural, falls back to the defaults.
	 *
	 * @return void
	 */
	public function testANonStringClassificationAndBlankPluralFallBack(): void {
		$body = $this->served($this->declaration(['dataClassification' => ['intern'], 'namePlural' => '  ']));

		$this->assertSame('open', $body['dataClassification']);
		$this->assertSame('vergunning', $body['namePlural']);
	}//end testANonStringClassificationAndBlankPluralFallBack()
}//end class
