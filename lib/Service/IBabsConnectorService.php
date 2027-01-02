<?php

/**
 * Integriq iBabs Connector Service
 *
 * Service for bidirectional integration with the iBabs raadsinformatiesysteem.
 * Pushes collegevoorstellen to iBabs and retrieves besluiten and besluitenlijsten.
 *
 * @category Service
 * @package  OCA\Integriq\Service
 *
 * @author    Conduction Development Team <info@conduction.nl>
 * @copyright 2026 Conduction B.V.
 * @license   EUPL-1.2 https://joinup.ec.europa.eu/collection/eupl/eupl-text-eupl-12
 *
 * @link https://conduction.nl
 *
 * @spec openspec/changes/archive/2026-06-14-ibabs-notubiz-connector/tasks.md#task-1
 *
 * SPDX-FileCopyrightText: 2026 Conduction B.V. <info@conduction.nl>
 * SPDX-License-Identifier: EUPL-1.2
 */

declare(strict_types=1);

namespace OCA\Integriq\Service;

use DateTime;
use InvalidArgumentException;
use OCA\OpenRegister\Db\ObjectEntity;
use OCP\Files\IRootFolder;
use Psr\Log\LoggerInterface;

/**
 * Service for iBabs RIS integration.
 *
 * Handles document push (voorstellen, bijlagen), agendapunt creation,
 * and besluit/besluitenlijst retrieval via the iBabs REST API.
 *
 * @spec openspec/changes/archive/2026-06-14-ibabs-notubiz-connector/tasks.md#task-1
 */
class IBabsConnectorService implements IBabsConnectorServiceInterface {

	/**
	 * IBabs REST API base path for organisations.
	 *
	 * @var string
	 */
	private const API_BASE = '/api/v1/organisations';

	/**
	 * Besluit status map from iBabs to Procest.
	 *
	 * @var array<string,string>
	 */
	private const BESLUIT_STATUS_MAP = [
		'aangenomen' => 'Besluit: aangenomen',
		'verworpen' => 'Besluit: verworpen',
		'aangehouden' => 'Besluit: aangehouden',
		'doorgeschoven' => 'Besluit: doorgeschoven',
	];

	/**
	 * IBabsConnectorService constructor.
	 *
	 * @param CallServiceInterface $callService The call service for API requests.
	 * @param LoggerInterface $logger Logger for error handling.
	 * @param IRootFolder $rootFolder Nextcloud root folder for file storage.
	 * @param ProposalDocuments $documents Reads the voorstel and bijlagen, converting a DOCX voorstel to PDF.
	 *
	 * @spec openspec/changes/archive/2026-06-14-ibabs-notubiz-connector/tasks.md#task-1
	 */
	public function __construct(
		private readonly CallServiceInterface $callService,
		private readonly LoggerInterface $logger,
		private readonly IRootFolder $rootFolder,
		private readonly ProposalDocuments $documents,
	) {

	}//end __construct()

	/**
	 * The iBabs organisation id configured on the source, if any.
	 *
	 * @param ObjectEntity $source The iBabs source.
	 *
	 * @return mixed The `organisatieId` configuration value, or null when it is not configured.
	 *
	 * @spec openspec/changes/archive/2026-06-14-ibabs-notubiz-connector/tasks.md#task-1
	 */
	private function organisationId(ObjectEntity $source): mixed {
		return ((new CallLogReader())->sourceConfig(source: $source)['organisatieId'] ?? null);
	}//end organisationId()

	/**
	 * A failed call's result, before the call adds its null id.
	 *
	 * @param string $message The failure message.
	 *
	 * @return array{success: false, message: string}
	 *
	 * @spec openspec/changes/archive/2026-06-14-ibabs-notubiz-connector/tasks.md#task-1
	 */
	private function failure(string $message): array {
		return [
			'success' => false,
			'message' => $message,
		];
	}//end failure()

