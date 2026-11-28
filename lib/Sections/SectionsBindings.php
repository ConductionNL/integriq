<?php

/**
 * Integriq SectionsBindings.
 *
 * Registers the admin settings section.
 *
 * @category Sections
 * @package  OCA\Integriq\Sections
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

namespace OCA\Integriq\Sections;

use OCA\Integriq\Kernel\AppIdentity;
use OCA\Integriq\Kernel\PeerClassGuard;
use OCA\Integriq\Sections\IntegriqAdmin as IntegriqAdminSection;
use OCA\OpenRegister\AppHost\Settings\GenericSettingsSection;
use OCA\OpenRegister\AppHost\Settings\SectionAppearance;
use OCA\OpenRegister\AppHost\Settings\SettingsPlacement;
use OCP\AppFramework\Bootstrap\IRegistrationContext;
use Psr\Container\ContainerInterface;

/**
 * Registers the services the Sections component builds itself, so Application
 * does not name the classes behind them.
 *
 * @spec exclude container wiring only, the registrar has no behaviour of its own
 */
final class SectionsBindings {
	/**
	 * Register this component's services on the app's registration context.
	 *
	 * @param IRegistrationContext $context The app's registration context.
	 *
	 * @return void
	 *
	 * @spec exclude container wiring only, it registers this component's services and has no behaviour of its own
	 */
	public function register(IRegistrationContext $context): void {
		$this->registerAdminSection(context: $context);
	}//end register()

	/**
	 * Registers the admin settings section.
	 *
	 * @param IRegistrationContext $context The registration context.
	 *
	 * @return void
	 *
	 * @spec openspec/specs/apphost-adoption/spec.md
	 */
	private function registerAdminSection(IRegistrationContext $context): void {
		$context->registerService(
			IntegriqAdminSection::class,
			/**
			 * Build the leaf IntegriqAdmin settings section.
			 *
			 * Resolves integriq's own scoped IL10N and translates the
			 * section name BEFORE constructing the generic section, which has
			 * no l10n hook of its own (see class docblock).
			 *
			 * @param ContainerInterface $c App-scoped DI container.
			 *
			 * @return IntegriqAdminSection
			 *
			 * Without OpenRegister the parent class cannot load; the guard
			 * throws a QueryException so Nextcloud skips this section instead
			 * of answering 500 on every admin settings page.
			 *
			 * @psalm-suppress TooManyArguments see IntegriqAdminSettings above.
			 */
			static function (ContainerInterface $c) {
				(new PeerClassGuard())->requireLoadable(className: GenericSettingsSection::class, service: 'Integriq admin section');

				$name = $c->get(\OCP\IL10N::class)->t('Integriq');

				return new IntegriqAdminSection(
					placement: new SettingsPlacement(appId: AppIdentity::APP_ID, sectionId: 'integriq', priority: 97),
					appearance: new SectionAppearance(name: $name, iconFile: 'app-dark.svg'),
					urlGenerator: $c->get(\OCP\IURLGenerator::class)
				);
			}
		);
	}//end registerAdminSection()
}
