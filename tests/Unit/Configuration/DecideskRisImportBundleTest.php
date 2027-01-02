<?php

/**
 * Structural tests for the decidesk RIS import configuration bundle.
 *
 * @category Test
 * @package  OCA\Integriq\Tests\Unit\Configuration
 *
 * @author    Conduction Development Team <info@conduction.nl>
 * @copyright 2026 Conduction B.V.
 * @license   EUPL-1.2
 *
 * SPDX-FileCopyrightText: 2026 Conduction B.V. <info@conduction.nl>
 * SPDX-License-Identifier: EUPL-1.2
 */

declare(strict_types=1);

namespace OCA\Integriq\Tests\Unit\Configuration;

use OCA\Integriq\Service\Synchronization\PageNavigation;
use PHPUnit\Framework\TestCase;
use Twig\Environment;
use Twig\Loader\ArrayLoader;

/**
 * Reads `configurations/decidesk-ris-import/` the way an importer would:
 * sources, mappings, synchronizations and the README.
 *
 * @spec openspec/specs/decidesk-ris-import/spec.md
 */
class DecideskRisImportBundleTest extends TestCase {

	private const BUNDLE = __DIR__ . '/../../../configurations/decidesk-ris-import';

	/**
	 * Decode one JSON file of the bundle.
	 *
	 * @param string $relative Path inside the bundle.
	 *
	 * @return array The decoded file.
	 */
	private function json(string $relative): array {
		$decoded = json_decode((string)file_get_contents(self::BUNDLE . '/' . $relative), true);
		$this->assertIsArray($decoded, $relative . ' is not valid JSON');
		return $decoded;

	}//end json()

	/**
	 * The iBabs source is an apikey api source with empty placeholders, off.
	 *
	 * @return void
	 *
	 * @spec openspec/specs/decidesk-ris-import/spec.md#scenario-ibabs-source-has-empty-apikey-and-organisation-placeholders
	 */
	public function testTheIbabsSourceShipsEmptyPlaceholdersAndDisabled(): void {
		$source = $this->json('sources/ibabs-ris-v1.json');

		$this->assertSame('api', $source['type']);
		$this->assertSame('apikey', $source['auth']);
		$this->assertSame('', $source['configuration']['headers.Authorization']);
		$this->assertSame('', $source['configuration']['organisatieId']);
		$this->assertFalse($source['isEnabled']);

	}//end testTheIbabsSourceShipsEmptyPlaceholdersAndDisabled()

	/**
	 * The Notubiz source reads the public API; organisation and OAuth empty.
	 *
	 * @return void
	 *
	 * @spec openspec/specs/decidesk-ris-import/spec.md#scenario-notubiz-source-targets-the-public-read-api-with-optional-auth
	 */
	public function testTheNotubizSourceTargetsThePublicApiWithAnEmptyOptionalOauthBlock(): void {
		$source = $this->json('sources/notubiz-ris-v1.json');

		$this->assertSame('https://api.notubiz.nl', $source['location']);
		$this->assertSame('', $source['configuration']['organisation_id']);
		$oauth = array_filter(
			$source['configuration'],
			static fn (string $key): bool => str_starts_with($key, 'oauth.'),
			ARRAY_FILTER_USE_KEY
		);
		$this->assertNotEmpty($oauth);
		$this->assertSame(array_fill_keys(array_keys($oauth), ''), $oauth);
		$this->assertFalse($source['isEnabled']);

	}//end testTheNotubizSourceTargetsThePublicApiWithAnEmptyOptionalOauthBlock()