	/**
	 * The id iBabs gave a created resource: `id`, else the alternate key.
	 *
	 * @param ObjectEntity $callLog      The call log of the create request.
	 * @param string       $alternateKey The body key read when `id` is absent.
	 *
	 * @return mixed The id, or null when the body is no object or names none.
	 *
	 * @spec openspec/changes/archive/2026-06-14-ibabs-notubiz-connector/tasks.md#task-1
	 */
	private function responseId(ObjectEntity $callLog, string $alternateKey): mixed {
		$body = (new CallLogReader())->responseBody(callLog: $callLog);
		if (is_array($body) === false) {
			return null;
		}

		return ($body['id'] ?? $body[$alternateKey] ?? null);
	}//end responseId()

	/**
	 * GET an iBabs endpoint through the source.
	 *
	 * @param ObjectEntity $source   The iBabs source.
	 * @param string       $endpoint The endpoint path.
	 *
	 * @return ObjectEntity The call log.
	 *
	 * @spec openspec/changes/archive/2026-06-14-ibabs-notubiz-connector/tasks.md#task-1
	 */
	private function fetch(ObjectEntity $source, string $endpoint): ObjectEntity {
		return $this->callService->call(
			source: $source,
			endpoint: $endpoint,
			method: 'GET'
		);

	}//end fetch()

	/**
	 * Test the connection to an iBabs API source.
	 *
	 * Makes a lightweight GET request to list vergaderingen to verify connectivity.
	 *
	 * @param ObjectEntity $source The iBabs source configuration.
	 *
	 * @return array{success: bool, message: string} Result with success flag and message.
	 *
	 * @spec openspec/changes/archive/2026-06-14-ibabs-notubiz-connector/tasks.md#task-1
	 */
	public function testConnection(ObjectEntity $source): array {
		$organisationId = $this->organisationId(source: $source);
		if ($organisationId === null) {
			return [
				'success' => false,
				'message' => 'Organisation ID not configured',
			];
		}

		try {
			$endpoint = self::API_BASE . '/' . $organisationId . '/vergaderingen';
			$callLog = $this->fetch(source: $source, endpoint: $endpoint);

			$statusCode = (new CallLogReader())->statusCode(callLog: $callLog);
			if ($statusCode === 200) {
				return [
					'success' => true,
					'message' => 'Connection successful',
				];
			}

			if ($statusCode === 401) {
				return [
					'success' => false,
					'message' => 'Invalid API key (HTTP 401)',
				];
			}

			return [
				'success' => false,
				'message' => 'API returned status ' . $statusCode,
			];
		} catch (\Exception $e) {
			$this->logger->warning('iBabs connection test failed', ['exception' => $e->getMessage()]);
			return [
				'success' => false,
				'message' => 'Connection failed: ' . $e->getMessage(),
			];
		}//end try

	}//end testConnection()

	/**
	 * Push a collegevoorstel document to iBabs.
	 *
	 * Creates the vergaderstuk from the metadata, then uploads the voorstel
	 * document (a DOCX is converted to PDF first) and each bijlage to it.
	 * The documents are read before anything is sent, so an unreadable
	 * document leaves iBabs untouched.
	 *
	 * @param ObjectEntity $source The iBabs source configuration.
	 * @param array $proposal The voorstel data including document and metadata.
	 *                        Expected keys: onderwerp, portefeuillehouder, zaaktype,
	 *                        geheimhouding (bool), document ({fileId} or {name, content}),
	 *                        bijlagen (array of {fileId} or {name, content}).
	 *
	 * @return array{success: bool, message: string, vergaderstukId: mixed, uploaded: list<string>} Upload result.
	 *
	 * @spec openspec/changes/archive/2026-06-14-ibabs-notubiz-connector/tasks.md#task-2
	 * @spec openspec/specs/ibabs-notubiz-connector/spec.md#scenario-upload-bijlagen-linked-to-vergaderstuk
	 * @spec openspec/specs/ibabs-notubiz-connector/spec.md#scenario-convert-docx-to-pdf-before-push
	 */
	public function pushProposal(ObjectEntity $source, array $proposal): array {
		$files = $this->readProposalFiles(proposal: $proposal);
		if (is_string($files) === true) {
			return $this->pushFailure(message: 'Push failed: ' . $files);
		}

		$created = $this->createDocument(source: $source, proposal: $proposal);
		if ($created['success'] === false || $files === []) {
			return $created;
		}

		return $this->uploadFiles(
			target: $this->attachmentTarget(source: $source, created: $created),
			files: $files
		);

	}//end pushProposal()

