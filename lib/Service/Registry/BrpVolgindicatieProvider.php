<?php

/**
 * BRP subscriptions through Haal Centraal volgindicaties.
 *
 * @category Provider
 * @package  OCA\Integriq\Service\Registry
 *
 * @author    Conduction Development Team <info@conduction.nl>
 * @copyright 2026 Conduction B.V.
 * @license   EUPL-1.2 https://joinup.ec.europa.eu/collection/eupl/eupl-text-eupl-12
 *
 * SPDX-License-Identifier: EUPL-1.2
 * SPDX-FileCopyrightText: 2026 Conduction B.V. <info@conduction.nl>
 *
 * @link https://www.integriq.nl
 */

declare(strict_types=1);

namespace OCA\Integriq\Service\Registry;

/**
 * A volgindicatie asks the BRP to keep telling us about one person. A BRP
 * source without that contract refuses, and the refusal is reported in the
 * source's own words.
 *
 * @spec openspec/specs/registry-subscription-connector/spec.md#requirement-a-subscription-provider-per-registry-req-rsc-001
 */
class BrpVolgindicatieProvider extends AbstractSourceSubscriptionProvider implements MapsSourceFieldsInterface {
	/**
	 * Registry id this binding answers to.
	 */
	public const REGISTRY_ID = 'brp';

	/**
	 * Slug of the seeded Haal Centraal source.
	 */
	public const SOURCE_SLUG = 'brp-haalcentraal';

	/**
	 * Source field to property, per target schema slug (decision 178).
	 *
	 * @var array<string,array<string,string>>
	 */
	public const FIELD_MAPS = [
		// Dossiq's person. Its blocks carry English inner names (brpPerson
		// 1.8), so each Haal Centraal inner field is mapped as well; an
		// inner field not listed here is left out rather than stored beside
		// the schema's own.
		'brpPerson' => [
			'naam' => 'name',
			'naam.voornamen' => 'name.givenNames',
			'naam.voorvoegsel' => 'name.namePrefix',
			'naam.geslachtsnaam' => 'name.surname',
			'geboorte' => 'birth',
			'geboorte.datum' => 'birth.date',
			'verblijfplaats' => 'residence',
			'verblijfplaats.straat' => 'residence.street',
			'verblijfplaats.huisnummer' => 'residence.houseNumber',
			'verblijfplaats.postcode' => 'residence.postcode',
			'verblijfplaats.woonplaats' => 'residence.city',
			'geheimhoudingPersoonsgegevens' => 'indicatieGeheim',
		],
	];

	/**
	 * The registry id.
	 *
	 * @return string Registry id.
	 *
	 * @spec openspec/specs/registry-subscription-connector/spec.md
	 */
	public function registryId(): string {
		return self::REGISTRY_ID;
	}//end registryId()

	/**
	 * The seeded source this binding works through.
	 *
	 * @return string Source slug.
	 *
	 * @spec openspec/specs/registry-subscription-connector/spec.md
	 */
	protected function sourceSlug(): string {
		return self::SOURCE_SLUG;
	}//end sourceSlug()

	/**
	 * Place a volgindicatie on one BSN.
	 *
	 * @param string $identity The BSN.
	 *
	 * @return SubscriptionResult Active, or failed with the source's error text.
	 *
	 * @spec openspec/specs/registry-subscription-connector/spec.md
	 */
	public function subscribe(string $identity): SubscriptionResult {
		$outcome = $this->callSource(
			endpoint: '/ingeschrevenpersonen/' . rawurlencode($identity) . '/volgindicaties',
			method: 'PUT'
		);

		if ($outcome['error'] !== '') {
			return SubscriptionResult::failed($identity, $outcome['error']);
		}

		return SubscriptionResult::active($identity, (string)($outcome['body']['volgindicatieId'] ?? ''));
	}//end subscribe()

	/**
	 * Remove the volgindicatie from one BSN.
	 *
	 * @param string $identity The BSN.
	 *
	 * @return void
	 *
	 * @spec openspec/specs/registry-subscription-connector/spec.md
	 */
	public function unsubscribe(string $identity): void {
		$this->callSource(
			endpoint: '/ingeschrevenpersonen/' . rawurlencode($identity) . '/volgindicaties',
			method: 'DELETE'
		);
	}//end unsubscribe()

	/**
	 * Ask the BRP what changed for the BSNs we follow.
	 *
	 * @param array<int,string> $identities BSNs with an active subscription.
	 *
	 * @return iterable<SubscriptionChange> The changes.
	 *
	 * @spec openspec/specs/registry-subscription-connector/spec.md
	 */
	public function pollChanges(array $identities = []): iterable {
		if ($identities === []) {
			return [];
		}

		$outcome = $this->callSource(
			endpoint: '/ingeschrevenpersonen',
			method: 'GET',
			config: ['query' => ['volgindicatie' => 'true', 'burgerservicenummer' => implode(',', $identities)]]
		);

		if ($outcome['error'] !== '') {
			$this->logger->warning(
				'registry-subscription.brp.poll-failed',
				['error' => $outcome['error']]
			);
			return [];
		}

		$shape = new ChangeRowShape(identityKey: 'burgerservicenummer', referenceKey: 'volgindicatieId');

		return $shape->changesIn(rows: ($outcome['body']['_embedded']['ingeschrevenpersonen'] ?? $outcome['body']['results'] ?? []));
	}//end pollChanges()

	/**
	 * Which source field becomes which property of the target schema.
	 *
	 * @param string $targetSchema The target schema's slug.
	 *
	 * @return array<string,string>|null The map, or null when this binding has none for that schema.
	 *
	 * @spec openspec/specs/registry-subscription-connector/spec.md#requirement-a-change-is-posted-in-each-target-schemas-own-property-names-req-rsc-004
	 */
	public function fieldMapFor(string $targetSchema): ?array {
		return (self::FIELD_MAPS[$targetSchema] ?? null);
	}//end fieldMapFor()
}//end class