	/**
	 * Both decision mappings make a motion Decision and map the RIS outcome.
	 *
	 * @return void
	 *
	 * @spec openspec/specs/decidesk-ris-import/spec.md#scenario-a-motion-besluit-maps-to-a-decision-with-decisiontype-motion
	 */
	public function testADecisionMappingMakesAMotionAndMapsTheOutcome(): void {
		$cases = [
			'mappings/Mapping-iBabs Besluit to Decision-v0.0.1.json' => 'besluitStatus',
			'mappings/Mapping-Notubiz Decision to Decision-v0.0.1.json' => 'result',
		];
		$twig = new Environment(new ArrayLoader());

		foreach ($cases as $file => $statusField) {
			$mapping = $this->json($file)['mapping'];
			$this->assertSame('motion', $mapping['decisionType'], $file);

			$outcome = $twig->createTemplate($mapping['outcome']);
			$this->assertSame('adopted', $outcome->render(['values' => [$statusField => 'Aangenomen']]), $file);
			$this->assertSame('rejected', $outcome->render(['values' => [$statusField => 'verworpen']]), $file);
			$this->assertSame('', $outcome->render(['values' => [$statusField => 'aangehouden']]), $file);
		}

	}//end testADecisionMappingMakesAMotionAndMapsTheOutcome()

	/**
	 * Eleven mappings: iBabs and Notubiz for each of the four object types, and
	 * OpenBesluitvorming for all but Vote (its votes come through a flow), in the key shape
	 * of the other bundles' mappings.
	 *
	 * @return void
	 *
	 * @spec openspec/specs/decidesk-ris-import/spec.md#scenario-each-ris-object-type-has-both-an-ibabs-and-a-notubiz-mapping
	 */
	public function testEachObjectTypeHasAnIbabsAndANotubizMapping(): void {
		// The synchronization mappings; the vote flow's mappings are named by their slug.
		$files = glob(self::BUNDLE . '/mappings/Mapping-*.json');
		$this->assertCount(11, $files);

		$pairs = [];
		foreach ($files as $file) {
			$this->assertSame(1, preg_match('/^Mapping-(iBabs|Notubiz|OpenBesluitvorming) .+ to (\w+)-v[\d.]+\.json$/', basename($file), $m), basename($file));
			$pairs[$m[2]][] = $m[1];
		}

		ksort($pairs);
		$this->assertSame(['AgendaItem', 'Decision', 'Meeting', 'Vote'], array_keys($pairs));
		foreach ($pairs as $type => $systems) {
			sort($systems);
			$expected = ['Notubiz', 'OpenBesluitvorming', 'iBabs'];
			if ($type === 'Vote') {
				$expected = ['Notubiz', 'iBabs'];
			}

			$this->assertSame($expected, $systems, $type);
		}

		$reference = glob(__DIR__ . '/../../../configurations/xxllnc-zoekendpoint-woo/mappings/*.json')[0];
		$shape = array_keys(json_decode((string)file_get_contents($reference), true));
		sort($shape);
		foreach ($files as $file) {
			$keys = array_keys(json_decode((string)file_get_contents($file), true));
			sort($keys);
			$this->assertSame($shape, $keys, basename($file));
		}

	}//end testEachObjectTypeHasAnIbabsAndANotubizMapping()

	/**
	 * Every synchronization writes into decidesk's matching schema through a
	 * mapping the bundle ships.
	 *
	 * @return void
	 *
	 * @spec openspec/specs/decidesk-ris-import/spec.md#scenario-a-synchronization-targets-the-decidesk-register-and-schema
	 */
	public function testEverySynchronizationTargetsTheMatchingDecideskSchema(): void {
		$mappings = [];
		foreach (glob(self::BUNDLE . '/mappings/Mapping-*.json') as $file) {
			$this->assertSame(1, preg_match('/ to (\w+)-v/', basename($file), $m));
			$mappings[json_decode((string)file_get_contents($file), true)['name']] = strtolower($m[1]);
		}

		$files = glob(self::BUNDLE . '/synchronizations/*.json');
		$this->assertCount(11, $files);
		foreach ($files as $file) {
			$sync = json_decode((string)file_get_contents($file), true);
			$this->assertSame('register/schema', $sync['targetType'], basename($file));
			$this->assertArrayHasKey($sync['sourceTargetMapping'], $mappings, basename($file));
			$this->assertSame('decidesk/' . $mappings[$sync['sourceTargetMapping']], $sync['targetId'], basename($file));
		}

	}//end testEverySynchronizationTargetsTheMatchingDecideskSchema()

