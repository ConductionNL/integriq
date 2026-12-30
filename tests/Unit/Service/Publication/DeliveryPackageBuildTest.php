<?php

/**
 * SPDX-FileCopyrightText: 2026 Conduction B.V. <info@conduction.nl>
 * SPDX-License-Identifier: EUPL-1.2
 */

declare(strict_types=1);

namespace OCA\Integriq\Tests\Unit\Service\Publication;

use OCA\Integriq\Service\Publication\EngineObjectReader;
use OCA\OpenRegister\Db\ObjectEntity;
use OCA\OpenRegister\Service\ObjectService as ORObjectService;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\TestCase;

require_once __DIR__ . '/DeliveryPackageWorld.php';

/**
 * A delivery package builds only from sealed versions (REQ-WOOM-006).
 */
#[CoversClass(\OCA\Integriq\Service\Publication\DeliveryPackageBuild::class)]
#[CoversClass(\OCA\Integriq\Service\Publication\EngineObjectReader::class)]
class DeliveryPackageBuildTest extends TestCase {
	use DeliveryPackageWorld;


	/**
	 * GIVEN sealed versions WHEN the package is built THEN it has no errors,
	 * and the versions are read from the default register and schema.
	 *
	 * @return void
	 */
	public function testSealedVersionsBuild(): void {
		$this->hold(versions: ['v1' => ['status' => 'in-effect'], 'v2' => ['status' => 'replaced']]);

		$this->assertSame(expected: [], actual: $this->build()->errors(package: ['versions' => ['v1', 'v2', 'v1']]));
		$this->assertSame(expected: [['decidiq', 'governing-document-versie'], ['decidiq', 'governing-document-versie']], actual: $this->reads);
	}//end testSealedVersionsBuild()

	/**
	 * GIVEN a package that references an unsealed version WHEN it is built
	 * THEN the build is refused with a validation error that names the version.
	 *
	 * @return void
	 */
	public function testAnUnsealedVersionIsNamed(): void {
		$this->hold(versions: ['v1' => ['status' => 'in-effect'], 'v2' => ['status' => 'draft']]);

		$errors = $this->build()->errors(package: ['versions' => ['v1', 'v2']]);

		$this->assertCount(expectedCount: 1, haystack: $errors);
		$this->assertSame(expected: 'version-not-sealed', actual: $errors[0]['code']);
		$this->assertSame(expected: 'v2', actual: $errors[0]['version']);
		$this->assertStringContainsString(needle: 'v2', haystack: $errors[0]['message']);
	}//end testAnUnsealedVersionIsNamed()

	/**
	 * A package without versions, or with a version that is missing or
	 * unreadable, does not build.
	 *
	 * @return void
	 */
	public function testMissingVersionsAreRefused(): void {
		$build = $this->build();

		$this->assertSame(expected: 'no-versions', actual: $build->errors(package: [])[0]['code']);
		$this->assertSame(expected: 'no-versions', actual: $build->errors(package: ['versions' => ['', '  ']])[0]['code']);

		$errors = $build->errors(package: ['versions' => ['gone', 'broken']]);
		$this->assertSame(expected: ['version-not-found', 'version-not-found'], actual: array_column($errors, 'code'));
		$this->assertSame(expected: ['gone', 'broken'], actual: array_column($errors, 'version'));
	}//end testMissingVersionsAreRefused()

	/**
	 * Where the versions live and which states are sealed is package data.
	 *
	 * @return void
	 */
	public function testThePackageSaysWhereVersionsLive(): void {
		$this->hold(versions: ['v1' => ['phase' => 'final'], 'v2' => ['phase' => 'in-effect']]);

		$errors = $this->build()->errors(
			package: [
				'versions' => ['v1', 'v2'],
				'versionRegister' => 'rules',
				'versionSchema' => 'rule-version',
				'versionStatusField' => 'phase',
				'sealedStates' => ['final'],
			]
		);

		$this->assertSame(expected: ['v2'], actual: array_column($errors, 'version'));
		$this->assertSame(expected: ['rules', 'rule-version'], actual: $this->reads[0]);
	}//end testThePackageSaysWhereVersionsLive()

	/**
	 * A find that answers another object than the one asked is not the version.
	 *
	 * @return void
	 */
	public function testAnotherObjectIsNotTheVersion(): void {
		$objectService = $this->getMockBuilder(className: ORObjectService::class)->disableOriginalConstructor()->getMock();
		$objectService->method('find')->willReturn(new ObjectEntity());

		$reader = new EngineObjectReader(objectService: $objectService);

		$this->assertNull(actual: $reader->one(register: 'r', schema: 's', uuid: 'v1'));
	}//end testAnotherObjectIsNotTheVersion()
}//end class
