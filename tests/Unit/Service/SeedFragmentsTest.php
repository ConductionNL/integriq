<?php

/**
 * SeedFragments: reading register.d fragments.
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
 */

declare(strict_types=1);

namespace OCA\Integriq\Tests\Unit\Service;

use OCA\Integriq\Service\SeedFragments;
use OCA\Integriq\Tests\Support\FunctionShadow;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\TestCase;

/**
 * Missing directories, malformed fragments and source lookup.
 */
#[CoversClass(SeedFragments::class)]
final class SeedFragmentsTest extends TestCase {

	/**
	 * A directory that does not exist has no fragments; an existing one lists its JSON files.
	 *
	 * @return void
	 */
	public function testFiles(): void {
		$this->assertSame([], (new SeedFragments(directory: __DIR__ . '/does-not-exist'))->files());

		$files = (new SeedFragments(directory: dirname(__DIR__, 3) . '/lib/Settings/register.d'))->files();
		$this->assertNotEmpty($files);
		foreach ($files as $file) {
			$this->assertStringEndsWith('.json', $file);
		}
	}//end testFiles()

	/**
	 * Broken JSON and a JSON scalar decode to null; an object decodes.
	 *
	 * @return void
	 */
	public function testDecode(): void {
		$fragments = new SeedFragments(directory: '/nowhere');

		$this->assertNull($fragments->decode(raw: '{broken'));
		$this->assertNull($fragments->decode(raw: '"text"'));
		$this->assertSame(['a' => 1], $fragments->decode(raw: '{"a":1}'));
	}//end testDecode()

	/**
	 * Objects that are not a list are none; a source payload drops `@self` and carries the slug.
	 *
	 * @return void
	 */
	public function testObjectsAndSourcePayload(): void {
		$fragments = new SeedFragments(directory: '/nowhere');

		$this->assertSame([], $fragments->objects(data: ['components' => ['objects' => 'x']]));

		$objects = $fragments->objects(
			data: [
				'components' => [
					'objects' => [
						['@self' => ['schema' => 'mapping', 'slug' => 'kvk'], 'name' => 'm'],
						['@self' => ['schema' => 'source', 'slug' => 'kvk'], 'name' => 'KvK'],
					],
				],
			]
		);
		$this->assertSame(['name' => 'KvK', 'slug' => 'kvk'], $fragments->sourcePayload(objects: $objects, slug: 'kvk'));
		$this->assertNull($fragments->sourcePayload(objects: $objects, slug: 'brp'));
	}//end testObjectsAndSourcePayload()

	protected function tearDown(): void {
		FunctionShadow::reset();
		parent::tearDown();
	}//end tearDown()

	/**
	 * A directory glob() cannot list yields no fragments.
	 *
	 * @return void
	 */
	public function testAnUnlistableDirectoryYieldsNoFragments(): void {
		$directory = dirname(__DIR__, 3) . '/lib/Settings/register.d';
		$this->assertNotSame([], (new SeedFragments(directory: $directory))->files());
		FunctionShadow::override('glob', static fn (): bool => false);

		$this->assertSame([], (new SeedFragments(directory: $directory))->files());
	}//end testAnUnlistableDirectoryYieldsNoFragments()
}//end class
