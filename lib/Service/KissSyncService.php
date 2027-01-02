<?php

/**
 * Integriq KISS Sync Service.
 *
 * Core of the kiss-kcc-bridge: resolves the configured KISS
 * (Klantinteractie Servicesysteem) source + provider binding, runs the
 * scheduled PULL of new/changed klantcontacten into `kiss_klantcontact`
 * records (mapping each klantcontact's onderwerpobjecten to a case
 * reference), and serves the PUSH path that lets a sibling app (e.g.
 * procest's ContactMomentService) register a klantcontact in KISS and link
 * it to a case. Mirrors {@see BankfeedSyncService} (cursor-based pull sweep)
 * and {@see PeppolTransmissionService} (provider seam + REST surface).
 *
 * @category Service
 * @package  OCA\Integriq\Service
 *
 * @author    Conduction Development Team <info@conduction.nl>
 * @copyright 2026 Conduction B.V.
 * @license   EUPL-1.2 https://joinup.ec.europa.eu/collection/eupl/eupl-text-eupl-12
 *
 * SPDX-FileCopyrightText: 2026 Conduction B.V. <info@conduction.nl>
 * SPDX-License-Identifier: EUPL-1.2
 *
 * @link https://www.Integriq.nl
 *
 * @spec openspec/specs/kiss-kcc-bridge/spec.md
 */

declare(strict_types=1);

namespace OCA\Integriq\Service;

use DateTime;
use OCA\Integriq\Exception\CallEventNotFoundException;
use OCA\Integriq\Exception\KissProviderException;
use OCA\Integriq\Service\Helper\RegisterSave;
use OCA\Integriq\Service\Kiss\CallEventLog;
use OCA\Integriq\Service\Kiss\KlantinteractiesClient;
use OCA\Integriq\Service\Kiss\KlantinteractiesProviderInterface;
use OCA\Integriq\Service\Kiss\LogKlantinteractiesProvider;
use OCA\Integriq\Service\Security\ActiveSourceLookup;
use OCA\Integriq\Service\Extension\ConnectorExtensionCollector;
use OCA\Integriq\Service\Extension\ExtensionProviders;
use OCA\Integriq\Service\Security\RawSourceResolver;
use OCA\OpenRegister\Db\ObjectEntity;
use OCA\OpenRegister\Service\ObjectService as ORObjectService;
use OCP\IL10N;
use Psr\Log\LoggerInterface;
use Throwable;

/**
 * Drives the KISS klantcontacten pull sync and the push-to-KISS path.
 *
 * @SuppressWarnings(PHPMD.CouplingBetweenObjects)
 * @SuppressWarnings(PHPMD.ExcessiveClassComplexity)
 *
 * @spec openspec/specs/kiss-kcc-bridge/spec.md
 */
class KissSyncService implements KissSyncServiceInterface {

	/**
	 * OpenRegister register slug holding KISS sources and klantcontact records.
	 *
	 * @var string
	 */
	// Frozen on the old id: this is the OpenRegister REGISTER SLUG, not the app id.
	// OpenRegister matches registers by slug; renaming it orphans every stored object.
	public const REGISTER = 'integriq';

	/**
	 * OR schema slug for a KISS source.
	 *
	 * @var string
	 */
	public const SCHEMA_SOURCE = 'source';

	/**
	 * OR schema slug for a kiss_klantcontact record.
	 *
	 * @var string
	 */
	public const SCHEMA_KLANTCONTACT = 'kiss_klantcontact';

	/**
	 * `source.type` value identifying a KISS / Klantinteracties source.
	 *
	 * @var string
	 */
	public const SOURCE_TYPE = 'kiss';

	/**
	 * Default number of klantcontacten pulled per sync sweep (per source).
	 *
	 * @var integer
	 */
	private const DEFAULT_PAGE_SIZE = 100;

	/**
	 * `onderwerpobjectidentificator.codeObjecttype` values treated as a case/zaak link.
	 *
	 * Case-insensitive substring match — see design.md "Mapping
	 * onderwerpobjecten to a case reference" for why a substring match
	 * (rather than an exact enum) is the documented, deliberately tolerant
	 * choice given the unverified live API shape.
	 *
	 * @var string
	 */
	private const CASE_OBJECT_TYPE_MARKER = 'zaak';