	/**
	 * The README names the credentials, the targetId substitution and the
	 * per-run variables, and says ingestion cannot run without them.
	 *
	 * @return void
	 *
	 * @spec openspec/specs/decidesk-ris-import/spec.md#scenario-the-bundle-readme-states-the-per-instance-wiring-requirements
	 */
	public function testTheReadmeStatesThePerInstanceWiring(): void {
		$readme = (string)file_get_contents(self::BUNDLE . '/README.md');

		foreach (['headers.Authorization', 'organisatieId', 'organisation_id', 'decidesk/<schema>', '{{vergaderingId}}', '{{event_id}}'] as $needle) {
			$this->assertStringContainsString($needle, $readme);
		}

		$this->assertMatchesRegularExpression('/Runtime ingestion cannot be exercised without per-municipality\s+credentials/', $readme);

	}//end testTheReadmeStatesThePerInstanceWiring()

	/**
	 * The OpenBesluitvorming source is the keyless public API with one empty
	 * placeholder, the council's source key, and ships disabled.
	 *
	 * @return void
	 *
	 * @spec openspec/changes/decidesk-ris-import-go-investigation/specs/decidesk-ris-import-go/spec.md#scenario-go-councils-are-read-through-one-openbesluitvorming-source
	 */
	public function testTheOpenBesluitvormingSourceIsKeylessWithAnEmptySourceKey(): void {
		$source = $this->json('sources/openbesluitvorming-v1.json');

		$this->assertSame('https://openbesluitvorming.nl', $source['location']);
		$this->assertSame('none', $source['auth']);
		$this->assertSame('', $source['configuration']['source']);
		$this->assertArrayNotHasKey('headers.Authorization', $source['configuration']);
		$this->assertFalse($source['isEnabled']);

	}//end testTheOpenBesluitvormingSourceIsKeylessWithAnEmptySourceKey()

	/**
	 * The meeting and motion synchronizations read the bulk export as NDJSON
	 * from their own cursor and keep only upserts of their entity type.
	 *
	 * @return void
	 *
	 * @spec openspec/changes/decidesk-ris-import-go-investigation/specs/decidesk-ris-import-go/spec.md#scenario-go-councils-are-read-through-one-openbesluitvorming-source
	 */
	public function testTheOpenBesluitvormingExportSyncsKeepOnlyTheirEntityType(): void {
		$cases = [
			'openbesluitvorming-meetings-to-decidesk-meetings.json' => ['meeting:', 'Meeting'],
			'openbesluitvorming-motions-to-decidesk-decisions.json' => ['motion:', 'Motion'],
		];

		foreach ($cases as $file => [$cursor, $type]) {
			$sync = $this->json('synchronizations/' . $file);
			$this->assertSame('openbesluitvorming-v1', $sync['sourceId'], $file);
			$this->assertSame('/api/export/snapshot', $sync['sourceConfig']['endpoint'], $file);
			$this->assertSame('jsonl', $sync['sourceConfig']['format'], $file);
			$this->assertSame('_root', $sync['sourceConfig']['resultsPosition'], $file);
			$this->assertSame('entity_id', $sync['sourceConfig']['idPosition'], $file);
			$this->assertSame($cursor, $sync['sourceConfig']['query']['cursor'], $file);
			$this->assertSame('{{source}}', $sync['sourceConfig']['query']['source'], $file);
			$this->assertSame(
				['and' => [['==' => [['var' => 'entity_type'], $type]], ['==' => [['var' => 'op'], 'upsert']]]],
				$sync['conditions'],
				$file
			);
		}

	}//end testTheOpenBesluitvormingExportSyncsKeepOnlyTheirEntityType()