	/**
	 * A failed push's result: no vergaderstuk, nothing uploaded.
	 *
	 * @param string $message The failure message.
	 *
	 * @return array{success: false, message: string, vergaderstukId: null, uploaded: list<string>}
	 *
	 * @spec openspec/changes/archive/2026-06-14-ibabs-notubiz-connector/tasks.md#task-2
	 */
	private function pushFailure(string $message): array {
		return $this->failure(message: $message) + [
			'vergaderstukId' => null,
			'uploaded' => [],
		];

	}//end pushFailure()

	/**
	 * The iBabs documents endpoint of the source's organisation.
	 *
	 * @param ObjectEntity $source The iBabs source.
	 *
	 * @return string
	 *
	 * @spec openspec/changes/archive/2026-06-14-ibabs-notubiz-connector/tasks.md#task-2
	 */
	private function documentsPath(ObjectEntity $source): string {
		return self::API_BASE . '/' . $this->organisationId(source: $source) . '/documents';

	}//end documentsPath()

	/**
	 * The vergaderstuk metadata iBabs receives for a proposal.
	 *
	 * @param array $proposal The voorstel data.
	 *
	 * @return array{onderwerp: mixed, portefeuillehouder: mixed, zaaktype: mixed, vertrouwelijk: bool}
	 *
	 * @spec openspec/specs/ibabs-notubiz-connector/spec.md#scenario-mark-geheimhouding-documents-as-vertrouwelijk
	 */
	private function proposalMetadata(array $proposal): array {
		return [
			'onderwerp' => $proposal['onderwerp'] ?? '',
			'portefeuillehouder' => $proposal['portefeuillehouder'] ?? '',
			'zaaktype' => $proposal['zaaktype'] ?? '',
			'vertrouwelijk' => (bool)($proposal['geheimhouding'] ?? false),
		];

	}//end proposalMetadata()

	/**
	 * Create the vergaderstuk in iBabs from the proposal's metadata.
	 *
	 * @param ObjectEntity $source   The iBabs source.
	 * @param array        $proposal The voorstel data.
	 *
	 * @return array{success: bool, message: string, vergaderstukId: mixed, uploaded: list<string>}
	 *
	 * @spec openspec/changes/archive/2026-06-14-ibabs-notubiz-connector/tasks.md#task-2
	 */
	private function createDocument(ObjectEntity $source, array $proposal): array {
		$organisationId = $this->organisationId(source: $source);
		if ($organisationId === null) {
			return $this->pushFailure(message: 'Organisation ID not configured');
		}

		$json = $this->proposalMetadata(proposal: $proposal);
		$this->logger->info('iBabs: Pushing voorstel', ['onderwerp' => $json['onderwerp'], 'organisatieId' => $organisationId]);
		try {
			$callLog = $this->callService->call(source: $source, endpoint: $this->documentsPath(source: $source), method: 'POST', config: ['json' => $json]);
		} catch (\Exception $e) {
			$this->logger->error('iBabs: voorstel push exception', ['exception' => $e->getMessage()]);
			return $this->pushFailure(message: 'Push failed: ' . $e->getMessage());
		}

		return $this->createdResult(callLog: $callLog, onderwerp: $json['onderwerp']);

	}//end createDocument()

