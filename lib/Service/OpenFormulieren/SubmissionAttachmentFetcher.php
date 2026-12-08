<?php

/**
 * Integriq SubmissionAttachmentFetcher.
 *
 * Downloads the attachments an Open Formulieren submission references and
 * stores each one as a file on the object the submission created, through
 * OpenRegister's FileService, tagged `open-formulieren-bijlage`. OpenRegister
 * keeps the file in the object's own folder and applies the object's access
 * rights, so no integriq code picks a user, a folder or a path.
 *
 * FileService is not a published OpenRegister contract. It is resolved
 * lazily from the container; without it nothing is downloaded and the
 * fetcher logs why.
 *
 * @category Service
 * @package  OCA\Integriq\Service\OpenFormulieren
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
 * @spec openspec/changes/open-formulieren-attachments-onto-the-case/specs/open-formulieren-intake/spec.md#requirement-best-effort-attachment-handling-req-005
 */

declare(strict_types=1);

namespace OCA\Integriq\Service\OpenFormulieren;

use Exception;
use OCA\OpenRegister\Db\ObjectEntity;
use OCA\OpenRegister\Kernel\Contracts\UploadMalwareCheckInterface;
use OCA\OpenRegister\Kernel\Contracts\Value\ObjectFindOptions;
use OCA\OpenRegister\Service\FileService;
use OCA\OpenRegister\Service\File\FileTarget;
use OCA\OpenRegister\Service\File\FileUpload;
use OCA\OpenRegister\Service\ObjectService;
use OCP\Http\Client\IClientService;
use Psr\Container\ContainerInterface;
use Psr\Log\LoggerInterface;
use Throwable;

/**
 * Stores the attachments of one submission on the object it created.
 *
 * @spec openspec/changes/open-formulieren-attachments-onto-the-case/specs/open-formulieren-intake/spec.md#requirement-best-effort-attachment-handling-req-005
 */
class SubmissionAttachmentFetcher {

	/**
	 * The tag every stored attachment carries, so a case system can find them.
	 *
	 * @var string
	 */
	public const TAG = 'open-formulieren-bijlage';

	/**
	 * The most attachments one submission stores; the rest is recorded as skipped.
	 *
	 * @var integer
	 */
	public const MAX_ATTACHMENTS = 50;

	/**
	 * The largest attachment stored, in bytes: 100 MB, as for DSO bijlagen.
	 *
	 * @var integer
	 */
	public const MAX_FILE_SIZE = 104857600;

	/**
	 * Seconds one download may take.
	 *
	 * @var integer
	 */
	private const TIMEOUT = 60;

	/**
	 * The OpenRegister FileService container id (not a published contract).
	 *
	 * @var string
	 */
	private const FILE_SERVICE_ID = 'OCA\OpenRegister\Service\FileService';

	/**
	 * Why an attachment is not stored when OpenRegister offers no malware scan.
	 *
	 * @var string
	 */
	public const NO_SCAN = 'No malware scan could be made; the attachment is not stored.';

	/**
	 * Constructor.
	 *
	 * @param ObjectService      $objectService Reads the created object.
	 * @param IClientService     $clientService Downloads an attachment; Nextcloud's client refuses local addresses.
	 * @param ContainerInterface $container     Resolves OpenRegister's FileService and upload malware check lazily.
	 * @param LoggerInterface    $logger        Logs each outcome without the URL's query.
	 */
	public function __construct(
		private readonly ObjectService $objectService,
		private readonly IClientService $clientService,
		private readonly ContainerInterface $container,
		private readonly LoggerInterface $logger,
	) {
	}//end __construct()

