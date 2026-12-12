<?php

/**
 * Integriq Admin Section — AppHost adapter tests.
 *
 * @category Test
 * @package  OCA\Integriq\Tests\Unit\Sections
 *
 * @author    Conduction Development Team <info@conduction.nl>
 * @copyright 2026 Conduction B.V.
 * @license   EUPL-1.2 https://joinup.ec.europa.eu/collection/eupl/eupl-text-eupl-12
 *
 * SPDX-License-Identifier: EUPL-1.2
 * SPDX-FileCopyrightText: 2026 Conduction B.V. <info@conduction.nl>
 *
 * @link https://www.Integriq.nl
 *
 * @spec openspec/changes/archive/2026-07-15-adopt-apphost/specs/apphost-adoption/spec.md
 */

declare(strict_types=1);

namespace OCA\Integriq\Tests\Unit\Sections;

use OCA\Integriq\Sections\IntegriqAdmin;
use OCA\OpenRegister\AppHost\Settings\SectionAppearance;
use OCA\OpenRegister\AppHost\Settings\SettingsPlacement;
use OCP\IURLGenerator;
use PHPUnit\Framework\TestCase;

/**
 * Pins the pre-adoption metadata (id, name, icon, priority) of the
 * AppHost-adopted admin section.
 */
class IntegriqAdminTest extends TestCase {
	/**
	 * Build a section instance with mocked collaborators.
	 *
	 * @param string $name Section display name, as the leaf factory
	 *                     translates it before construction.
	 *
	 * @return IntegriqAdmin
	 */
	private function makeSection(string $name = 'Integriq'): IntegriqAdmin {
		$urlGenerator = $this->createMock(IURLGenerator::class);
		$urlGenerator->method('imagePath')->with('integriq', 'app-dark.svg')->willReturn('/img/app-dark.svg');

		return new IntegriqAdmin(
			placement: new SettingsPlacement(appId: 'integriq', sectionId: 'integriq', priority: 97),
			appearance: new SectionAppearance(name: $name, iconFile: 'app-dark.svg'),
			urlGenerator: $urlGenerator
		);
	}//end makeSection()

	/**
	 * The section id must stay `integriq`, matching the registered value.
	 *
	 * @return void
	 */
	public function testSectionIdUnchanged(): void {
		$this->assertSame('integriq', $this->makeSection()->getID());
	}//end testSectionIdUnchanged()

	/**
	 * The priority must stay `97`, matching the pre-adoption value.
	 *
	 * @return void
	 */
	public function testPriorityUnchanged(): void {
		$this->assertSame(97, $this->makeSection()->getPriority());
	}//end testPriorityUnchanged()

	/**
	 * The display name is whatever the leaf factory passes in — this is how
	 * translation is preserved even though the generic base class has no
	 * l10n hook of its own (the factory calls `IL10N::t()` before
	 * constructing the section; see Application::registerAppHostAdminSettings()).
	 *
	 * @return void
	 */
	public function testNameIsPassedThroughUntranslatedByTheGenericItself(): void {
		$this->assertSame('Integriq (translated)', $this->makeSection(name: 'Integriq (translated)')->getName());
	}//end testNameIsPassedThroughUntranslatedByTheGenericItself()

	/**
	 * The icon path resolves via the app's own image path (pre-adoption icon
	 * file `app-dark.svg` unchanged).
	 *
	 * @return void
	 */
	public function testIconResolvesViaAppImagePath(): void {
		$this->assertSame('/img/app-dark.svg', $this->makeSection()->getIcon());
	}//end testIconResolvesViaAppImagePath()
}//end class