	/**
	 * The result of the vergaderstuk create call.
	 *
	 * @param ObjectEntity $callLog   The call log of the create request.
	 * @param mixed        $onderwerp The proposal's onderwerp, for the log.
	 *
	 * @return array{success: bool, message: string, vergaderstukId: mixed, uploaded: list<string>}
	 *
	 * @spec openspec/changes/archive/2026-06-14-ibabs-notubiz-connector/tasks.md#task-2
	 */
	private function createdResult(ObjectEntity $callLog, mixed $onderwerp): array {
		$statusCode = (new CallLogReader())->statusCode(callLog: $callLog);
		if ($this->isSuccess(statusCode: $statusCode) === false) {
			$this->logger->error('iBabs: voorstel push failed', ['status' => $statusCode, 'onderwerp' => $onderwerp]);
			return $this->pushFailure(message: $this->pushFailureMessage(statusCode: $statusCode));
		}

		return [
			'success' => true,
			'message' => 'Voorstel pushed successfully',
			'vergaderstukId' => $this->responseId(callLog: $callLog, alternateKey: 'documentId'),
			'uploaded' => [],
		];

	}//end createdResult()

	/**
	 * Whether an HTTP status is a 2xx success.
	 *
	 * @param integer $statusCode The status.
	 *
	 * @return bool
	 *
	 * @spec openspec/changes/archive/2026-06-14-ibabs-notubiz-connector/tasks.md#task-2
	 */
	private function isSuccess(int $statusCode): bool {
		return $statusCode >= 200 && $statusCode < 300;

	}//end isSuccess()

	/**
	 * The proposal's files, or the reason they could not be read.
	 *
	 * @param array $proposal The voorstel data.
	 *
	 * @return list<array{name: string, content: string, type: string}>|string The files, or the failure message.
	 *
	 * @spec openspec/specs/ibabs-notubiz-connector/spec.md#scenario-convert-docx-to-pdf-before-push
	 */
	private function readProposalFiles(array $proposal): array|string {
		try {
			return $this->proposalFiles(proposal: $proposal);
		} catch (\Exception $e) {
			$this->logger->error('iBabs: voorstel documents unreadable', ['exception' => $e->getMessage()]);
			return $e->getMessage();
		}

	}//end readProposalFiles()

	/**
	 * The files a proposal uploads: the voorstel document as PDF, then the bijlagen.
	 *
	 * @param array $proposal The voorstel data.
	 *
	 * @return list<array{name: string, content: string, type: string}> The files, in upload order.
	 *
	 * @throws InvalidArgumentException When a document entry is unusable.
	 * @throws \RuntimeException         When the DOCX voorstel cannot be converted.
	 *
	 * @spec openspec/specs/ibabs-notubiz-connector/spec.md#scenario-upload-bijlagen-linked-to-vergaderstuk
	 */
	private function proposalFiles(array $proposal): array {
		$files = [];
		if (isset($proposal['document']) === true) {
			$files[] = $this->documents->read(entry: $proposal['document'], asPdf: true) + ['type' => 'voorstel'];
		}

		$attachments = $proposal['bijlagen'] ?? [];
		if (is_array($attachments) === false) {
			throw new InvalidArgumentException('bijlagen must be a list of documents');
		}

		foreach ($attachments as $attachment) {
			$files[] = $this->documents->read(entry: $attachment, asPdf: false) + ['type' => 'bijlage'];
		}

		return $files;

	}//end proposalFiles()

	/**
	 * Where the created vergaderstuk takes its attachments.
	 *
	 * @param ObjectEntity                                                                 $source  The iBabs source.
	 * @param array{success: bool, message: string, vergaderstukId: mixed, uploaded: list<string>} $created The create result.
	 *
	 * @return IBabsAttachmentTarget The target; its endpoint is null when iBabs named no vergaderstuk.
	 *
	 * @spec openspec/specs/ibabs-notubiz-connector/spec.md#scenario-upload-bijlagen-linked-to-vergaderstuk
	 */
	private function attachmentTarget(ObjectEntity $source, array $created): IBabsAttachmentTarget {
		$vergaderstukId = $created['vergaderstukId'];
		$endpoint = null;
		if (is_scalar($vergaderstukId) === true && (string) $vergaderstukId !== '') {
			$endpoint = $this->documentsPath(source: $source) . '/' . $vergaderstukId . '/attachments';
		}

		return new IBabsAttachmentTarget(source: $source, endpoint: $endpoint, created: $created);

	}//end attachmentTarget()

