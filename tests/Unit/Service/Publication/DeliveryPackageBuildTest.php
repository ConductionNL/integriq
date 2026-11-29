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
use PHPUnit\Framework\TestCase;

require_once __DIR__ . '/DeliveryPackageWorld.php';

/**
 * A delivery package builds only from sealed versions (REQ-WOOM-006).
 *
 * @covers \OCA\Integriq\Service\Publication\DeliveryPackageBuild
 * @covers \OCA\Integriq\Service\Publication\EngineObjectReader
 */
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

		$this->assertSame([], $this->build()->errors(package: ['versions' => ['v1', 'v2', 'v1']]));
		$this->assertSame([['decidiq', 'governing-document-versie'], ['decidiq', 'governing-document-versie']], $this->reads);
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

		$this->assertCount(1, $errors);
		$this->assertSame('version-not-sealed', $errors[0]['code']);
		$this->assertSame('v2', $errors[0]['version']);
		$this->assertStringContainsString('v2', $errors[0]['message']);
	}//end testAnUnsealedVersionIsNamed()

	/**
	 * A package without versions, or with a version that is missing or
	 * unreadable, does not build.
	 *
	 * @return void
	 */
	public function testMissingVersionsAreRefused(): void {
		$build = $this->build();

		$this->assertSame('no-versions', $build->errors(package: [])[0]['code']);
		$this->assertSame('no-versions', $build->errors(package: ['versions' => ['', '  ']])[0]['code']);

		$errors = $build->errors(package: ['versions' => ['gone', 'broken']]);
		$this->assertSame(['version-not-found', 'version-not-found'], array_column($errors, 'code'));
		$this->assertSame(['gone', 'broken'], array_column($errors, 'version'));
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

		$this->assertSame(['v2'], array_column($errors, 'version'));
		$this->assertSame(['rules', 'rule-version'], $this->reads[0]);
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

		$this->assertNull($reader->one(register: 'r', schema: 's', uuid: 'v1'));
	}//end testAnotherObjectIsNotTheVersion()
}//end class