	/**
	 * The two export syncs follow the X-Next-Cursor header page after page, so a run reads a whole council.
	 *
	 * @return void
	 *
	 * @spec openspec/changes/sync-cursor-header-pagination/specs/synchronization-engine/spec.md#requirement-a-synchronization-follows-a-next-page-cursor-from-a-response-header
	 */
	public function testTheOpenBesluitvormingExportSyncsFollowTheCursorHeader(): void {
		foreach (['meetings-to-decidesk-meetings', 'motions-to-decidesk-decisions'] as $name) {
			$sourceConfig = $this->json('synchronizations/openbesluitvorming-' . $name . '.json')['sourceConfig'];

			$this->assertSame('X-Next-Cursor', $sourceConfig['cursorHeader'], $name);
			$this->assertSame('cursor', $sourceConfig['cursorParameter'], $name);
			$this->assertSame('X-Has-More', $sourceConfig['hasMoreHeader'], $name);
			$this->assertSame(PageNavigation::MODE_CURSOR_HEADER, PageNavigation::mode(sourceConfig: $sourceConfig), $name);
		}
	}//end testTheOpenBesluitvormingExportSyncsFollowTheCursorHeader()

	/**
	 * A GemeenteOplossingen export record becomes a Meeting whose title has the
	 * convocation's HTML stripped; held in 2025, it arrives closed, and a cancelled
 * meeting stays cancelled.
	 *
	 * @return void
	 *
	 * @spec openspec/changes/decidesk-ris-import-go-investigation/specs/decidesk-ris-import-go/spec.md#scenario-a-go-meeting-becomes-a-decidesk-meeting
	 */
	public function testAGoMeetingRecordBecomesAMeeting(): void {
		$mapping = $this->json('mappings/Mapping-OpenBesluitvorming Meeting to Meeting-v0.0.1.json')['mapping'];
		$twig    = new Environment(new ArrayLoader());
		$record  = [
			'entity_id'   => 'meeting:gemeenteoplossingen:gemeente:dordrecht:1002',
			'entity_type' => 'Meeting',
			'payload'     => [
				'name'       => '<p>De VOORZITTER roept de leden op.</p><p></p>',
				'status'     => 'confirmed',
				'location'   => 'Vergaderzaal 5',
				'start_date' => '2025-04-08T17:45:00',
			],
		];

		$render = fn (string $field, array $values): string => $twig->createTemplate($mapping[$field])->render(['values' => $values]);
		$this->assertSame('De VOORZITTER roept de leden op.', $render('title', $record));
		$this->assertSame('2025-04-08T17:45:00', $render('scheduledDate', $record));
		$this->assertSame('Vergaderzaal 5', $render('location', $record));
		$this->assertSame('meeting:gemeenteoplossingen:gemeente:dordrecht:1002', $render('externalReference', $record));
		$this->assertSame('closed', $render('lifecycle', $record));

		$record['payload']['status'] = 'cancelled';
		$this->assertSame('cancelled', $render('lifecycle', $record));
		$this->assertSame(255, mb_strlen($render('title', ['payload' => ['name' => str_repeat('a', 300)]])));

	}//end testAGoMeetingRecordBecomesAMeeting()

	/**
	 * A meeting held before the import arrives closed, judged on its end date or
	 * else its start date; a future meeting stays scheduled and a cancelled one
	 * stays cancelled, also when it lies in the past.
	 *
	 * @return void
	 *
	 * @spec openspec/changes/obv-past-meetings-closed/specs/decidesk-ris-import-go/spec.md#scenario-a-past-meeting-arrives-closed
	 */
	public function testAPastMeetingArrivesClosed(): void {
		$mapping   = $this->json('mappings/Mapping-OpenBesluitvorming Meeting to Meeting-v0.0.1.json')['mapping'];
		$twig      = new Environment(new ArrayLoader());
		$lifecycle = fn (array $payload): string => $twig->createTemplate($mapping['lifecycle'])->render(['values' => ['payload' => $payload]]);
		$at        = fn (string $modifier): string => (new \DateTimeImmutable($modifier))->format('Y-m-d\TH:i:s');

		$past   = ['status' => 'confirmed', 'start_date' => $at('-30 days'), 'end_date' => $at('-30 days +3 hours')];
		$future = ['status' => 'confirmed', 'start_date' => $at('+30 days')];

		$this->assertSame('closed', $lifecycle($past), 'past start and end');
		$this->assertSame('closed', $lifecycle(['start_date' => $at('-2 days')]), 'past start, no end date');
		$this->assertSame('scheduled', $lifecycle($future), 'future start');
		$this->assertSame('scheduled', $lifecycle(['start_date' => $at('-1 hour'), 'end_date' => $at('+2 hours')]), 'started, not ended');
		$this->assertSame('scheduled', $lifecycle([]), 'no dates at all');
		$this->assertSame('cancelled', $lifecycle(['status' => 'cancelled'] + $past), 'cancelled in the past');
		$this->assertSame('cancelled', $lifecycle(['status' => 'Canceled'] + $future), 'cancelled in the future');

	}//end testAPastMeetingArrivesClosed()