	/**
	 * Upload the voorstel and bijlagen to the created vergaderstuk, one call each.
	 *
	 * Stops at the first failed upload; the result still names the vergaderstuk
	 * and the files uploaded before it, so a retry knows what is there.
	 *
	 * @param IBabsAttachmentTarget                                   $target The vergaderstuk to upload to.
	 * @param list<array{name: string, content: string, type: string}> $files  The files to upload.
	 *
	 * @return array{success: bool, message: string, vergaderstukId: mixed, uploaded: list<string>}
	 *
	 * @spec openspec/specs/ibabs-notubiz-connector/spec.md#scenario-upload-bijlagen-linked-to-vergaderstuk
	 */
	private function uploadFiles(IBabsAttachmentTarget $target, array $files): array {
		$result = $target->created;
		if ($target->endpoint === null) {
			return ['success' => false, 'message' => 'iBabs named no vergaderstuk to upload the documents to'] + $result;
		}

		foreach ($files as $file) {
			$error = $this->uploadFile(target: $target, file: $file);
			if ($error !== null) {
				return ['success' => false, 'message' => $error] + $result;
			}

			$result['uploaded'][] = $file['name'];
		}

		return $result;

	}//end uploadFiles()

	/**
	 * Upload one file to the vergaderstuk.
	 *
	 * @param IBabsAttachmentTarget                        $target The vergaderstuk to upload to.
	 * @param array{name: string, content: string, type: string} $file   The file.
	 *
	 * @return string|null Why the upload failed, or null when it succeeded.
	 *
	 * @spec openspec/specs/ibabs-notubiz-connector/spec.md#scenario-upload-bijlagen-linked-to-vergaderstuk
	 */
	private function uploadFile(IBabsAttachmentTarget $target, array $file): ?string {
		$multipart = [
			['name' => 'file', 'contents' => $file['content'], 'filename' => $file['name']],
			['name' => 'type', 'contents' => $file['type']],
		];
		try {
			$endpoint = (string) $target->endpoint;
			$callLog = $this->callService->call(source: $target->source, endpoint: $endpoint, method: 'POST', config: ['multipart' => $multipart]);
		} catch (\Exception $e) {
			$this->logger->error('iBabs: document upload exception', ['file' => $file['name'], 'exception' => $e->getMessage()]);
			return 'Upload of ' . $file['name'] . ' failed: ' . $e->getMessage();
		}

		$statusCode = (new CallLogReader())->statusCode(callLog: $callLog);
		if ($this->isSuccess(statusCode: $statusCode) === false) {
			$this->logger->error('iBabs: document upload failed', ['file' => $file['name'], 'status' => $statusCode]);
			return $file['name'] . ': ' . $this->pushFailureMessage(statusCode: $statusCode);
		}

		return null;

	}//end uploadFile()

	/**
	 * The message of a failed proposal upload.
	 *
	 * @param integer $statusCode The HTTP status iBabs answered with (0 when there was no response).
	 *
	 * @return string
	 *
	 * @spec openspec/changes/archive/2026-06-14-ibabs-notubiz-connector/tasks.md#task-2
	 */
	private function pushFailureMessage(int $statusCode): string {
		return match ($statusCode) {
			0 => 'API call failed — no response',
			401 => 'Invalid API key',
			413 => 'Document too large — consider compressing before upload',
			default => 'Upload failed with status ' . $statusCode,
		};

	}//end pushFailureMessage()