	/**
	 * `partijIdentificator.codeSoortObjectId` value identifying a raw BSN,
	 * hashed before storage — consistent with this app's own
	 * `AvgBsnPolicyRule` precedent (see design.md "AVG / BSN handling").
	 *
	 * @var string
	 */
	private const BSN_CODE_SOORT_OBJECT_ID = 'bsn';

	/**
	 * The transports with the extension apps' contributions, once asked for.
	 *
	 * @var list<KlantinteractiesProviderInterface>|null
	 */
	private ?array $allProviders = null;

	/**
	 * Constructor.
	 *
	 * @param ORObjectService $objectService OR object service for source/klantcontact persistence.
	 * @param LogKlantinteractiesProvider $logProvider The sandbox provider binding.
	 * @param KlantinteractiesClient $restProvider The generic REST provider binding.
	 * @param IL10N $l The localization service.
	 * @param LoggerInterface $logger Logger for non-fatal diagnostics.
	 * @param RawSourceResolver $rawSourceResolver Re-resolves the located source raw (ocon#242).
	 * @param CallEventLog $callEvents The call event log a contact moment for a call is recorded from.
	 * @param list<KlantinteractiesProviderInterface> $providers Further transports, each selected by its provider id.
	 * @param ConnectorExtensionCollector|null $extensions Adds the transports installed extension apps contribute, on first use.
	 */
	public function __construct(
		private readonly ORObjectService $objectService,
		private readonly LogKlantinteractiesProvider $logProvider,
		private readonly KlantinteractiesClient $restProvider,
		private readonly IL10N $l,
		private readonly LoggerInterface $logger,
		private readonly RawSourceResolver $rawSourceResolver,
		private readonly CallEventLog $callEvents,
		private readonly array $providers=[],
		private readonly ?ConnectorExtensionCollector $extensions=null,
	) {

	}//end __construct()

	/**
	 * Run one pull sweep over every configured KISS source.
	 *
	 * A source without an active KISS configuration (none configured at all,
	 * or the resolved source is misconfigured) is a clean no-op, never a
	 * thrown exception out of this method — the cron job calls this
	 * unconditionally on every sweep (REQ: pull job no-ops when unconfigured).
	 *
	 * @return integer The total number of klantcontacten upserted across every source in this sweep.
	 *
	 * @spec openspec/specs/kiss-kcc-bridge/spec.md
	 */
	public function pullAll(): int {
		$matches = $this->objectService->findAll(
			config: [
				'filters' => [
					'register' => self::REGISTER,
					'schema' => self::SCHEMA_SOURCE,
					'type' => self::SOURCE_TYPE,
					'isEnabled' => true,
				],
			],
			// Engine read: the hourly KissPullJob runs with nobody signed in, and `source` is admin-only.
			_rbac: false,
			_multitenancy: false
		);
		$results = ($matches['results'] ?? $matches);

		$total = 0;
		foreach ($results as $source) {
			try {
				$outcome = $this->pullSource(source: $source);
				$total += $outcome['processed'];
			} catch (Throwable $exception) {
				$this->logger->warning(
					$this->l->t('KISS pull sweep failed for one source; cursor not advanced'),
					[
						'sourceUuid' => $source->getUuid(),
						'exception' => $exception->getMessage(),
					]
				);
			}
		}//end foreach

		return $total;
	}//end pullAll()

