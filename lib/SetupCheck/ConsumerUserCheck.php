<?php

/**
 * Integriq setup check: API consumers without a usable user.
 *
 * A credentialed call acts as its consumer's Nextcloud user (OpenRegister's
 * AuthorizationService binds it). A consumer without one reads OpenRegister
 * as nobody, and reads nothing once OpenRegister lets only signed-in callers
 * read a schema without its own rule (openregister rbac-default-authenticated).
 *
 * @category SetupCheck
 * @package  OCA\Integriq\SetupCheck
 *
 * @author    Conduction Development Team <info@conduction.nl>
 * @copyright 2026 Conduction B.V.
 * @license   EUPL-1.2 https://joinup.ec.europa.eu/collection/eupl/eupl-text-eupl-12
 *
 * SPDX-FileCopyrightText: 2026 Conduction B.V. <info@conduction.nl>
 * SPDX-License-Identifier: EUPL-1.2
 *
 * @link https://conduction.nl
 *
 * @spec openspec/specs/authorization-jwt/spec.md#requirement-a-consumer-without-a-usable-user-is-named-to-the-administrator-req-009
 */

declare(strict_types=1);

namespace OCA\Integriq\SetupCheck;

use OCP\IL10N;
use OCP\IUserManager;
use OCP\SetupCheck\ISetupCheck;
use OCP\SetupCheck\SetupResult;
use Psr\Container\ContainerInterface;
use Throwable;

/**
 * Warns while an integriq consumer has no user, an unknown user or a disabled user.
 *
 * @spec openspec/specs/authorization-jwt/spec.md#requirement-a-consumer-without-a-usable-user-is-named-to-the-administrator-req-009
 */
class ConsumerUserCheck implements ISetupCheck {

	public const OBJECT_SERVICE = 'OCA\OpenRegister\Service\ObjectService';

	/**
	 * Constructor.
	 *
	 * @param ContainerInterface $container   Finds OpenRegister's ObjectService.
	 * @param IUserManager       $userManager Finds each consumer's user.
	 * @param IL10N              $l10n        The localisation service.
	 */
	public function __construct(
		private readonly ContainerInterface $container,
		private readonly IUserManager $userManager,
		private readonly IL10N $l10n,
	) {
	}//end __construct()

	/**
	 * The category in the administration overview.
	 *
	 * @return string The category.
	 *
	 * @spec openspec/specs/authorization-jwt/spec.md#requirement-a-consumer-without-a-usable-user-is-named-to-the-administrator-req-009
	 */
	public function getCategory(): string {
		return 'security';
	}//end getCategory()

	/**
	 * The name in the administration overview.
	 *
	 * @return string The name.
	 *
	 * @spec openspec/specs/authorization-jwt/spec.md#requirement-a-consumer-without-a-usable-user-is-named-to-the-administrator-req-009
	 */
	public function getName(): string {
		return $this->l10n->t('Integriq: API consumers');
	}//end getName()

	/**
	 * Run the check.
	 *
	 * @return SetupResult The result.
	 *
	 * @SuppressWarnings(PHPMD.StaticAccess) SetupResult's named constructors are the only way Nextcloud offers to build one.
	 *
	 * @spec openspec/specs/authorization-jwt/spec.md#requirement-a-consumer-without-a-usable-user-is-named-to-the-administrator-req-009
	 */
	public function run(): SetupResult {
		try {
			$result = $this->container->get(self::OBJECT_SERVICE)->findAll(
				config: ['filters' => ['register' => 'integriq', 'schema' => 'consumer']],
				_rbac: false,
				// Unscoped: a setup check runs as the system and lists every consumer.
				_multitenancy: false
			);
		} catch (Throwable) {
			return SetupResult::warning($this->l10n->t('The Integriq API consumers could not be read.'));
		}

		$without = [];
		foreach ((array)($result['results'] ?? $result) as $consumer) {
			if (is_object($consumer) === false || method_exists($consumer, 'getObject') === false) {
				continue;
			}

			$data = (array)$consumer->getObject();
			if ($this->hasUsableUser(userId: $data['userId'] ?? null) === false) {
				$without[] = (string)($data['name'] ?? $consumer->getUuid());
			}
		}

		if ($without === []) {
			return SetupResult::success($this->l10n->t('Every Integriq API consumer acts as a Nextcloud user.'));
		}

		return SetupResult::warning(
			$this->l10n->t(
				// phpcs:ignore Generic.Files.LineLength.MaxExceeded
				'These API consumers have no usable Nextcloud user: %s. Link an enabled user to each, or their calls read nothing once OpenRegister requires a signed-in caller.',
				[implode(', ', $without)]
			)
		);
	}//end run()

	/**
	 * Whether the user id names an existing, enabled user.
	 *
	 * @param mixed $userId The consumer's user id.
	 *
	 * @return bool True when the consumer can act as that user.
	 */
	private function hasUsableUser(mixed $userId): bool {
		if (is_string($userId) === false || $userId === '') {
			return false;
		}

		$user = $this->userManager->get($userId);
		return $user !== null && $user->isEnabled() === true;
	}//end hasUsableUser()
}//end class
