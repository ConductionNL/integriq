<?php

/**
 * The case types of dossiq's conduction-issues package (1.2.0) and how a Jira issue routes to one.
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

/**
 * A port of jira-migration `importer/pipelines/case_types.py` (jira-migration#10): the
 * package's fixed case type, status, property and result ids, and the routing of a
 * Jira issue type to a case type. The tables are generated from the Python module, not
 * typed by hand; regenerate them when the package changes. Not yet wired into the
 * mapping: that waits until dossiq#10108 (package 1.2.0) is installed, as the
 * importer's `JIRA_MIG_CASE_TYPES=split` does.
 *
 * @spec openspec/changes/jira-tempo-sync/specs/jira-tempo-sync/spec.md#requirement-the-sync-is-incremental-read-only-and-idempotent-req-jts-004
 */
final class JiraCaseTypes {
	/**
	 * Profile slug => case type id, statuses, properties, results, status routing and closed results.
	 *
	 * @var array<string, array<string, mixed>>
	 */
	private const PROFILES = [
		'issue' => [
			'caseType' => '0be24be1-2157-58fb-9e70-3757dbe32f61',
			'statuses' => [
				'Nieuw' => '4e7ee287-7751-5cd6-ac21-0b7ace3cd80e',
				'Refinement' => 'bb687cb3-0ee6-53c9-b1da-059b5ae0bd7b',
				'Opgepakt' => '26c25b51-b738-591b-8f6f-c8d1a765fdd1',
				'In behandeling' => 'deda0675-65ac-5f9d-a61a-c956ac409d44',
				'In review' => 'ee6e7430-e84c-59ce-b6cc-07ee753f6ddd',
				'Te deployen' => 'a4676851-996e-5aee-8c8b-a05e9edbcacb',
				'Opgelost' => 'cf44d0ed-b6b3-5423-a729-9da462f29c93',
				'Gesloten' => '72d80473-b811-5b77-ae61-9536ef937888',
			],
			'properties' => [
				'type' => '160367e8-8a4d-5c19-ae08-9053aba079d3',
				'prioriteit' => '8691afd1-2c82-5756-8b1d-29abd5756abc',
				'component' => '35be5195-3b52-54a0-a055-63858aedaa56',
				'klant' => '3bd5fc76-c306-512f-9d0b-e917d054a79b',
				'melder' => 'a3f3c29c-d1e3-5233-ba9f-fb15900a7e5d',
				'behandelaar' => '0b50a2ef-1b1d-546a-9c5e-3ea1d4e0155e',
				'sprint' => '63c5192a-e480-529c-bb8f-ef76d1d33fb2',
				'externeSleutel' => 'f18d026b-191f-5475-9ee3-125ed58c8be1',
				'repository' => 'f24e79f4-1d1b-589d-a702-5dcb9fde9862',
				'issueNummer' => '5d1aa06a-2140-5700-8a16-a04def31947e',
				'issueUrl' => '883c7e24-48e2-539d-9152-27d54e15d567',
				'trackerStatus' => '7e6ae187-97c7-5866-bc6d-35a0d3a2fd44',
				'labels' => '5476cb3e-73df-5de1-89a9-3843b3015e0a',
				'toegewezen' => 'c5635f68-9e56-5446-ac7e-a7b3c50ee210',
				'mijlpaal' => '2e2ca972-e090-59a3-91b5-dc9ea9b0811a',
				'publishTarget' => '6882db50-06ed-59a3-822b-85995a2eb61c',
				'publicatieStatus' => 'a511570e-b3cd-50ee-8579-244601e4d860',
				'publicatieVoorstel' => 'b779ff2a-e33a-5813-bdc5-ab06e790bca8',
				'publicatieGoedgekeurd' => '4e6a6e7a-2b93-5dc2-a449-c6073384b71d',
				'acceptatiecriteria' => '95bf992e-89f7-55ce-9c06-484124f645b0',
				'schatting' => '54bf9dcc-794e-50ce-8271-1a17ddc4f11a',
				'tshirt' => '91bc9d35-6e52-577e-a618-6c4fdbf31e08',
			],
			'results' => [
				'Opgelost' => '24e20c33-52fe-5ba4-84eb-bc4f03f8318e',
				'Geen actie nodig' => 'e4f1900d-9723-552e-a940-679285093d04',
			],
			'byCategory' => [
				'new' => 'Nieuw',
				'indeterminate' => 'In behandeling',
				'done' => 'Gesloten',
			],
			'byName' => [
				'refinement' => 'Refinement',
				'selected for development' => 'Opgepakt',
				'selected for sprint' => 'Opgepakt',
				'ready for sprint' => 'Opgepakt',
				'beoordelen' => 'In review',
				'review' => 'In review',
				'in review' => 'In review',
				'te deployen' => 'Te deployen',
				'opgelost' => 'Opgelost',
				'resolved' => 'Opgelost',
			],
			'closedResults' => ['Opgelost', 'Geen actie nodig'],
		],
		'epic' => [
			'caseType' => '703bd5fe-11be-5800-8bdd-ae1b72671b49',
			'statuses' => [
				'Nieuw' => 'aff92646-7c12-5d98-8e05-52b8f5a860d4',
				'In behandeling' => 'a6e80ca4-9726-5fe8-9e93-e44580110d27',
				'Gesloten' => 'd2319bab-7e7d-564e-90d5-96ff5d17dd73',
			],
			'properties' => [
				'prioriteit' => '928b8c2a-f28e-59d6-8623-9fa0f66406c4',
				'klant' => 'd6a2aedb-36c4-5c64-b3d5-149bf71831d8',
				'melder' => '56a7c0f1-92e7-5204-ae7c-67bf45f84897',
				'behandelaar' => '749f2f3f-f267-51b4-859f-5e8b7a753cd4',
				'externeSleutel' => '8a738287-3bc7-588a-9588-0df027a75550',
				'component' => 'f544e171-a157-5559-978c-09b2d6d7ecc5',
			],
			'results' => [
				'Opgelost' => 'd7d80b3a-d851-59e0-a899-ffec9af01171',
				'Geen actie nodig' => '6ae1f731-d1d1-51ad-af27-ca4b5b5da7dd',
			],
			'byCategory' => [
				'new' => 'Nieuw',
				'indeterminate' => 'In behandeling',
				'done' => 'Gesloten',
			],
			'byName' => [],
			'closedResults' => ['Opgelost', 'Geen actie nodig'],
		],
		'beheermelding' => [
			'caseType' => 'a09be2c7-b170-52c7-8f59-596ae03daf9b',
			'statuses' => [
				'Nieuw' => '0afe1633-a030-5a0e-bd4e-ba9853ab035f',
				'In behandeling' => '4214312d-fffa-5f4d-af79-2a7eb93f54a9',
				'In review' => '50e4a53d-f5bb-5441-9484-e6c4279d07f2',
				'Te deployen' => 'b82fac91-4136-5ee9-bdd7-6812d3c1f40d',
				'Wacht op klant' => '8b568ee4-6064-5edb-8ca8-423cb3ce9894',
				'Opgelost' => 'de9329c6-39b6-5d53-9f2e-8caec1c73f00',
				'Gesloten' => 'b32d90e1-966b-5b13-99aa-4fa9e560dfdd',
			],
			'properties' => [
				'type' => '560f6906-8e0b-5957-ab58-e62c8eb090ec',
				'prioriteit' => '4db4cf53-9781-5520-9e6e-2f129bbec7f4',
				'klant' => 'cdb0814e-3c8a-5853-814e-ecf55df53d47',
				'melder' => 'df3c638e-f2c7-565d-80a2-6bd731570150',
				'behandelaar' => 'fd1d66bf-df5d-56d5-adf9-2782732f633e',
				'externeSleutel' => '5659342f-f9bd-5eca-a532-3bf01e6dcfc5',
				'component' => '3df132f3-235f-5dae-b911-b527fa692aeb',
				'eersteReactie' => 'c93c628f-e223-52cf-a965-778e4fc3e3c5',
			],
			'results' => [
				'Opgelost' => '1d56e5a3-f080-5c1b-aa9e-6a0a346b9bc6',
				'Geen actie nodig' => '5dc48830-0f64-5774-a965-75a652a24e56',
			],
			'byCategory' => [
				'new' => 'Nieuw',
				'indeterminate' => 'In behandeling',
				'done' => 'Gesloten',
			],
			'byName' => [
				'beoordelen' => 'In review',
				'review' => 'In review',
				'in review' => 'In review',
				'te deployen' => 'Te deployen',
				'client approval' => 'Wacht op klant',
				'client review' => 'Wacht op klant',
				'opgelost' => 'Opgelost',
				'resolved' => 'Opgelost',
			],
			'closedResults' => ['Opgelost', 'Geen actie nodig'],
		],
		'partnerbesluit' => [
			'caseType' => '176d44f4-b235-5397-bdd2-c01a19e12a7c',
			'statuses' => [
				'Concept' => '22afb08a-1531-572f-b333-c3a3eec3c4d3',
				'Besluit' => 'ec194150-2258-5496-9cae-7d989b04691a',
				'Goedgekeurd' => 'abdad8bb-1c25-5593-aee5-fb92cbfe4069',
				'Afgewezen' => 'cc969235-d6f6-50cf-9797-236430cd5ebc',
				'Gesloten' => '082a9b80-7ced-56f7-bdaf-9bafe5660667',
			],
			'properties' => [
				'vergaderdatum' => '1a38c312-f474-59b4-adf3-740d150cd438',
				'melder' => 'a3b31bc1-dab4-5ef4-8c17-70aa36f41592',
				'externeSleutel' => '2e597702-5fcd-5f2d-9b0d-61889ffee67e',
			],
			'results' => [
				'Goedgekeurd' => '6e534aae-0f1c-5ee7-a725-0c6b838ec6ee',
				'Afgewezen' => '2fe3fbbf-04ae-5708-a788-ad9e81d8fac5',
			],
			'byCategory' => [
				'new' => 'Concept',
				'indeterminate' => 'Besluit',
				'done' => 'Gesloten',
			],
			'byName' => [
				'concept' => 'Concept',
				'decision' => 'Besluit',
				'besluit' => 'Besluit',
				'approved' => 'Goedgekeurd',
				'goedgekeurd' => 'Goedgekeurd',
				'rejected' => 'Afgewezen',
				'afgewezen' => 'Afgewezen',
			],
			'closedResults' => ['Goedgekeurd', 'Afgewezen'],
		],
		'iso-registratie' => [
			'caseType' => '0c56a54e-9bdf-55d2-b1fd-c9aa09ec4bb5',
			'statuses' => [
				'Nieuw' => '9cc13cfa-2d6b-5b8d-b861-b824716b43d3',
				'In behandeling' => '43312d56-9f00-56e2-ba6c-ed183ea86a7f',
				'Gesloten' => '143ae370-6601-59b5-9e75-9b572174875a',
			],
			'properties' => [
				'type' => '1f198d4f-7edf-53ec-a4ef-9123d7aca5db',
				'melder' => '78a58733-099a-52a6-8d75-2a2bf196a947',
				'behandelaar' => '1719eb0b-a4c9-5a52-a350-26526329d8c8',
				'asset' => '68b8d326-d4f2-5b52-9d00-07aeb5d41c1d',
				'dreiging' => '940eed23-7fb0-5af0-aa93-dfc2140fb361',
				'kwetsbaarheid' => '501b832a-8662-54b2-85dc-00bb0c1e474d',
				'kans' => '434056bb-b53b-506d-a302-0fd1c6baaf58',
				'impact' => '80238b2e-d575-5343-ac67-a9497f93d4bc',
				'risicoscore' => 'e7de1510-ad6a-5927-8551-a8f0a58b8346',
				'maatregel' => '4a1b827c-7097-5987-8933-4bf25e533cc4',
				'externeSleutel' => '9b31b03d-63eb-5b10-9c72-5d10b1d1c07c',
			],
			'results' => [
				'Afgehandeld' => 'abe61a07-a212-549f-8815-593741239311',
				'Geaccepteerd risico' => '5e16875c-f94e-5ab4-97ea-1eba90a0cafd',
			],
			'byCategory' => [
				'new' => 'Nieuw',
				'indeterminate' => 'In behandeling',
				'done' => 'Gesloten',
			],
			'byName' => [],
			'closedResults' => ['Afgehandeld', 'Geaccepteerd risico'],
		],
	];

