<?php

/**
 * Integriq setup check: public endpoints on a schema without a read rule.
 *
 * An endpoint published with isPublic serves its target schema to callers
 * without a credential. When neither the schema nor its register names a read
 * rule, those callers read under OpenRegister's default, and read nothing once
 * OpenRegister lets only signed-in callers read a schema without its own rule
 * (openregister rbac-default-authenticated).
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
 * @spec openspec/specs/authorization-jwt/spec.md#requirement-a-public-endpoint-on-a-schema-without-a-read-rule-is-named-to-the-administrator-req-011
 */

declare(strict_types=1);

namespace OCA\Integriq\SetupCheck;

use OCP\IL10N;
use OCP\SetupCheck\ISetupCheck;
use OCP\SetupCheck\SetupResult;
use Psr\Container\ContainerInterface;
use Throwable;

/**
 * Warns while a public endpoint serves a schema whose read rests on OpenRegister's default.
 *
 * @spec openspec/specs/authorization-jwt/spec.md#requirement-a-public-endpoint-on-a-schema-without-a-read-rule-is-named-to-the-administrator-req-011
 */
class PublicEndpointSchemaCheck implements ISetupCheck {

	public const OBJECT_SERVICE = 'OCA\OpenRegister\Service\ObjectService';

	public const SCHEMA_MAPPER = 'OCA\OpenRegister\Db\SchemaMapper';

	public const REGISTER_MAPPER = 'OCA\OpenRegister\Db\RegisterMapper';

	/**
	 * Constructor.
	 *
	 * @param ContainerInterface $container Finds OpenRegister's ObjectService and mappers.
	 * @param IL10N              $l10n      The localisation service.
	 */
	public function __construct(
		private readonly ContainerInterface $container,
		private readonly IL10N $l10n,
	) {
	}//end __construct()

	/**
	 * The category in the administration overview.
	 *
	 * @return string The category.
	 *
	 * @spec openspec/specs/authorization-jwt/spec.md#requirement-a-public-endpoint-on-a-schema-without-a-read-rule-is-named-to-the-administrator-req-011
	 */
	public function getCategory(): string {
		return 'security';
	}//end getCategory()

	/**
	 * The name in the administration overview.
	 *
	 * @return string The name.
	 *
	 * @spec openspec/specs/authorization-jwt/spec.md#requirement-a-public-endpoint-on-a-schema-without-a-read-rule-is-named-to-the-administrator-req-011
	 */
	public function getName(): string {
		return $this->l10n->t('Integriq: public endpoints');
	}//end getName()

	/**
	 * Run the check.
	 *
	 * @return SetupResult The result.
	 *
	 * @SuppressWarnings(PHPMD.StaticAccess) SetupResult's named constructors are the only way Nextcloud offers to build one.
	 *
	 * @spec openspec/specs/authorization-jwt/spec.md#requirement-a-public-endpoint-on-a-schema-without-a-read-rule-is-named-to-the-administrator-req-011
	 */
	public function run(): SetupResult {
		try {
			$result = $this->container->get(self::OBJECT_SERVICE)->findAll(
				config: ['filters' => ['register' => 'integriq', 'schema' => 'endpoint']],
				_rbac: false,
				// Unscoped: a setup check runs as the system and lists every endpoint.
				_multitenancy: false
			);
		} catch (Throwable) {
			return SetupResult::warning($this->l10n->t('The Integriq endpoints could not be read.'));
		}

		$named = [];
		foreach ((array)($result['results'] ?? $result) as $endpoint) {
			if (is_object($endpoint) === false || method_exists($endpoint, 'getObject') === false) {
				continue;
			}

			$data = (array)$endpoint->getObject();
			if (($data['isPublic'] ?? false) === true && ($data['targetType'] ?? '') === 'register/schema'
				&& $this->targetHasReadRule(targetId: (string)($data['targetId'] ?? '')) === false
			) {
				$named[] = (string)($data['name'] ?? $data['endpoint'] ?? $endpoint->getUuid());
			}
		}

		if ($named === []) {
			return SetupResult::success($this->l10n->t('Every public Integriq endpoint serves a schema with its own read rule.'));
		}

		return SetupResult::warning(
			$this->l10n->t(
				// phpcs:ignore Generic.Files.LineLength.MaxExceeded
				'These public endpoints serve a schema without a read rule of its own: %s. Give the schema or its register a read rule for the group public, or callers without a credential read nothing once OpenRegister requires a signed-in caller.',
				[implode(', ', $named)]
			)
		);
	}//end run()

	/**
	 * Whether the target schema, or else its register, names a read rule.
	 *
	 * A target that cannot be resolved counts as having a rule: the endpoint
	 * answers 404 already, and the flip changes nothing for it.
	 *
	 * @param string $targetId The endpoint's "<register id>/<schema id>".
	 *
	 * @return bool True when a read rule decides, not OpenRegister's default.
	 */
	private function targetHasReadRule(string $targetId): bool {
		$parts = explode('/', $targetId);
		if (count($parts) !== 2) {
			return true;
		}

		try {
			$schema   = $this->container->get(self::SCHEMA_MAPPER)->find(id: $parts[1], _extend: [], _rbac: false, _multitenancy: false);
			$register = $this->container->get(self::REGISTER_MAPPER)->find(id: $parts[0], _rbac: false, _multitenancy: false);
		} catch (Throwable) {
			return true;
		}

		foreach ([$schema->getAuthorization(), $register->getAuthorization()] as $authorization) {
			if (is_array($authorization) === true && $authorization !== []) {
				return array_key_exists('read', $authorization);
			}
		}

		return false;
	}//end targetHasReadRule()
}//end class