	/**
	 * A motion's normalised result sets the outcome or the lifecycle, and an
	 * amendement becomes an amendment.
	 *
	 * @return void
	 *
	 * @spec openspec/changes/decidesk-ris-import-go-investigation/specs/decidesk-ris-import-go/spec.md#scenario-a-motion-becomes-a-decision
	 */
	public function testAMotionRecordSetsOutcomeAndLifecycle(): void {
		$mapping = $this->json('mappings/Mapping-OpenBesluitvorming Motion to Decision-v0.0.1.json')['mapping'];
		$twig    = new Environment(new ArrayLoader());
		$render  = fn (string $field, array $payload): string => $twig->createTemplate($mapping[$field])->render(['values' => ['payload' => $payload]]);

		$this->assertSame('motion', $mapping['decisionType']);
		$expected = [
			'aangenomen'  => ['adopted', 'decided'],
			'verworpen'   => ['rejected', 'decided'],
			'ingetrokken' => ['', 'withdrawn'],
			'aangehouden' => ['', 'deliberating'],
			'overig'      => ['', 'decided'],
		];
		foreach ($expected as $result => [$outcome, $lifecycle]) {
			$this->assertSame($outcome, $render('outcome', ['result' => $result]), $result);
			$this->assertSame($lifecycle, $render('lifecycle', ['result' => $result]), $result);
		}

		$this->assertSame('amendment', $render('motionType', ['motion_type' => 'Amendementen']));
		$this->assertSame('motion', $render('motionType', ['motion_type' => 'Moties']));

	}//end testAMotionRecordSetsOutcomeAndLifecycle()

	/**
	 * No vote is imported from OpenBesluitvorming: its vote rows have no date and
	 * no motion, which decidesk's Vote requires, so they are imported by a flow, not a synchronization.
	 *
	 * @return void
	 *
	 * @spec openspec/changes/decidesk-ris-import-go-investigation/specs/decidesk-ris-import-go/spec.md#scenario-a-motion-becomes-a-decision
	 */
	public function testNoVoteIsImportedFromOpenBesluitvorming(): void {
		$this->assertSame([], glob(self::BUNDLE . '/mappings/Mapping-OpenBesluitvorming * to Vote-v*.json'));
		foreach (glob(self::BUNDLE . '/synchronizations/openbesluitvorming-*.json') as $file) {
			$this->assertNotSame('decidesk/vote', $this->json('synchronizations/' . basename($file))['targetId'], basename($file));
		}

	}//end testNoVoteIsImportedFromOpenBesluitvorming()

	/**
	 * No mapping or synchronization is named after GemeenteOplossingen: the
	 * direct GO source stays a disabled placeholder.
	 *
	 * @return void
	 *
	 * @spec openspec/changes/decidesk-ris-import-go-investigation/specs/decidesk-ris-import-go/spec.md#scenario-the-direct-go-source-stays-a-placeholder
	 */
	public function testTheDirectGoSourceStaysAPlaceholder(): void {
		$source = $this->json('sources/go-ris-v1.json');
		$this->assertFalse($source['isEnabled']);
		$this->assertSame('', $source['location']);

		foreach (array_merge(glob(self::BUNDLE . '/mappings/*.json'), glob(self::BUNDLE . '/synchronizations/*.json')) as $file) {
			$this->assertDoesNotMatchRegularExpression('/(^|[^a-z])go-|gemeenteoplossingen/i', basename($file));
			$this->assertNotSame('go-ris-v1', $this->json(str_replace(self::BUNDLE . '/', '', $file))['sourceId'] ?? null);
		}

	}//end testTheDirectGoSourceStaysAPlaceholder()