	/**
	 * Jira issue type name (lower case, trimmed) => [profile slug, its `type` value].
	 *
	 * @var array<string, array{0: string, 1: string|null}>
	 */
	private const ROUTES = [
		'epic' => ['epic', null],
		'verstoring' => ['beheermelding', 'verstoring'],
		'implementatievraag' => ['beheermelding', 'implementatievraag'],
		'klantvraag' => ['beheermelding', 'klantvraag'],
		'update' => ['beheermelding', 'update'],
		'implementatie woo' => ['beheermelding', 'implementatie-woo'],
		'externe pull request' => ['beheermelding', 'externe-pr'],
		'besluit' => ['partnerbesluit', null],
		'tekortkoming afwijking' => ['iso-registratie', 'afwijking'],
		'tekortkoming-afwijking' => ['iso-registratie', 'afwijking'],
		'kwaliteitmeetings' => ['iso-registratie', 'kwaliteitsoverleg'],
		'risico' => ['iso-registratie', 'risico'],
	];

	/**
	 * The profile an issue routes to and the `type` value it gets there.
	 *
	 * `['issue', null]` means an Issue case whose `type` the caller derives.
	 *
	 * @param array<string, mixed> $fields The Jira issue fields.
	 *
	 * @return array{0: string, 1: string|null} Profile slug and type value.
	 *
	 * @spec openspec/changes/jira-tempo-sync/specs/jira-tempo-sync/spec.md#requirement-the-sync-is-incremental-read-only-and-idempotent-req-jts-004
	 */
	public function route(array $fields): array {
		$name = ($fields['issuetype']['name'] ?? null);
		if (is_string($name) === false) {
			return ['issue', null];
		}

		return self::ROUTES[strtolower(trim($name))] ?? ['issue', null];
	}//end route()