	/**
	 * Create an agendapunt in iBabs linked to a vergaderstuk.
	 *
	 * Queries available vergaderingen and selects the next upcoming one
	 * (auto-select) or uses the provided vergaderingId.
	 *
	 * @param ObjectEntity $source The iBabs source configuration.
	 * @param string $vergaderstukId The iBabs document/vergaderstuk ID.
	 * @param string|null $meetingId Specific vergadering to link to, or null for auto-select.
	 *
	 * @return array{success: bool, message: string, agendapuntId: string|null} Creation result.
	 *
	 * The inbound RISPollJob path (pollBesluiten) is live, but the outbound
	 * Zaak -> voorstel -> PDF -> iBabs-upload -> createAgendapunt pipeline that
	 * triggers this write is not yet built. This method is spec-required
	 * (REQ-RIS-003) and tested, so it is kept — not deleted and not fake-wired —
	 * pending that outbound pipeline, tracked as a follow-up issue.
	 *
	 * @spec                      openspec/changes/archive/2026-06-14-ibabs-notubiz-connector/tasks.md#task-3
	 * @orphaned-write-capability exclude Outbound-push entry point (REQ-RIS-003); its Zaak->iBabs pipeline is unbuilt.
	 */
	public function createAgendaItem(
		ObjectEntity $source,
		string $vergaderstukId,
		?string $meetingId = null,
	): array {
		$organisationId = $this->organisationId(source: $source);
		if ($organisationId === null) {
			return $this->failure(message: 'Organisation ID not configured') + ['agendapuntId' => null];
		}

		try {
			$meetingId ??= $this->selectNextMeeting(source: $source, organisationId: $organisationId);
			if ($meetingId === null) {
				$this->logger->warning('iBabs: no upcoming vergadering found for agendapunt');
				return $this->failure(message: 'No upcoming vergadering available — sync set to pending') + ['agendapuntId' => null];
			}

			$endpoint = self::API_BASE . '/' . $organisationId . '/vergaderingen/' . $meetingId . '/agendapunten';
			$callLog = $this->callService->call(
				source: $source,
				endpoint: $endpoint,
				method: 'POST',
				config: ['json' => ['vergaderingId' => $meetingId, 'vergaderstukId' => $vergaderstukId]]
			);

			$statusCode = (new CallLogReader())->statusCode(callLog: $callLog);
			if ($statusCode < 200 || $statusCode >= 300) {
				return $this->failure(message: 'Agendapunt creation failed with status ' . $statusCode) + ['agendapuntId' => null];
			}

			return [
				'success' => true,
				'message' => 'Agendapunt created',
				'agendapuntId' => $this->responseId(callLog: $callLog, alternateKey: 'agendapuntId'),
			];
		} catch (\Exception $e) {
			$this->logger->error('iBabs: agendapunt creation exception', ['exception' => $e->getMessage()]);
			return $this->failure(message: 'Agendapunt creation failed: ' . $e->getMessage()) + ['agendapuntId' => null];
		}//end try

	}//end createAgendaItem()

	/**
	 * Select the next upcoming vergadering from iBabs for auto-assignment.
	 *
	 * @param ObjectEntity $source The iBabs source.
	 * @param string $organisationId The organisation ID.
	 *
	 * @return string|null The ID of the next vergadering, or null if none found.
	 */
	private function selectNextMeeting(ObjectEntity $source, string $organisationId): ?string {
		$endpoint = self::API_BASE . '/' . $organisationId . '/vergaderingen';
		$callLog = $this->fetch(source: $source, endpoint: $endpoint);

		$statusCode = (new CallLogReader())->statusCode(callLog: $callLog);
		if ($statusCode !== 200) {
			return null;
		}

		$body = (new CallLogReader())->responseBody(callLog: $callLog);
		if (is_array($body) === false) {
			return null;
		}

		$vergaderingen = $body['items'] ?? $body;
		if (is_array($vergaderingen) === false || empty($vergaderingen) === true) {
			return null;
		}

		$now = new DateTime();
		$upcoming = array_filter(
			$vergaderingen,
			static function (array $v) use ($now): bool {
				$date = $v['datum'] ?? $v['date'] ?? null;
				if ($date === null) {
					return false;
				}

				try {
					return new DateTime($date) > $now;
				} catch (\Exception) {
					return false;
				}
			}
		);

		if (empty($upcoming) === true) {
			return null;
		}

		$first = reset($upcoming);
		return $first['id'] ?? $first['vergaderingId'] ?? null;
	}//end selectNextVergadering()