	/**
	 * Render one whole-output flow mapping of the bundle against a flow item.
	 *
	 * @param string $slug The mapping's slug, its file name.
	 * @param array  $json The flow item's json.
	 *
	 * @return array The rendered output.
	 */
	private function renderFlowMapping(string $slug, array $json): array {
		$template = $this->json(relative: 'mappings/' . $slug . '.json')['mapping']['#'];
		$twig     = new Environment(new ArrayLoader(), ['autoescape' => false]);
		$output   = json_decode($twig->createTemplate($template)->render($json), true);
		$this->assertIsArray(actual: $output, message: $slug . ' does not render JSON');
		return $output;

	}//end renderFlowMapping()

	/**
	 * A recorded OpenBesluitvorming motion with two votes, as GET /api/entities/{id} returns it,
	 * and the decidesk Decision it was imported as.
	 *
	 * @param string $motionId The motion's entity id.
	 * @param string $date     The motion's date.
	 *
	 * @return array The flow item's json.
	 */
	private function recordedMotion(string $motionId, string $date): array {
		return [
			'decision' => [
				'uuid'              => 'decision-' . $motionId,
				'externalReference' => $motionId,
				'subjectRegister'   => 'openbesluitvorming',
				'outcome'           => 'adopted',
				'decisionDate'      => '2025-01-01',
			],
			'motion'   => [
				'motion' => [
					'name'  => 'Motie fietspaden',
					'date'  => $date,
					'votes' => [
						['option' => 'voor', 'voter' => 'person:42', 'voter_name' => 'J. de Vries', 'group' => 'party:1', 'group_name' => 'GroenLinks'],
						['option' => 'tegen', 'voter' => 'person:43', 'voter_name' => 'A. Bakker', 'group' => 'party:2', 'group_name' => 'VVD'],
						['option' => 'afwezig', 'voter' => 'person:44', 'voter_name' => 'K. Smit', 'group_name' => 'CDA'],
					],
				],
			],
		];

	}//end recordedMotion()

