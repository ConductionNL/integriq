<?php

/**
 * Tests for RegistrationConfig.
 *
 * @category Tests
 * @package  OCA\Integriq\Tests\Unit\Service\AppRegistration
 *
 * @author    Conduction Development Team <info@conduction.nl>
 * @copyright 2026 Conduction B.V.
 * @license   EUPL-1.2 https://joinup.ec.europa.eu/collection/eupl/eupl-text-eupl-12
 *
 * @version GIT: <git_id>
 *
 * @link https://www.Integriq.nl
 *
 * SPDX-FileCopyrightText: 2026 Conduction B.V. <info@conduction.nl>
 * SPDX-License-Identifier: EUPL-1.2
 */

declare(strict_types=1);

namespace OCA\Integriq\Tests\Unit\Service\AppRegistration;

use InvalidArgumentException;
use OCA\Integriq\Service\AppRegistration\RegistrationConfig;
use OCA\OpenRegister\Db\ObjectEntity;
use PHPUnit\Framework\TestCase;

/**
 * Reads `configuration.registration` of a source: sections, lists, texts and dotted paths.
 *
 * @spec openspec/changes/provider-app-registration/specs/provider-app-registration/spec.md#requirement-a-provider-app-is-registered-from-configuration-req-par-001
 */
class RegistrationConfigTest extends TestCase {
	/**
	 * A source with the given registration block.
	 *
	 * @param mixed $registration The registration block.
	 *
	 * @return ObjectEntity
	 */
	private static function source(mixed $registration): ObjectEntity {
		$source = new ObjectEntity();
		$source->setObject(['configuration' => ['registration' => $registration]]);
		return $source;
	}//end source()

	/**
	 * A source without a manifest template declares no registration.
	 *
	 * @return void
	 */
	public function testRefusesSourceWithoutManifestTemplate(): void {
		$this->expectException(exception: InvalidArgumentException::class);
		new RegistrationConfig(source: self::source(registration: ['manifestTemplate' => 'not-an-object']));
	}//end testRefusesSourceWithoutManifestTemplate()

	/**
	 * Sections, lists and texts fall back when absent or of the wrong shape.
	 *
	 * @return void
	 */
	public function testSectionsListsAndTexts(): void {
		$config = new RegistrationConfig(
			source: self::source(
				registration: [
					'manifestTemplate' => ['name' => 'x'],
					'callbacks' => ['redirect' => '/cb'],
					'scalarSection' => 'oops',
					'scopes' => ['read', 7],
					'single' => 'admin',
					'title' => 12,
					'nested' => ['a' => 'b'],
				]
			)
		);

		self::assertSame(expected: ['redirect' => '/cb'], actual: $config->section(name: 'callbacks'));
		self::assertSame(expected: [], actual: $config->section(name: 'scalarSection'));
		self::assertSame(expected: [], actual: $config->section(name: 'absent'));
		self::assertSame(expected: ['read', '7'], actual: $config->list(name: 'scopes'));
		self::assertSame(expected: ['admin'], actual: $config->list(name: 'single'));
		self::assertSame(expected: [], actual: $config->list(name: 'absent'));
		self::assertSame(expected: '12', actual: $config->text(name: 'title', default: 'App'));
		self::assertSame(expected: 'App', actual: $config->text(name: 'nested', default: 'App'));
		self::assertSame(expected: 'App', actual: $config->text(name: 'absent', default: 'App'));
	}//end testSectionsListsAndTexts()

	/**
	 * A dotted path reads nested values and answers null at the first missing step.
	 *
	 * @return void
	 */
	public function testValueAt(): void {
		$config = new RegistrationConfig(source: self::source(registration: ['manifestTemplate' => []]));
		$data   = ['app' => ['id' => 'abc', 'owner' => null]];
		self::assertSame(expected: 'abc', actual: $config->valueAt(data: $data, path: 'app.id'));
		self::assertNull(actual: $config->valueAt(data: $data, path: 'app.owner'));
		self::assertNull(actual: $config->valueAt(data: $data, path: 'app.missing'));
		self::assertNull(actual: $config->valueAt(data: $data, path: 'app.id.deeper'));
		self::assertSame(expected: $data['app'], actual: $config->valueAt(data: $data, path: 'app'));
	}//end testValueAt()
}//end class