	/**
	 * One profile: `caseType`, `statuses`, `properties`, `results`, `byCategory`, `byName`, `closedResults`.
	 *
	 * @param string $slug The profile slug.
	 *
	 * @return array<string, mixed> The profile; the Issue profile for an unknown slug.
	 *
	 * @spec openspec/changes/jira-tempo-sync/specs/jira-tempo-sync/spec.md#requirement-the-sync-is-incremental-read-only-and-idempotent-req-jts-004
	 */
	public function profile(string $slug): array {
		return self::PROFILES[$slug] ?? self::PROFILES['issue'];
	}//end profile()

	/**
	 * The status id for a Jira status name and category in one profile, or null.
	 *
	 * @param string                                $slug   The profile slug.
	 * @param array{name?: mixed, category?: mixed} $status The Jira status name and category key.
	 *
	 * @return string|null The status id.
	 *
	 * @spec openspec/changes/jira-tempo-sync/specs/jira-tempo-sync/spec.md#requirement-the-sync-is-incremental-read-only-and-idempotent-req-jts-004
	 */
	public function status(string $slug, array $status): ?string {
		$profile = $this->profile(slug: $slug);
		$name    = ($status['name'] ?? null);
		$dutch   = null;
		if (is_string($name) === true) {
			$dutch = ($profile['byName'][strtolower(trim($name))] ?? null);
		}

		$dutch ??= ($profile['byCategory'][(string)($status['category'] ?? '')] ?? null);
		if ($dutch === null) {
			return null;
		}

		return $profile['statuses'][$dutch];
	}//end status()
}//end class