	/**
	 * Pull one source's new/changed klantcontacten and upsert them.
	 *
	 * Per-record isolation: a single malformed/unpersistable klantcontact is
	 * logged and skipped — it does NOT abort the rest of the page and does
	 * NOT block the cursor from advancing (see design.md "Cursor semantics"
	 * for why availability of newer records is favoured over perfect retry
	 * of a persistently failing one).
	 *
	 * @param ObjectEntity $source The KISS source to pull.
	 *
	 * @return array{processed: integer, skipped: integer, cursor: string|null} The sweep outcome.
	 *
	 * @spec openspec/specs/kiss-kcc-bridge/spec.md
	 */
	public function pullSource(ObjectEntity $source): array {
		$data = $source->getObject();
		$configuration = ($data['configuration'] ?? []);
		$provider = $this->resolveProvider(configuration: $configuration);

		$since = ($configuration['cursor']['lastRegistratiedatum'] ?? null);
		$pageSize = (int)($configuration['pageSize'] ?? self::DEFAULT_PAGE_SIZE);
		if ($pageSize < 1) {
			$pageSize = self::DEFAULT_PAGE_SIZE;
		}

		$page = $provider->listCustomerContacts(
			sourceConfiguration: $configuration,
			since: $since,
			pageSize: $pageSize
		);

		$processed = 0;
		$skipped = 0;
		foreach ($page['items'] as $item) {
			try {
				$this->upsertCustomerContact(item: $item, direction: 'pulled', sourceApp: null);
				$processed++;
			} catch (Throwable $exception) {
				$skipped++;
				$this->logger->warning(
					$this->l->t('One klantcontact failed to persist; skipped, sweep continues'),
					[
						'kissId' => ($item['uuid'] ?? null),
						'exception' => $exception->getMessage(),
					]
				);
			}
		}//end foreach

		$nextCursor = $page['nextCursor'];
		if ($nextCursor !== null) {
			// Cursor advances to the latest source-side registratiedatum seen
			// in this page REGARDLESS of individual persist failures — a page
			// that is mostly successful must not be re-pulled in full on the
			// next sweep. See design.md "Cursor semantics".
			$configuration['cursor'] = [
				'lastRegistratiedatum' => $nextCursor,
				'lastSyncAt' => (new DateTime())->format('c'),
			];
			$data['configuration'] = $configuration;

			$this->objectService->saveObject(
				object: $data,
				options: RegisterSave::options(register: self::REGISTER, schema: self::SCHEMA_SOURCE, uuid: $source->getUuid()),
				_rbac: false
			);
		}

		return ['processed' => $processed, 'skipped' => $skipped, 'cursor' => $nextCursor];
	}//end pullSource()

	/**
	 * Register a klantcontact in KISS on behalf of a sibling app and link it
	 * to a case (onderwerpobject), persisting a local mirror record.
	 *
	 * @param array $input The push payload: `onderwerp`, `kanaal`, `tekst`, `plaatsgevondenOp`,
	 *                     `indicatieContactGelukt`, `taal`, `betrokkene` (optional),
	 *                     `sourceApp`, `caseReference` (optional), `caseObjectType` (optional,
	 *                     default `zaak`), `callId` and `callSourceId` (optional: record
	 *                     the contact moment for that ended CTI call).
	 *
	 * @return array{id: string, localUuid: string} The KISS-assigned klantcontact id and local record uuid.
	 *
	 * @throws KissProviderException When no active KISS source is configured, or KISS rejects the request.
	 * @throws CallEventNotFoundException When `callId` names no single ended call.
	 *
	 * @spec openspec/specs/kiss-kcc-bridge/spec.md
	 * @spec openspec/changes/archive/2026-11-24-kcc-cti-adapter/specs/kiss-kcc-bridge/spec.md#requirement-a-contact-moment-is-written-only-when-the-agent-asks-req-007
	 */
	public function pushCustomerContact(array $input): array {
		// A contact moment for a call: refused before anything reaches KISS
		// when the call has not ended, and answered with the first contact
		// moment when the agent's panel posts it twice.
		$call = null;
		if ((string) ($input['callId'] ?? '') !== '') {
			$call = $this->callEvents->findEnded(
				callId: (string) $input['callId'],
				sourceId: (string) ($input['callSourceId'] ?? '')
			);
			$recorded = $this->findByCall(call: $call);
			if ($recorded !== null) {
				return ['id' => (string) ($recorded->getObject()['kissId'] ?? ''), 'localUuid' => (string) $recorded->getUuid()];
			}

			$input = $this->callInput(input: $input, call: $call);
		}

		$source = $this->resolveActiveSource();
		$configuration = ($source->getObject()['configuration'] ?? []);
		$provider = $this->resolveProvider(configuration: $configuration);

		$payload = $this->wirePayload(input: $input);
		$kissId = $provider->createCustomerContact(sourceConfiguration: $configuration, payload: $payload);

		$onderwerpobjecten = $this->caseObjects(input: $input);
		foreach ($onderwerpobjecten as $onderwerpobject) {
			$provider->linkOnderwerpobject(
				sourceConfiguration: $configuration,
				customerContactId: $kissId,
				caseReference: $onderwerpobject['onderwerpobjectidentificator']['objectId'],
				caseObjectType: $onderwerpobject['onderwerpobjectidentificator']['codeObjecttype']
			);
		}

		$sourceApp = null;
		if (isset($input['sourceApp']) === true) {
			$sourceApp = (string)$input['sourceApp'];
		}

		$item = $this->mirrorItem(payload: $payload, involvedParty: ($input['involvedParty'] ?? null));
		$item['uuid'] = $kissId;
		$item['onderwerpobjecten'] = $onderwerpobjecten;
		$item += $this->callFields(call: $call);

		$saved = $this->upsertCustomerContact(item: $item, direction: 'pushed', sourceApp: $sourceApp);

		return ['id' => $kissId, 'localUuid' => $saved->getUuid()];
	}//end pushCustomerContact()

