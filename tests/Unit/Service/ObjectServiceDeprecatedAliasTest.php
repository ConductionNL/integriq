<?php

/**
 * The deprecated ObjectService alias and the canonical SourceMappingService name.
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

use OCA\Integriq\Service\ObjectService;
use OCA\Integriq\Service\SourceMappingService;
use OCP\App\IAppManager;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\TestCase;
use Psr\Container\ContainerInterface;

/**
 * An external app that still builds `ObjectService` gets a service that works and a deprecation
 * notice naming the new class, and `lib/` defines each of the two names exactly once.
 */
#[CoversClass(ObjectService::class)]
class ObjectServiceDeprecatedAliasTest extends TestCase {

	/**
	 * Building the alias raises one E_USER_DEPRECATED notice that names SourceMappingService, and
	 * the object is a working SourceMappingService.
	 *
	 * @return void
	 *
	 * @spec openspec/specs/openconnector-or-adoption/spec.md#scenario-deprecated-alias-triggers-e_user_deprecated
	 */
	public function testBuildingTheAliasFiresADeprecationNoticeNamingTheNewClass(): void {
		$notices = [];
		set_error_handler(
			static function (int $level, string $message) use (&$notices): bool {
				$notices[] = [$level, $message];

				return true;
			}
		);

		try {
			$service = new ObjectService(
				appManager: $this->createMock(IAppManager::class),
				container: $this->createMock(ContainerInterface::class)
			);
		} finally {
			restore_error_handler();
		}

		self::assertCount(1, $notices);
		self::assertSame(E_USER_DEPRECATED, $notices[0][0]);
		self::assertStringContainsString('SourceMappingService', $notices[0][1]);
		self::assertInstanceOf(SourceMappingService::class, $service);
	}//end testBuildingTheAliasFiresADeprecationNoticeNamingTheNewClass()

	/**
	 * Under `lib/` the only `class ObjectService` is the one-line-body alias, and the only
	 * `class SourceMappingService` is the real service the alias extends.
	 *
	 * @return void
	 *
	 * @spec openspec/specs/openconnector-or-adoption/spec.md#scenario-class-rename-is-the-canonical-name
	 */
	public function testTheRenamedClassIsTheCanonicalDefinitionAndTheAliasIsTheOnlyOldName(): void {
		$old = [];
		$new = [];
		$files = new \RecursiveIteratorIterator(
			new \RecursiveDirectoryIterator(__DIR__ . '/../../../lib', \FilesystemIterator::SKIP_DOTS)
		);
		foreach ($files as $file) {
			if ($file->getExtension() !== 'php') {
				continue;
			}

			$source = (string)file_get_contents($file->getPathname());
			if (preg_match('/^class ObjectService\b/m', $source) === 1) {
				$old[] = $file->getFilename().' '.(preg_match('/^class ObjectService extends SourceMappingService\b/m', $source) === 1 ? 'alias' : 'own');
			}

			if (preg_match('/^class SourceMappingService\b/m', $source) === 1) {
				$new[] = $file->getFilename();
			}
		}

		self::assertSame(['ObjectService.php alias'], $old, 'the old name survives only as the alias of the new class');
		self::assertSame(['SourceMappingService.php'], $new, 'the new name is defined once');
	}//end testTheRenamedClassIsTheCanonicalDefinitionAndTheAliasIsTheOnlyOldName()
}//end class