	/**
	 * Download each attachment ref and store it on the created object.
	 *
	 * One failure never stops the others. A ref whose file name the object
	 * already has is skipped, so a redelivered submission, which answers with
	 * the first object, adds no second copy.
	 *
	 * @param string                  $objectId The created object's uuid.
	 * @param string                  $register The object's register.
	 * @param string                  $schema   The object's schema.
	 * @param array<int|string, mixed> $refs     `[{key, url, filename, contentType}, ...]` from the submission.
	 *
	 * @return list<array<string, mixed>> Per ref: key, filename, status (`stored`, `skipped`, `failed`) and fileId or error.
	 *
	 * @spec openspec/changes/open-formulieren-attachments-onto-the-case/specs/open-formulieren-intake/spec.md#scenario-an-attachment-that-cannot-be-fetched-does-not-stop-the-others
	 */
	public function storeOnto(string $objectId, string $register, string $schema, array $refs): array {
		$fileService = $this->resolveFileService();
		if ($fileService === null) {
			return [];
		}

		$object = $this->objectService->find(id: $objectId, options: new ObjectFindOptions(register: $register, schema: $schema));
		if ($object instanceof ObjectEntity === false) {
			$this->logger->warning('[SubmissionAttachmentFetcher] object ' . $objectId . ' not found; no attachment stored');
			return [];
		}

		$present = $this->fileNamesOf(fileService: $fileService, object: $object);
		$scanner  = $this->resolveMalwareCheck();
		$outcomes = [];
		foreach (array_values($refs) as $index => $ref) {
			$entry = self::entryOf(ref: $ref, index: $index);
			if ($index >= self::MAX_ATTACHMENTS) {
				$outcomes[] = $entry + ['status' => 'skipped', 'error' => 'More than ' . self::MAX_ATTACHMENTS . ' attachments.'];
				continue;
			}

			if (isset($present[$entry['filename']]) === true) {
				$outcomes[] = $entry + ['status' => 'skipped', 'error' => 'The object already has this file.'];
				continue;
			}

			$outcome = $this->storeOne(
				fileService: $fileService,
				scanner: $scanner,
				object: $object,
				entry: $entry,
				url: self::urlOf(ref: $ref)
			);
			if ($outcome['status'] === 'stored') {
				$present[$entry['filename']] = true;
			}

			$outcomes[] = $outcome;
		}//end foreach

		$this->logger->info(
			'[SubmissionAttachmentFetcher] attachments of object ' . $objectId . ': '
			. json_encode(array_count_values(array_column($outcomes, 'status')))
		);

		return $outcomes;
	}//end storeOnto()

	/**
	 * Download one attachment, scan it and store it, or record why not.
	 *
	 * The bytes come from outside, so they pass OpenRegister's upload malware
	 * check before they are written, as every OpenRegister upload path does;
	 * without a scan nothing is written.
	 *
	 * @param FileService                      $fileService OpenRegister's FileService.
	 * @param UploadMalwareCheckInterface|null $scanner     OpenRegister's upload malware check; null when unavailable.
	 * @param ObjectEntity                     $object      The created object.
	 * @param array<string, mixed>             $entry       The entry: key and filename.
	 * @param string                           $url         The attachment URL.
	 *
	 * @return array<string, mixed> The entry with its status and fileId or error.
	 *
	 * @spec openspec/changes/open-formulieren-attachments-onto-the-case/specs/open-formulieren-intake/spec.md#scenario-an-attachment-is-scanned-before-it-is-stored
	 */
	private function storeOne(
		FileService $fileService,
		?UploadMalwareCheckInterface $scanner,
		ObjectEntity $object,
		array $entry,
		string $url
	): array {
		$refusal = self::refusalOf(url: $url);
		if ($refusal !== null) {
			return $entry + ['status' => 'failed', 'error' => $refusal];
		}

		if ($scanner === null) {
			return $entry + ['status' => 'failed', 'error' => self::NO_SCAN];
		}

		try {
			$content = $this->download(url: $url);
			$verdict = $scanner->scanBytes(fileName: (string)$entry['filename'], bytes: $content);
			$file    = $fileService->addFile(
				target: new FileTarget(object: $object),
				upload: new FileUpload(fileName: (string)$entry['filename'], content: $content, share: false, tags: [self::TAG])
			);
			$scanner->record(fileId: (int)$file->getId(), verdict: $verdict);

			return $entry + ['status' => 'stored', 'fileId' => (int)$file->getId()];
		} catch (Throwable $exception) {
			// Throwable: a failed attachment is recorded, never thrown past the
			// job, so the next attachment is still tried.
			$this->logger->warning(
				'[SubmissionAttachmentFetcher] attachment not stored',
				['key' => $entry['key'], 'host' => (string)parse_url($url, PHP_URL_HOST), 'exception' => $exception->getMessage()]
			);

			return $entry + ['status' => 'failed', 'error' => $exception->getMessage()];
		}
	}//end storeOne()

	/**
	 * The attachment's bytes.
	 *
	 * @param string $url The https URL.
	 *
	 * @return string The body.
	 *
	 * @throws Exception On a non-2xx answer or a body over {@see self::MAX_FILE_SIZE}.
	 */
	private function download(string $url): string {
		$response = $this->clientService->newClient()->get(
			$url,
			['timeout' => self::TIMEOUT, 'http_errors' => false, 'allow_redirects' => ['max' => 3, 'protocols' => ['https']]]
		);
		$status = $response->getStatusCode();
		if ($status < 200 || $status >= 300) {
			throw new Exception('The attachment URL answered HTTP ' . $status . '.');
		}

		$length = $response->getHeader('Content-Length');
		if ($length !== '' && (int)$length > self::MAX_FILE_SIZE) {
			throw new Exception('The attachment is larger than ' . self::MAX_FILE_SIZE . ' bytes.');
		}

		$body = $response->getBody();
		if (is_resource($body) === true) {
			$body = (string)stream_get_contents($body, (self::MAX_FILE_SIZE + 1));
		}

		$body = (string)$body;
		if (strlen($body) > self::MAX_FILE_SIZE) {
			throw new Exception('The attachment is larger than ' . self::MAX_FILE_SIZE . ' bytes.');
		}

		return $body;
	}//end download()