	/**
	 * The JSON body of POST /klantcontacten for a push payload.
	 *
	 * @param array $input The push payload.
	 *
	 * @return array The klantcontact in wire shape.
	 *
	 * @spec openspec/specs/kiss-kcc-bridge/spec.md
	 */
	private function wirePayload(array $input): array {
		// WIRE SHAPE, not internal shape. KlantinteractiesClient posts this array
		// verbatim as the JSON body of POST /klantcontacten — there is no mapping
		// layer behind it — so these keys ARE the VNG Klantinteracties field
		// names. They are the stated exemption to the English-only rule, and this
		// is the adapter boundary where the exemption applies.
		//
		// The vocabulary pass had translated four of them (`kanaal` -> `channel`,
		// `taal` -> `language`, `plaatsgevondenOp` -> `occurredOn`,
		// `indicatieContactGelukt` -> `indication...`), which silently sends field
		// names the API does not define. `onderwerp` and `tekst` happened to
		// survive, so the payload was half wire, half invention.
		$payload = [
			'onderwerp' => (string)($input['subject'] ?? $input['onderwerp'] ?? ''),
			'kanaal' => (string)($input['channel'] ?? ''),
			'tekst' => (string)($input['text'] ?? $input['tekst'] ?? ''),
			'plaatsgevondenOp' => (string)($input['occurredOn'] ?? (new DateTime())->format('c')),
			'indicatieContactGelukt' => (bool)($input['indicationContactSucceeded'] ?? true),
			'taal' => (string)($input['language'] ?? 'nl'),
		];

		$involvedParty = ($input['involvedParty'] ?? null);
		if (is_array($involvedParty) === true && $involvedParty !== []) {
			$payload['involvedParty'] = $involvedParty;
		}

		return $payload;

	}//end wirePayload()

	/**
	 * The onderwerpobjecten a push links: the case it names, if any.
	 *
	 * @param array $input The push payload.
	 *
	 * @return array<int, array{onderwerpobjectidentificator: array{objectId: string, codeObjecttype: string}}>
	 *
	 * @spec openspec/specs/kiss-kcc-bridge/spec.md
	 */
	private function caseObjects(array $input): array {
		$caseReference = (string)($input['caseReference'] ?? '');
		if ($caseReference === '') {
			return [];
		}

		return [
			[
				'onderwerpobjectidentificator' => [
					'objectId' => $caseReference,
					'codeObjecttype' => (string)($input['caseObjectType'] ?? KlantinteractiesClient::DEFAULT_CASE_OBJECT_TYPE),
				],
			],
		];

	}//end caseObjects()

	/**
	 * The local mirror item of a pushed klantcontact, without its KISS id,
	 * onderwerpobjecten and call fields.
	 *
	 * @param array $payload       The klantcontact in wire shape.
	 * @param mixed $involvedParty The involved party the push named, if any.
	 *
	 * @return array The mirror item in wire shape.
	 *
	 * @spec openspec/specs/kiss-kcc-bridge/spec.md
	 */
	private function mirrorItem(array $payload, mixed $involvedParty): array {
		// $payload is WIRE shape, and upsertCustomerContact() reads wire names, so
		// the mirror item built here has to speak the same language — `betrokkenen`,
		// not `involvedParties`, or the locally mirrored push loses its parties
		// while the pulled copy of the same contact keeps them.
		$item = $payload;
		unset($item['involvedParty']);
		$item['registratiedatum'] = (new DateTime())->format('c');
		$item['betrokkenen'] = $this->partiesOf(involvedParty: $involvedParty);

		return $item;

	}//end mirrorItem()