	/**
	 * A published vote becomes a Vote with every property decidesk's Vote schema requires,
	 * its member and party, and a round that links the Decision.
	 *
	 * @return void
	 *
	 * @spec openspec/changes/decidesk-ris-import-obv-votes/specs/decidesk-ris-import-obv-votes/spec.md#scenario-a-published-vote-becomes-a-complete-vote
	 */
	public function testAPublishedVoteBecomesACompleteVote(): void {
		$item   = $this->recordedMotion(motionId: 'motion:ibabs:houten:7', date: '2025-04-08T19:30:00+02:00');
		$ballot = $this->renderFlowMapping(slug: 'openbesluitvorming-motion-votes', json: $item);

		$this->assertSame(expected: 2, actual: $ballot['count'], message: 'Only voor and tegen are votes; afwezig is left out.');
		$this->assertSame(
			expected: [
				'voter'       => 'person:42',
				'displayName' => 'J. de Vries',
				'party'       => 'GroenLinks',
				'value'       => 'for',
				'castAt'      => '2025-04-08T17:30:00+00:00',
			],
			actual: $ballot['votes'][0]
		);
		$this->assertSame(expected: 'against', actual: $ballot['votes'][1]['value']);
		$this->assertSame(expected: 'VVD', actual: $ballot['votes'][1]['party']);

		$round = $this->renderFlowMapping(slug: 'openbesluitvorming-motion-voting-round', json: $item);
		$this->assertSame(expected: 'decision-motion:ibabs:houten:7', actual: $round['subjectDecision']);
		$this->assertSame(expected: 'openbesluitvorming:motion:ibabs:houten:7', actual: $round['externalReference']);
		$this->assertSame(
			expected: ['roll-call', false, 1, 1, 'adopted'],
			actual: [$round['votingMethod'], $round['isSecret'], $round['votesFor'], $round['votesAgainst'], $round['result']]
		);

		// The Vote the flow writes: decidesk requires value and castAt; the rest links round and member.
		$schema = json_decode((string)file_get_contents(__DIR__ . '/fixtures/decidesk-vote-schema.json'), true);
		$write  = $this->flowStep(flow: 'openbesluitvorming-motion-votes', id: 'vote-write')['config'];
		foreach ($schema['required'] as $required) {
			$this->assertArrayHasKey(key: $required, array: $write['fields'], message: 'The Vote write sets ' . $required);
		}

		$this->assertSame(expected: '{{vote.value}}', actual: $write['fields']['value']);
		$this->assertSame(expected: '{{vote.castAt}}', actual: $write['fields']['castAt']);
		$this->assertContains(needle: $ballot['votes'][0]['value'], haystack: $schema['properties']['value']['enum']);
		$this->assertNotFalse(condition: \DateTimeImmutable::createFromFormat(\DATE_ATOM, $ballot['votes'][0]['castAt']));
		$this->assertSame(expected: '{{roundWritten.uuid}}', actual: $write['fields']['votingRound']);
		$this->assertSame(expected: '{{member.uuid}}', actual: $write['fields']['participant']);

		$member = $this->flowStep(flow: 'openbesluitvorming-motion-votes', id: 'member-write')['config'];
		$this->assertSame(expected: ['displayName' => '{{vote.displayName}}', 'party' => '{{vote.party}}', 'role' => 'member'], actual: $member['fields']);

	}//end testAPublishedVoteBecomesACompleteVote()

	/**
	 * One member's votes on two motions stay two Votes: each is keyed on its motion's round and the member.
	 *
	 * @return void
	 *
	 * @spec openspec/changes/decidesk-ris-import-obv-votes/specs/decidesk-ris-import-obv-votes/spec.md#scenario-the-same-members-votes-on-two-motions-stay-two-votes
	 */
	public function testTheSameMembersVotesOnTwoMotionsStayTwoVotes(): void {
		$slug   = 'openbesluitvorming-motion-voting-round';
		$first  = $this->renderFlowMapping(slug: $slug, json: $this->recordedMotion(motionId: 'motion:ibabs:houten:7', date: '2025-04-08'));
		$second = $this->renderFlowMapping(slug: $slug, json: $this->recordedMotion(motionId: 'motion:ibabs:houten:8', date: '2025-05-13'));
		$this->assertNotSame(expected: $first['externalReference'], actual: $second['externalReference']);
		$this->assertSame(expected: '2025-05-13T00:00:00+00:00', actual: $second['closedAt']);

		$round = $this->flowStep(flow: 'openbesluitvorming-motion-votes', id: 'round-write')['config'];
		$this->assertSame(expected: [['property' => 'externalReference', 'value' => '{{round.externalReference}}']], actual: $round['match']);
		$this->assertSame(expected: 'upsert', actual: $round['operation']);

		$vote = $this->flowStep(flow: 'openbesluitvorming-motion-votes', id: 'vote-write')['config'];
		$this->assertSame(expected: 'upsert', actual: $vote['operation']);
		$this->assertSame(
			expected: [['property' => 'votingRound', 'value' => '{{roundWritten.uuid}}'], ['property' => 'participant', 'value' => '{{member.uuid}}']],
			actual: $vote['match']
		);

		// A member listed twice on one motion counts once.
		$item = $this->recordedMotion(motionId: 'motion:ibabs:houten:9', date: '2025-05-13');
		$item['motion']['motion']['votes'][] = $item['motion']['motion']['votes'][0];
		$this->assertSame(expected: 2, actual: $this->renderFlowMapping(slug: 'openbesluitvorming-motion-votes', json: $item)['count']);

		// The round's totals count the same rows: the member listed twice, the absent member and a nameless row add nothing.
		$item['motion']['motion']['votes'][] = ['option' => 'tegen', 'voter' => 'person:45', 'voter_name' => ''];
		$round = $this->renderFlowMapping(slug: $slug, json: $item);
		$this->assertSame(expected: 1, actual: $round['votesFor']);
		$this->assertSame(expected: 1, actual: $round['votesAgainst']);

	}//end testTheSameMembersVotesOnTwoMotionsStayTwoVotes()

