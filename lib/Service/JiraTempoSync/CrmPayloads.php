<?php

/**
 * The first CRM payloads of the Jira sync: ids, Tempo customers and the SLA policy.
 *
 * @category Service
 * @package  OCA\Integriq\Service\JiraTempoSync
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

namespace OCA\Integriq\Service\JiraTempoSync;

use JsonException;

/**
 * A port of the first helpers of jira-migration `importer/pipelines/crm.py`.
 *
 * `uuid()` is `object_uuid` (`pipelinq-<kind>` over the Jira key, so the CRM
 * objects never share an id with the issue's other objects), `customers()` is
 * `customer_index` and `slaPolicy()` is `sla_policy_payload`. The lead and ticket
 * builders follow (task 2.4).
 *
 * @spec openspec/changes/jira-tempo-sync/specs/jira-tempo-sync/spec.md#requirement-ids-are-identical-to-the-python-importers-req-jts-003
 */
final class CrmPayloads {
	/**
	 * The Jira project whose tickets point at one SLA policy (10b decision 4).
	 */
	public const SLA_PROJECT = 'BKISS';

	/**
	 * The SLA policy's name.
	 */
	public const SLA_POLICY_NAME = 'SLA BKISS (uit Jira)';

	/**
	 * The id of a pipelinq object of a Jira key.
	 *
	 * @param string $kind The pipelinq kind (lead, ticket, slaPolicy).
	 * @param string $key  The Jira key.
	 *
	 * @return string The uuid.
	 *
	 * @spec openspec/changes/jira-tempo-sync/specs/jira-tempo-sync/spec.md#requirement-ids-are-identical-to-the-python-importers-req-jts-003
	 */
	public function uuid(string $kind, string $key): string {
		return (new JiraIds())->uuid(kind: 'pipelinq-' . $kind, ident: $key);
	}//end uuid()

	/**
	 * Tempo account id => the key and name of its customer.
	 *
	 * @param array<int|string, mixed> $accounts The Tempo accounts, bare or under `results`.
	 *
	 * @return array<string, array{key: string, name: string}> The index.
	 *
	 * @spec openspec/changes/jira-tempo-sync/specs/jira-tempo-sync/spec.md#requirement-ids-are-identical-to-the-python-importers-req-jts-003
	 */
	public function customers(array $accounts): array {
		$index = [];
		foreach ((array)($accounts['results'] ?? $accounts) as $account) {
			$customer = $this->customerOf(account: (array)$account);
			if ($customer === null) {
				continue;
			}

			$index[(string)($account['id'] ?? '')] = [
				'key'  => (string)($customer['key'] ?? $customer['id'] ?? $customer['name']),
				'name' => (string)$customer['name'],
			];
		}

		return $index;
	}//end customers()

	/**
	 * The one SLA policy the BKISS tickets point at, as a draft.
	 *
	 * @param string $migratedAt When the run started, ISO 8601.
	 *
	 * @return array<string, mixed> The payload.
	 *
	 * @spec openspec/changes/jira-tempo-sync/specs/jira-tempo-sync/spec.md#requirement-ids-are-identical-to-the-python-importers-req-jts-003
	 */
	public function slaPolicy(string $migratedAt): array {
		return [
			'@self'         => ['id' => $this->uuid(kind: 'slaPolicy', key: self::SLA_PROJECT)],
			'name'          => self::SLA_POLICY_NAME,
			'description'   => 'De SLA-afspraak achter de tickets van Jira-project ' . self::SLA_PROJECT . '. '
				. 'De termijnen staan niet in Jira: de oplostermijn hieronder is een plaatshouder. '
				. 'Vul de afgesproken termijnen in voordat je het beleid activeert.',
			'appliesTo'     => 'request',
			'customerTier'  => '*',
			'targets'       => [['kind' => 'resolution', 'duration' => 'P5D', 'calendar' => 'business-hours']],
			'status'        => 'draft',
			'active'        => false,
			'justification' => 'Aangemaakt door de Jira-migratie op ' . substr($migratedAt, 0, 10) . '.',
		];
	}//end slaPolicy()

	/**
	 * The customer of a Tempo account, also when Tempo gave it as a Python-style string.
	 *
	 * @param array<string, mixed> $account The account.
	 *
	 * @return array<string, mixed>|null The customer with a name, or null.
	 */
	private function customerOf(array $account): array|null {
		$customer = $this->decoded(customer: ($account['customer'] ?? null));
		if (is_array($customer) === false || (string)($customer['name'] ?? '') === '') {
			return null;
		}

		return $customer;
	}//end customerOf()

	/**
	 * A customer as an array, also when Tempo gave it as a Python-style string.
	 *
	 * @param mixed $customer The customer as Tempo gave it.
	 *
	 * @return mixed The decoded customer, the value as given, or null when the string does not parse.
	 */
	private function decoded(mixed $customer): mixed {
		if (is_string($customer) === false) {
			return $customer;
		}

		try {
			return json_decode(str_replace("'", '"', $customer), true, 8, JSON_THROW_ON_ERROR);
		} catch (JsonException) {
			return null;
		}
	}//end decoded()
}//end class