	/**
	 * The `betrokkenen` list of a mirror item: the one involved party, or none.
	 *
	 * @param mixed $involvedParty The party, or null.
	 *
	 * @return array<int, mixed> The list.
	 */
	private function partiesOf(mixed $involvedParty): array {
		if ($involvedParty === null) {
			return [];
		}

		return [$involvedParty];

	}//end partiesOf()

	/**
	 * The call fields of a contact moment recorded from a call.
	 *
	 * Not wire fields: the Klantinteracties klantcontact has no duration, so
	 * these live on the local mirror only.
	 *
	 * @param array|null $call The ended call event, or null for a push without a call.
	 *
	 * @return array The call fields, empty without a call.
	 *
	 * @spec openspec/changes/archive/2026-11-24-kcc-cti-adapter/specs/kiss-kcc-bridge/spec.md#requirement-a-contact-moment-is-written-only-when-the-agent-asks-req-007
	 */
	private function callFields(?array $call): array {
		if ($call === null) {
			return [];
		}

		return [
			'callId' => (string) $call['callId'],
			'callSourceId' => (string) $call['sourceId'],
			'durationSeconds' => max(0, (int) ($call['durationSeconds'] ?? 0)),
		];

	}//end callFields()

	/**
	 * The push input for a contact moment recorded from a call.
	 *
	 * A call is recorded on the phone channel, whatever the panel posted, and
	 * took place when the PBX says, unless the panel says otherwise.
	 *
	 * @param array $input The push payload.
	 * @param array $call  The ended call event.
	 *
	 * @return array The push payload for that call.
	 *
	 * @spec openspec/changes/archive/2026-11-24-kcc-cti-adapter/specs/kiss-kcc-bridge/spec.md#requirement-a-contact-moment-is-written-only-when-the-agent-asks-req-007
	 */
	private function callInput(array $input, array $call): array {
		$input['channel'] = 'telefoon';
		unset($input['kanaal']);
		if ((string) ($input['occurredOn'] ?? '') === '' && (string) ($call['at'] ?? '') !== '') {
			$input['occurredOn'] = (string) $call['at'];
		}

		return $input;

	}//end callInput()

	/**
	 * The contact moment already recorded for a call, if any.
	 *
	 * @param array $call The ended call event.
	 *
	 * @return ObjectEntity|null The local mirror, or null.
	 *
	 * @spec openspec/changes/archive/2026-11-24-kcc-cti-adapter/specs/kiss-kcc-bridge/spec.md#requirement-a-contact-moment-is-written-only-when-the-agent-asks-req-007
	 */
	private function findByCall(array $call): ?ObjectEntity {
		$matches = $this->objectService->findAll(
			config: [
				'filters' => [
					'register' => self::REGISTER,
					'schema' => self::SCHEMA_KLANTCONTACT,
					'callId' => (string) $call['callId'],
					'callSourceId' => (string) $call['sourceId'],
				],
				'limit' => 1,
			]
		);
		$results = ($matches['results'] ?? $matches);
		foreach ((array) $results as $result) {
			$object = $result->getObject();
			if ((string) ($object['callId'] ?? '') === (string) $call['callId']
				&& (string) ($object['callSourceId'] ?? '') === (string) $call['sourceId']
			) {
				return $result;
			}
		}

		return null;

	}//end findByCall()

	/**
	 * Resolve the single active KISS source (`type=kiss`, `isEnabled=true`).
	 *
	 * @return ObjectEntity The resolved source.
	 *
	 * @throws KissProviderException When no active KISS source is configured.
	 *
	 * @spec openspec/specs/kiss-kcc-bridge/spec.md
	 */
	public function resolveActiveSource(): ObjectEntity {
		$lookup = new ActiveSourceLookup(objectService: $this->objectService, rawSourceResolver: $this->rawSourceResolver);
		$source = $lookup->first(sourceType: self::SOURCE_TYPE);
		if ($source === null) {
			throw new KissProviderException(
				message: 'No active KISS source is configured (register "openconnector", schema "source", '
					. 'type "kiss", isEnabled=true). Configure one before using the KISS bridge.'
			);
		}

		return $source;
	}//end resolveActiveSource()