	/**
	 * The vote flows are complete graphs of known steps whose mappings and sub-flows ship in the bundle,
	 * and a Decision from elsewhere or a motion without votes writes nothing.
	 *
	 * @return void
	 *
	 * @spec openspec/changes/decidesk-ris-import-obv-votes/specs/decidesk-ris-import-obv-votes/spec.md#scenario-a-published-vote-becomes-a-complete-vote
	 */
	public function testTheVoteFlowsAreCompleteGraphs(): void {
		$flows = [];
		foreach (glob(self::BUNDLE . '/flows/*.json') as $file) {
			$flow = $this->json(relative: 'flows/' . basename($file));
			$this->assertSame(expected: basename($file, '.json'), actual: $flow['name']);
			$this->assertFalse(condition: $flow['enabled'], message: 'A shipped flow is off until the instance is wired.');
			$flows[$flow['name']] = $flow;
		}

		$names = array_keys($flows);
		sort($names);
		$this->assertSame(
			expected: ['openbesluitvorming-motion-votes', 'openbesluitvorming-motion-votes-on-create', 'openbesluitvorming-motion-votes-on-outcome'],
			actual: $names
		);
		foreach ($flows as $name => $flow) {
			$ids = array_column($flow['nodes'], 'id');
			foreach ($flow['edges'] as $edge) {
				$this->assertContains(needle: $edge['from'], haystack: $ids, message: $name);
				$this->assertContains(needle: $edge['to'], haystack: $ids, message: $name);
			}

			$this->assertCount(expectedCount: count($ids) - 1, haystack: $flow['edges'], message: $name . ' is one chain');
			foreach ($flow['nodes'] as $node) {
				$this->assertArrayNotHasKey(key: 'onError', array: $node['config'], message: $name);
				if (isset($node['config']['mapping']) === true) {
					$this->assertFileExists(filename: self::BUNDLE . '/mappings/' . $node['config']['mapping'] . '.json');
				}

				if ($node['type'] === 'openregister.sub-flow') {
					$this->assertArrayHasKey(key: $node['config']['flow'], array: $flows);
				}
			}
		}

		$filter = $this->flowStep(flow: 'openbesluitvorming-motion-votes', id: 'imported-motion')['config']['condition'];
		$this->assertSame(
			expected: [['==' => [['var' => 'json.decision.subjectRegister'], 'openbesluitvorming']], ['!!' => [['var' => 'json.decision.externalReference']]]],
			actual: $filter['and']
		);

		$item = $this->recordedMotion(motionId: 'motion:ibabs:houten:10', date: '2025-05-13');
		$item['motion']['motion']['votes'] = [];
		$this->assertSame(expected: 0, actual: $this->renderFlowMapping(slug: 'openbesluitvorming-motion-votes', json: $item)['count']);
		$hasVotes = $this->flowStep(flow: 'openbesluitvorming-motion-votes', id: 'has-votes');
		$this->assertSame(expected: ['>' => [['var' => 'json.ballot.count'], 0]], actual: $hasVotes['config']['condition']);

	}//end testTheVoteFlowsAreCompleteGraphs()

	/**
	 * One step of a flow of the bundle.
	 *
	 * @param string $flow The flow's name.
	 * @param string $id   The step's id.
	 *
	 * @return array The step.
	 */
	private function flowStep(string $flow, string $id): array {
		foreach ($this->json(relative: 'flows/' . $flow . '.json')['nodes'] as $node) {
			if ($node['id'] === $id) {
				return $node;
			}
		}

		$this->fail(message: $flow . ' has no step ' . $id);

	}//end flowStep()
}//end class
