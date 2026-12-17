<?php

/**
 * SPDX-FileCopyrightText: 2026 Conduction B.V.
 * SPDX-License-Identifier: EUPL-1.2
 *
 * The SCIM discovery documents: what this server supports, which resource
 * types it serves and which attributes they carry (RFC 7644 §4, #2116).
 *
 * @category  Directory
 * @package   OCA\Integriq\Directory
 * @author    Conduction Development Team <dev@conduction.nl>
 * @copyright 2026 Conduction B.V.
 * @license   EUPL-1.2 https://joinup.ec.europa.eu/collection/eupl/eupl-text-eupl-12
 * @link      https://conduction.nl
 */

declare(strict_types=1);

namespace OCA\Integriq\Directory;

/**
 * Static SCIM discovery documents. They describe exactly what ScimController
 * and ScimProvisioningService do, so a change there changes them here too.
 *
 * @spec openspec/changes/archive/2026-10-07-directory-and-group-sync/specs/directory-sync/spec.md#requirement-scim-provisioning-creates-changes-and-deactivates-accounts-req-ds-003
 */
final class ScimDiscovery {

	/**
	 * The most resources one list answer carries (ScimProvisioningService's page ceiling).
	 *
	 * @var integer
	 */
	public const MAX_RESULTS = 200;

	/**
	 * The ServiceProviderConfig schema.
	 *
	 * @var string
	 */
	private const CONFIG_SCHEMA = 'urn:ietf:params:scim:schemas:core:2.0:ServiceProviderConfig';

	/**
	 * The ResourceType schema.
	 *
	 * @var string
	 */
	private const RESOURCE_TYPE_SCHEMA = 'urn:ietf:params:scim:schemas:core:2.0:ResourceType';

	/**
	 * The Schema schema.
	 *
	 * @var string
	 */
	private const SCHEMA_SCHEMA = 'urn:ietf:params:scim:schemas:core:2.0:Schema';

	/**
	 * What this server supports.
	 *
	 * PATCH is served; bulk, sort, ETags and password change are not. Filtering
	 * is the exact `userName eq` / `displayName eq` match only.
	 *
	 * @param integer $maxResults The page ceiling.
	 *
	 * @return array<string,mixed> The ServiceProviderConfig.
	 *
	 * @spec openspec/changes/archive/2026-10-07-directory-and-group-sync/specs/directory-sync/spec.md#requirement-scim-provisioning-creates-changes-and-deactivates-accounts-req-ds-003
	 */
	public function serviceProviderConfig(int $maxResults): array {
		return [
			'schemas' => [self::CONFIG_SCHEMA],
			'patch' => ['supported' => true],
			'bulk' => ['supported' => false, 'maxOperations' => 0, 'maxPayloadSize' => 0],
			'filter' => ['supported' => true, 'maxResults' => $maxResults],
			'changePassword' => ['supported' => false],
			'sort' => ['supported' => false],
			'etag' => ['supported' => false],
			'authenticationSchemes' => [
				[
					'type' => 'oauthbearertoken',
					'name' => 'Bearer key',
					'description' => 'A consumer key with the scim scope, sent as a bearer token.',
					'primary' => true,
				],
			],
			'meta' => ['resourceType' => 'ServiceProviderConfig'],
		];

	}//end serviceProviderConfig()

	/**
	 * The resource types this server serves.
	 *
	 * @return array<int,array<string,mixed>> The ResourceTypes.
	 *
	 * @spec openspec/changes/archive/2026-10-07-directory-and-group-sync/specs/directory-sync/spec.md#requirement-scim-provisioning-creates-changes-and-deactivates-accounts-req-ds-003
	 */
	public function resourceTypes(): array {
		return [
			[
				'schemas' => [self::RESOURCE_TYPE_SCHEMA],
				'id' => 'User',
				'name' => 'User',
				'endpoint' => '/Users',
				'schema' => ScimProvisioningService::USER_SCHEMA,
				'meta' => ['resourceType' => 'ResourceType'],
			],
			[
				'schemas' => [self::RESOURCE_TYPE_SCHEMA],
				'id' => 'Group',
				'name' => 'Group',
				'endpoint' => '/Groups',
				'schema' => ScimProvisioningService::GROUP_SCHEMA,
				'meta' => ['resourceType' => 'ResourceType'],
			],
		];

	}//end resourceTypes()