	/**
	 * Why a URL may not be fetched, or null when it may.
	 *
	 * The URL comes from the signed submission, so only https is fetched and
	 * never with credentials in the URL itself. Local and private addresses
	 * are refused by Nextcloud's HTTP client.
	 *
	 * @param string $url The URL.
	 *
	 * @return string|null The reason, or null.
	 *
	 * @spec openspec/changes/open-formulieren-attachments-onto-the-case/specs/open-formulieren-intake/spec.md#scenario-only-https-attachment-urls-are-fetched
	 */
	public static function refusalOf(string $url): ?string {
		if ($url === '') {
			return 'The attachment has no URL.';
		}

		$parts = parse_url($url);
		if (is_array($parts) === false || strtolower((string)($parts['scheme'] ?? '')) !== 'https' || (string)($parts['host'] ?? '') === '') {
			return 'Only https attachment URLs are fetched.';
		}

		if (isset($parts['user']) === true || isset($parts['pass']) === true) {
			return 'An attachment URL may not carry credentials.';
		}

		return null;
	}//end refusalOf()

	/**
	 * The entry of one ref: its key and a safe file name.
	 *
	 * @param mixed   $ref   The ref.
	 * @param integer $index Its position, for the fallback name.
	 *
	 * @return array{key: string, filename: string}
	 *
	 * @spec openspec/changes/open-formulieren-attachments-onto-the-case/specs/open-formulieren-intake/spec.md#requirement-best-effort-attachment-handling-req-005
	 */
	public static function entryOf(mixed $ref, int $index): array {
		$ref = (array)$ref;
		$key = (string)($ref['key'] ?? '');
		$name = basename(str_replace('\\', '/', trim((string)($ref['filename'] ?? ''))));
		$name = (string)preg_replace('/[\x00-\x1F\x7F]/', '', $name);
		if ($name === '' || $name === '.' || $name === '..') {
			$name = 'bijlage-' . ($index + 1);
			if ($key !== '') {
				$name = $key . '-' . ($index + 1);
			}
		}

		return ['key' => $key, 'filename' => $name];
	}//end entryOf()

	/**
	 * The URL of one ref.
	 *
	 * @param mixed $ref The ref.
	 *
	 * @return string
	 */
	private static function urlOf(mixed $ref): string {
		return trim((string)(((array)$ref)['url'] ?? ''));
	}//end urlOf()

	/**
	 * The file names the object already has.
	 *
	 * @param FileService  $fileService OpenRegister's FileService.
	 * @param ObjectEntity $object      The object.
	 *
	 * @return array<string, true>
	 */
	private function fileNamesOf(FileService $fileService, ObjectEntity $object): array {
		$names = [];
		try {
			foreach ($fileService->getFiles($object) as $node) {
				if (is_object($node) === true && method_exists($node, 'getName') === true) {
					$names[(string)$node->getName()] = true;
				}
			}
		} catch (Throwable $exception) {
			// No folder yet: the object has no files, so nothing is a repeat.
			$this->logger->debug('[SubmissionAttachmentFetcher] no files listed: ' . $exception->getMessage());
		}

		return $names;
	}//end fileNamesOf()

	/**
	 * OpenRegister's upload malware check, or null when it cannot be resolved.
	 *
	 * @return UploadMalwareCheckInterface|null The check.
	 *
	 * @spec openspec/changes/open-formulieren-attachments-onto-the-case/specs/open-formulieren-intake/spec.md#scenario-an-attachment-is-scanned-before-it-is-stored
	 */
	private function resolveMalwareCheck(): ?UploadMalwareCheckInterface {
		try {
			$check = $this->container->get(UploadMalwareCheckInterface::class);
		} catch (Throwable $exception) {
			$this->logger->error('[SubmissionAttachmentFetcher] OpenRegister upload malware check unavailable; no attachment stored: ' . $exception->getMessage());
			return null;
		}

		if ($check instanceof UploadMalwareCheckInterface === false) {
			$this->logger->error('[SubmissionAttachmentFetcher] OpenRegister upload malware check unavailable; no attachment stored');
			return null;
		}

		return $check;
	}//end resolveMalwareCheck()

	/**
	 * OpenRegister's FileService, or null when it is not available.
	 *
	 * @return FileService|null
	 */
	private function resolveFileService(): ?FileService {
		try {
			$service = $this->container->get(self::FILE_SERVICE_ID);
		} catch (Throwable $exception) {
			$this->logger->error('[SubmissionAttachmentFetcher] OpenRegister FileService unavailable; no attachment stored: ' . $exception->getMessage());
			return null;
		}

		if ($service instanceof FileService === false) {
			$this->logger->error('[SubmissionAttachmentFetcher] OpenRegister FileService unavailable; no attachment stored');
			return null;
		}

		return $service;
	}//end resolveFileService()
}//end class
