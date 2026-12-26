<?php

/**
 * Integriq PropertySourceBindings.
 *
 * Registers the services of the PropertySource component.
 *
 * @category PropertySource
 * @package  OCA\Integriq\PropertySource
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

namespace OCA\Integriq\PropertySource;

use OCA\Integriq\PropertySource\Provider\BagPropertySource;
use OCA\Integriq\PropertySource\Provider\BrpPropertySource;
use OCA\Integriq\PropertySource\Provider\BrkPropertySource;
use OCA\Integriq\PropertySource\Provider\KvkPropertySource;
use OCA\Integriq\PropertySource\Provider\WozPropertySource;
use OCP\AppFramework\Bootstrap\IRegistrationContext;

/**
 * Registers the services the PropertySource component builds itself, so Application
 * does not name the classes behind them.
 *
 * @spec exclude container wiring only, the registrar has no behaviour of its own
 */
final class PropertySourceBindings {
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
		$context->registerServiceAlias(ListResyncServiceInterface::class, ListResyncService::class);
		$context->registerServiceAlias(PropertySourceResolverInterface::class, PropertySourceResolver::class);
		$context->registerServiceAlias(PropertySourceRegistryInterface::class, PropertySourceRegistry::class);
		$this->registerPropertySourceRegistry(context: $context);
	}//end register()

	/**
	 * Registers the property-source registry.
	 *
	 * @param IRegistrationContext $context The registration context.
	 *
	 * @return void
	 */
	private function registerPropertySourceRegistry(IRegistrationContext $context): void {
		// The property-source registry: one keyed list of the registry
		// bindings a schema property can name through
		// `x-openregister-property-source`. Registered explicitly rather than
		// autowired so the order, and therefore the first-wins collision
		// policy, is readable in one place.
		$context->registerService(
			PropertySourceRegistry::class,
			static function ($c): PropertySourceRegistry {
				return new PropertySourceRegistry(
					providers: self::providers(container: $c),
					logger: $c->get('Psr\Log\LoggerInterface')
				);
			}
		);
	}//end registerPropertySourceRegistry()

	/**
	 * The bindings, in the order the registry tries them.
	 *
	 * @param \Psr\Container\ContainerInterface $container The service container.
	 *
	 * @return array<int, PropertySourceProviderInterface> The providers.
	 */
	private static function providers($container): array {
		return array_map(
			static fn (string $class) => $container->get($class),
			[
				BagPropertySource::class,
				BrpPropertySource::class,
				KvkPropertySource::class,
				BrkPropertySource::class,
				WozPropertySource::class,
			]
		);
	}//end providers()
}