	/**
	 * Select the provider binding named by `configuration.provider` (default `log`).
	 *
	 * @param array $configuration The KISS source's `configuration` object.
	 *
	 * @return KlantinteractiesProviderInterface The resolved provider binding.
	 *
	 * @spec openspec/specs/kiss-kcc-bridge/spec.md
	 */
	public function resolveProvider(array $configuration): KlantinteractiesProviderInterface {
		$provider = ($configuration['provider'] ?? 'log');
		if ($provider === 'rest') {
			return $this->restProvider;
		}

		// A new transport is added by registering it, without a change here; an unknown id falls back to log.
		foreach ($this->allProviders() as $candidate) {
			if ($candidate->getProviderId() === $provider) {
				return $candidate;
			}
		}

		return $this->logProvider;
	}//end resolveProvider()

	/**
	 * The transports of this service followed by those extension apps contributed, asked for once.
	 *
	 * @return list<KlantinteractiesProviderInterface>
	 */
	private function allProviders(): array {
		if ($this->extensions === null) {
			return $this->providers;
		}

		if ($this->allProviders === null) {
			$this->allProviders = ExtensionProviders::merge(
				providers: $this->providers,
				builtInIds: ['log', 'rest'],
				contributions: $this->extensions->collect()->getKlantinteractiesProviders(),
				seam: ConnectorExtensionCollector::SEAM_KLANTINTERACTIES,
				extensions: $this->extensions
			);
		}

		return $this->allProviders;
	}//end allProviders()

	/**
	 * Upsert a `kiss_klantcontact` record keyed by the KISS `uuid` — a
	 * redelivered/re-pulled klantcontact updates the existing local record
	 * in place (idempotent "new or changed" semantics) rather than
	 * duplicating it.
	 *
	 * @param array $item The raw klantcontact item (KISS shape: `uuid`, `onderwerp`, `kanaal`,
	 *                    `tekst`, `registratiedatum`, `betrokkenen`, `onderwerpobjecten`, ...).
	 * @param string $direction Either `pulled` (from KISS) or `pushed` (to KISS, mirrored locally).
	 * @param string|null $sourceApp The producing sibling app slug (push path only).
	 *
	 * @return ObjectEntity The saved local record.
	 *
	 * @spec openspec/specs/kiss-kcc-bridge/spec.md
	 */
	private function upsertCustomerContact(array $item, string $direction, ?string $sourceApp): ObjectEntity {
		$kissId = (string)($item['uuid'] ?? '');
		if ($kissId === '') {
			throw new KissProviderException(message: 'A klantcontact item without a `uuid` cannot be persisted.');
		}

		$onderwerpobjecten = (array)($item['onderwerpobjecten'] ?? []);
		$caseMapping = $this->extractCaseReference(onderwerpobjecten: $onderwerpobjecten);

		// KEYS are the local schema's property names, English after the vocabulary
		// pass. The $item SUBSCRIPTS are the VNG Klantinteracties field names as
		// they arrive on the wire, and are the stated exemption — this is the
		// adapter boundary, so the translation happens here and nowhere else.
		//
		// Both sides had been renamed together, so the reads asked KISS for
		// `channel`, `taal` as `language`, `plaatsgevondenOp` as `occurredOn` and
		// so on. Every one of those misses, and each miss is defaulted rather than
		// raised — a pulled klantcontact would have persisted with an empty
		// channel, empty language, empty timestamp and no betrokkenen, silently.
		$record = [
			'kissId' => $kissId,
			'number' => (string)($item['nummer'] ?? ''),
			'channel' => (string)($item['kanaal'] ?? ''),
			'onderwerp' => (string)($item['onderwerp'] ?? ''),
			'tekst' => (string)($item['tekst'] ?? ''),
			'indicationContactSucceeded' => (bool)($item['indicatieContactGelukt'] ?? true),
			'language' => (string)($item['taal'] ?? ''),
			'occurredOn' => (string)($item['plaatsgevondenOp'] ?? ''),
			'registratiedatum' => (string)($item['registratiedatum'] ?? ''),
			'involvedParties' => $this->redactBsnIdentifiers(involvedParties: (array)($item['betrokkenen'] ?? [])),
			'onderwerpobjecten' => $onderwerpobjecten,
			'caseReference' => $caseMapping['reference'],
			'caseObjectType' => $caseMapping['objectType'],
			'direction' => $direction,
			'sourceApp' => $sourceApp,
			'syncedAt' => (new DateTime())->format('c'),
		];
		foreach (['callId', 'callSourceId', 'durationSeconds'] as $callField) {
			if (array_key_exists($callField, $item) === true) {
				$record[$callField] = $item[$callField];
			}
		}

		$existing = $this->findByKissId(kissId: $kissId);
		if ($existing !== null) {
			return $this->objectService->saveObject(
				object: $record,
				options: RegisterSave::options(register: self::REGISTER, schema: self::SCHEMA_KLANTCONTACT, uuid: $existing->getUuid()),
				_rbac: false
			);
		}

		// System write: the pull job has no user, and the agent who pushes holds kiss.push, not admin
		// (99-kiss-klantcontact-lockdown.json).
		return $this->objectService->saveObject(
			object: $record,
			options: RegisterSave::options(register: self::REGISTER, schema: self::SCHEMA_KLANTCONTACT),
			_rbac: false
		);

	}//end upsertKlantcontact()

