<?php

/**
 * Integriq IntakeChannelSourceResolver.
 *
 * Finds the `source` that configures one intake channel: its webhook secret
 * and, where the channel can answer, its reply gateway. The channel id lives
 * inside the source's configuration rather than in a filter, so the lookup
 * reads the sources of this type and filters in the reading. Asking the
 * objects endpoint to filter on a nested key returns a confident wrong answer
 * rather than an error.
 *
 * @category Intake
 * @package  OCA\Integriq\Intake
 *
 * @author    Conduction Development Team <info@conduction.nl>
 * @copyright 2026 Conduction B.V.
 * @license   EUPL-1.2 https://joinup.ec.europa.eu/collection/eupl/eupl-text-eupl-12
 *
 * SPDX-License-Identifier: EUPL-1.2
 * SPDX-FileCopyrightText: 2026 Conduction B.V. <info@conduction.nl>
 *
 * @link https://www.integriq.nl
 *
 * @spec openspec/specs/intake-channels/spec.md
 */

declare(strict_types=1);

namespace OCA\Integriq\Intake;

use OCA\Integriq\Service\BrokeredCallConfigurationException;
use OCA\Integriq\Service\BrokeredCallServiceInterface;
use OCA\Integriq\Service\ConnectionStore;
use OCA\OpenRegister\Db\ObjectEntity;
use OCA\OpenRegister\Service\ObjectService as ORObjectService;

/**
 * Resolves one intake channel's source configuration.
 *
 * @spec openspec/specs/intake-channels/spec.md#requirement-a-submission-arrives-over-a-signed-webhook-and-maps-to-a-case-type-req-ic-003
 */
class IntakeChannelSourceResolver {

	/**
	 * The `source.type` an intake channel configuration is.
	 *
	 * @var string
	 */
	public const SOURCE_TYPE = 'intake-channel';

	/**
	 * Constructor.
	 *
	 * @param ORObjectService $objectService Reads the sources.
	 * @param BrokeredCallServiceInterface|null $brokeredCalls Resolves a reply token's `credentialRef` through the
	 *                                                         credential broker (integriq#2149).
	 */
	public function __construct(
		private readonly ORObjectService $objectService,
		private readonly ?BrokeredCallServiceInterface $brokeredCalls = null,
	) {

	}//end __construct()

	/**
	 * The source configuring one channel.
	 *
	 * Sources are administrator configuration and admin-only
	 * (`99-source-lockdown.json`). A signed webhook runs as its connection
	 * account, which is no administrator, so a read through RBAC finds no
	 * source and the channel cannot be configured for the message (#2610).
	 * The source is read as the engine (`_rbac: false`), as the routing rules
	 * are in IntakeRoutingService::readChannelRules(). Read only: writing a
	 * source stays an administrator action.
	 *
	 * @param string $channelId The channel id.
	 *
	 * @return ObjectEntity|null The source, or null when the channel has none.
	 */
	public function sourceFor(string $channelId): ?ObjectEntity {
		$matches = $this->objectService->findAll(
			config: [
				'filters' => [
					'register' => IntakeRoutingService::REGISTER,
					'schema' => 'source',
					'type' => self::SOURCE_TYPE,
					'isEnabled' => true,
				],
			],
			_rbac: false,
			_multitenancy: false
		);

		$results = ($matches['results'] ?? $matches);
		if (is_array($results) === false) {
			return null;
		}

		foreach ($results as $row) {
			if (($row instanceof ObjectEntity) === false) {
				continue;
			}

			$configuration = ($row->getObject()['configuration'] ?? []);
			if (is_array($configuration) === false) {
				continue;
			}

			if ((string)($configuration['channelId'] ?? '') === $channelId) {
				return $row;
			}
		}

		return null;

	}//end sourceFor()

	/**
	 * One channel's configuration block.
	 *
	 * @param string $channelId The channel id.
	 *
	 * @return array<string,mixed>|null The configuration, or null when the channel has no source.
	 */
	public function configurationFor(string $channelId): ?array {
		$source = $this->sourceFor(channelId: $channelId);
		if ($source === null) {
			return null;
		}

		$configuration = ($this->raw(source: $source)->getObject()['configuration'] ?? []);
		if (is_array($configuration) === false) {
			return null;
		}

		return $configuration;

	}//end configurationFor()

	/**
	 * The access token a channel replies with: its `credentialRef` resolved through
	 * the credential broker, or else an inline `accessToken`. Empty when neither gives one.
	 *
	 * The reference is a credential name (`"teams-connector"`) or the broker's
	 * own `{credentialId}` / `{credentialName}` shape (integriq#2149).
	 *
	 * @param array<string,mixed> $configuration The channel's configuration.
	 *
	 * @return string The token, or '' when there is none.
	 *
	 * @spec openspec/specs/intake-channels/spec.md#requirement-a-teams-message-arrives-as-an-intake-channel-req-ic-006
	 */
	public function accessToken(array $configuration): string {
		$ref = ($configuration['credentialRef'] ?? null);
		if (is_string($ref) === true && trim($ref) !== '') {
			$ref = ['credentialName' => trim($ref)];
		}

		if (is_array($ref) === true && $ref !== [] && $this->brokeredCalls !== null) {
			try {
				return trim($this->brokeredCalls->resolveCredentialRef(ref: $ref));
			} catch (BrokeredCallConfigurationException) {
				return '';
			}
		}

		return trim((string)($configuration['accessToken'] ?? ''));

	}//end accessToken()

	/**
	 * The source as stored, write-only fields included.
	 *
	 * `configuration.accessToken` is stripped from every rendered read
	 * (99-source-nested-auth-writeonly), so the engine reads it unrendered and
	 * as the engine, through the same re-read {@see ConnectionStore::readSourceRaw()}
	 * makes. On any miss the rendered source is used.
	 *
	 * @param ObjectEntity $source The source as found.
	 *
	 * @return ObjectEntity
	 */
	private function raw(ObjectEntity $source): ObjectEntity {
		return (new ConnectionStore(objectService: $this->objectService))->readSourceRaw(source: $source);

	}//end raw()

}//end class