	/**
	 * Poll for besluiten from iBabs.
	 *
	 * Queries the iBabs API for besluiten related to previously pushed
	 * voorstellen and returns an array of besluit data with status mappings.
	 *
	 * @param ObjectEntity $source The iBabs source configuration.
	 * @param array $syncedItems List of sync records with iBabs agendapunt IDs to check.
	 *
	 * @return array<int, array{caseId: string, ibabsStatus: string, zaakStatus: string, besluitdatum: string|null}> Besluit records.
	 *
	 * @spec openspec/changes/archive/2026-06-14-ibabs-notubiz-connector/tasks.md#task-4
	 */
	public function pollDecisions(ObjectEntity $source, array $syncedItems = []): array {
		$organisationId = $this->organisationId(source: $source);
		if ($organisationId === null) {
			$this->logger->warning('iBabs: pollBesluiten called without organisatieId');
			return [];
		}

		$decisions = [];

		foreach ($syncedItems as $syncRecord) {
			$meetingId = $syncRecord['risMeetingId'] ?? null;
			$caseId = $syncRecord['caseId'] ?? null;

			if ($meetingId === null || $caseId === null) {
				continue;
			}

			try {
				$endpoint = self::API_BASE . '/' . $organisationId . '/vergaderingen/' . $meetingId . '/besluiten';
				$callLog = $this->fetch(source: $source, endpoint: $endpoint);

				$statusCode = (new CallLogReader())->statusCode(callLog: $callLog);
				if ($statusCode !== 200) {
					$this->logger->info(
						'iBabs: no besluit yet for vergadering',
						['vergaderingId' => $meetingId, 'status' => $statusCode]
					);
					continue;
				}

				$body = (new CallLogReader())->responseBody(callLog: $callLog);
				if (is_array($body) === false) {
					continue;
				}

				$decisions[] = $this->parseDecisionResponse(
					body: $body,
					caseId: $caseId,
					meetingId: $meetingId
				);
			} catch (\Exception $e) {
				$this->logger->error(
					'iBabs: besluit polling failed',
					['vergaderingId' => $meetingId, 'exception' => $e->getMessage()]
				);
			}//end try
		}//end foreach

		return array_filter($decisions);
	}//end pollDecisions()

	/**
	 * Parse an iBabs besluit response body into a normalised record.
	 *
	 * @param array $body The decoded response body.
	 * @param string $caseId The source zaak UUID.
	 * @param string $meetingId The iBabs vergadering ID.
	 *
	 * @return array<string,mixed>|null Normalised besluit record, or null if status unknown.
	 */
	private function parseDecisionResponse(array $body, string $caseId, string $meetingId): ?array {
		$ibabsStatus = strtolower($body['besluitStatus'] ?? $body['status'] ?? '');
		$besluitdatum = $body['besluitDatum'] ?? $body['datum'] ?? null;

		if (empty($ibabsStatus) === true) {
			return null;
		}

		return [
			'caseId' => $caseId,
			'vergaderingId' => $meetingId,
			'ibabsStatus' => $ibabsStatus,
			'zaakStatus' => $this->mapDecisionStatus(ibabsStatus: $ibabsStatus),
			'besluitdatum' => $besluitdatum,
		];

	}//end parseBesluitResponse()