	/**
	 * Find an existing local `kiss_klantcontact` record by its KISS `kissId`.
	 *
	 * @param string $kissId The KISS-assigned klantcontact id.
	 *
	 * @return ObjectEntity|null The existing record, or null when none matches.
	 */
	private function findByKissId(string $kissId): ?ObjectEntity {
		$matches = $this->objectService->findAll(
			config: ['filters' => [ 'register' => self::REGISTER, 'schema' => self::SCHEMA_KLANTCONTACT, 'kissId' => $kissId, ], 'limit' => 1],
			_rbac: false,
			_multitenancy: false
		);
		$results = ($matches['results'] ?? $matches);

		if (empty($results) === true) {
			return null;
		}

		return $results[0];
	}//end findByKissId()

	/**
	 * Extract a bare case UUID/identificatie from a klantcontact's expanded
	 * onderwerpobjecten — the first entry whose `codeObjecttype` matches the
	 * case/zaak marker (case-insensitive substring, see design.md).
	 *
	 * @param array $onderwerpobjecten The expanded onderwerpobjecten array (may be empty).
	 *
	 * @return array{reference: string|null, objectType: string|null} The extracted
	 *                                                                mapping, both null when no onderwerpobject is present or none matches
	 *                                                                the case/zaak marker (a "foreign" onderwerpobjectidentificator — e.g.
	 *                                                                linking to a different object type — is left unmapped, not
	 *                                                                misattributed as a case).
	 *
	 * @spec openspec/specs/kiss-kcc-bridge/spec.md
	 */
	private function extractCaseReference(array $onderwerpobjecten): array {
		foreach ($onderwerpobjecten as $onderwerpobject) {
			$identificator = (array)($onderwerpobject['onderwerpobjectidentificator'] ?? []);
			$objectId = (string)($identificator['objectId'] ?? '');
			$codeObjecttype = (string)($identificator['codeObjecttype'] ?? '');

			if ($objectId === '' || $codeObjecttype === '') {
				continue;
			}

			if (str_contains(strtolower($codeObjecttype), self::CASE_OBJECT_TYPE_MARKER) === true) {
				return ['reference' => $objectId, 'objectType' => $codeObjecttype];
			}
		}

		return ['reference' => null, 'objectType' => null];
	}//end extractCaseReference()

	/**
	 * Hash any raw BSN found in a betrokkenen array's `partijIdentificator`
	 * before storage — consistent with this app's `AvgBsnPolicyRule`
	 * precedent (never persist a raw citizen service number).
	 *
	 * @param array $involvedParties The raw betrokkenen array (KISS shape).
	 *
	 * @return array The betrokkenen array with any `bsn`-typed identifier value SHA-256-hashed.
	 *
	 * @spec openspec/specs/kiss-kcc-bridge/spec.md
	 */
	private function redactBsnIdentifiers(array $involvedParties): array {
		foreach ($involvedParties as $index => $involvedParty) {
			$identificator = ($involvedParty['partijIdentificator'] ?? null);
			if (is_array($identificator) === false) {
				continue;
			}

			$code = strtolower((string)($identificator['codeSoortObjectId'] ?? ''));
			$value = (string)($identificator['objectId'] ?? '');
			if ($code === self::BSN_CODE_SOORT_OBJECT_ID && $value !== '') {
				$identificator['objectId'] = hash('sha256', $value);
				$involvedParties[$index]['partijIdentificator'] = $identificator;
			}
		}

		return $involvedParties;
	}//end redactBsnIdentifiers()
}//end class