	/**
	 * The attributes the User and Group resources carry.
	 *
	 * @return array<int,array<string,mixed>> The Schemas.
	 *
	 * @spec openspec/changes/archive/2026-10-07-directory-and-group-sync/specs/directory-sync/spec.md#requirement-scim-provisioning-creates-changes-and-deactivates-accounts-req-ds-003
	 */
	public function schemas(): array {
		return [
			[
				'schemas' => [self::SCHEMA_SCHEMA],
				'id' => ScimProvisioningService::USER_SCHEMA,
				'name' => 'User',
				'attributes' => [
					self::required(definition: self::attribute(name: 'userName', uniqueness: 'server')),
					self::attribute(name: 'displayName'),
					self::attribute(name: 'active', type: 'boolean'),
					self::multiValued(
						name: 'emails',
						subAttributes: [self::attribute(name: 'value'), self::attribute(name: 'primary', type: 'boolean')]
					),
					self::multiValued(
						name: 'groups',
						mutability: 'readOnly',
						subAttributes: [self::attribute(name: 'value', mutability: 'readOnly'), self::attribute(name: 'display', mutability: 'readOnly')]
					),
				],
				'meta' => ['resourceType' => 'Schema'],
			],
			[
				'schemas' => [self::SCHEMA_SCHEMA],
				'id' => ScimProvisioningService::GROUP_SCHEMA,
				'name' => 'Group',
				'attributes' => [
					self::required(definition: self::attribute(name: 'displayName')),
					self::multiValued(
						name: 'members',
						subAttributes: [self::attribute(name: 'value'), self::attribute(name: 'display', mutability: 'readOnly')]
					),
				],
				'meta' => ['resourceType' => 'Schema'],
			],
		];

	}//end schemas()

	/**
	 * One single-valued, optional attribute definition (RFC 7643 §7).
	 *
	 * @param string $name       The attribute name.
	 * @param string $type       string or boolean.
	 * @param string $mutability readWrite or readOnly.
	 * @param string $uniqueness none or server.
	 *
	 * @return array<string,mixed> The definition.
	 *
	 * @spec openspec/changes/archive/2026-10-07-directory-and-group-sync/specs/directory-sync/spec.md#requirement-scim-provisioning-creates-changes-and-deactivates-accounts-req-ds-003
	 */
	private static function attribute(
		string $name,
		string $type = 'string',
		string $mutability = 'readWrite',
		string $uniqueness = 'none',
	): array {
		return [
			'name' => $name,
			'type' => $type,
			'multiValued' => false,
			'required' => false,
			'caseExact' => false,
			'mutability' => $mutability,
			'returned' => 'default',
			'uniqueness' => $uniqueness,
		];

	}//end attribute()

	/**
	 * A multi-valued complex attribute definition with its sub-attributes (RFC 7643 §7).
	 *
	 * @param string                         $name          The attribute name.
	 * @param array<int,array<string,mixed>> $subAttributes The sub-attributes of each value.
	 * @param string                         $mutability    readWrite or readOnly.
	 *
	 * @return array<string,mixed> The definition.
	 *
	 * @spec openspec/changes/archive/2026-10-07-directory-and-group-sync/specs/directory-sync/spec.md#requirement-scim-provisioning-creates-changes-and-deactivates-accounts-req-ds-003
	 */
	private static function multiValued(string $name, array $subAttributes, string $mutability = 'readWrite'): array {
		$definition = self::attribute(name: $name, type: 'complex', mutability: $mutability);
		$definition['multiValued']   = true;
		$definition['subAttributes'] = $subAttributes;

		return $definition;

	}//end multiValued()

	/**
	 * The same attribute definition, marked required.
	 *
	 * @param array<string,mixed> $definition An attribute definition.
	 *
	 * @return array<string,mixed> The definition with required set.
	 *
	 * @spec openspec/changes/archive/2026-10-07-directory-and-group-sync/specs/directory-sync/spec.md#requirement-scim-provisioning-creates-changes-and-deactivates-accounts-req-ds-003
	 */
	private static function required(array $definition): array {
		$definition['required'] = true;

		return $definition;

	}//end required()
}//end class