	/**
	 * Retrieve and store the besluitenlijst PDF from iBabs.
	 *
	 * Downloads the besluitenlijst for a concluded vergadering and stores it
	 * in Nextcloud Files under /RIS-besluiten/{year}/{datum}/.
	 *
	 * @param ObjectEntity $source The iBabs source configuration.
	 * @param string $meetingId The iBabs vergadering ID.
	 * @param string $meetingDate The vergadering date (YYYY-MM-DD).
	 * @param string $userId Nextcloud user ID under whose account to store.
	 *
	 * @return array{success: bool, message: string, filePath: string|null} Result with file path.
	 *
	 * @spec openspec/changes/archive/2026-06-14-ibabs-notubiz-connector/tasks.md#task-5
	 */
	public function retrieveBesluitenlijst(
		ObjectEntity $source,
		string $meetingId,
		string $meetingDate,
		string $userId,
	): array {
		$organisationId = $this->organisationId(source: $source);
		if ($organisationId === null) {
			return $this->failure(message: 'Organisation ID not configured') + ['filePath' => null];
		}

		try {
			$endpoint = self::API_BASE . '/' . $organisationId . '/vergaderingen/' . $meetingId . '/besluitenlijst';
			$callLog = $this->fetch(source: $source, endpoint: $endpoint);

			$failure = $this->besluitenlijstFailure(callLog: $callLog);
			if ($failure !== null) {
				return $this->failure(message: $failure) + ['filePath' => null];
			}

			$body = (new CallLogReader())->responseBody(callLog: $callLog);
			$content = $body;
			if (is_string($body) === false) {
				$content = (string)json_encode($body);
			}

			$filePath = $this->storeBesluitenlijst(
				userId: $userId,
				date: $meetingDate,
				content: $content
			);

			return [
				'success' => true,
				'message' => 'Besluitenlijst stored at ' . $filePath,
				'filePath' => $filePath,
			];
		} catch (\Exception $e) {
			$this->logger->error(
				'iBabs: besluitenlijst retrieval failed',
				['vergaderingId' => $meetingId, 'exception' => $e->getMessage()]
			);
			return $this->failure(message: 'Retrieval failed: ' . $e->getMessage()) + ['filePath' => null];
		}//end try

	}//end retrieveBesluitenlijst()

	/**
	 * Why a besluitenlijst answer cannot be stored, if it cannot.
	 *
	 * @param ObjectEntity $callLog The call log of the besluitenlijst request.
	 *
	 * @return string|null The failure message, or null when the answer holds a besluitenlijst.
	 *
	 * @spec openspec/changes/archive/2026-06-14-ibabs-notubiz-connector/tasks.md#task-5
	 */
	private function besluitenlijstFailure(ObjectEntity $callLog): ?string {
		$statusCode = (new CallLogReader())->statusCode(callLog: $callLog);
		if ($statusCode === 404) {
			return 'Besluitenlijst not yet published';
		}

		if ($statusCode !== 200) {
			return 'Failed to retrieve besluitenlijst (HTTP ' . $statusCode . ')';
		}

		if ((new CallLogReader())->responseBody(callLog: $callLog) === null) {
			return 'Empty besluitenlijst response';
		}

		return null;

	}//end besluitenlijstFailure()

	/**
	 * Store besluitenlijst content in Nextcloud Files.
	 *
	 * @param string $userId Nextcloud user ID.
	 * @param string $date Vergadering date (YYYY-MM-DD).
	 * @param string $content File content (PDF binary or JSON).
	 *
	 * @return string The stored file path within the user's file system.
	 */
	private function storeBesluitenlijst(string $userId, string $date, string $content): string {
		$year = substr($date, 0, 4);
		$folder = '/RIS-besluiten/' . $year . '/' . $date;
		$fileName = 'besluitenlijst.pdf';
		$filePath = $folder . '/' . $fileName;

		$userFolder = $this->rootFolder->getUserFolder(userId: $userId);

		if ($userFolder->nodeExists(path: $folder) === false) {
			$userFolder->newFolder(path: $folder);
		}

		if ($userFolder->nodeExists(path: $filePath) === false) {
			$userFolder->newFile(path: $filePath, content: $content);
			return $filePath;
		}

		$node = $userFolder->get(path: $filePath);
		if ($node instanceof \OCP\Files\File) {
			$node->putContent($content);
		}

		return $filePath;
	}//end storeBesluitenlijst()

	/**
	 * Map an iBabs besluit status to a Procest zaak status.
	 *
	 * @param string $ibabsStatus The iBabs besluit status.
	 *
	 * @return string The corresponding Procest zaak status.
	 *
	 * @spec openspec/changes/archive/2026-06-14-ibabs-notubiz-connector/tasks.md#task-4
	 */
	public function mapDecisionStatus(string $ibabsStatus): string {
		return self::BESLUIT_STATUS_MAP[strtolower($ibabsStatus)] ?? 'Besluit: onbekend';
	}//end mapDecisionStatus()
}//end class
