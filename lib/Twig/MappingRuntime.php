<?php

/**
 * Integriq Mapping Twig Runtime.
 *
 * SPDX-FileCopyrightText: 2024 Conduction B.V. <info@conduction.nl>
 * SPDX-License-Identifier: EUPL-1.2
 *
 * Runtime behind the mapping functions Integriq contributes to OpenRegister's engine
 * (MappingFunctionRegistrationListener): calls, file reads and contract id lookups.
 *
 * @category Twig
 * @package  OCA\Integriq\Twig
 *
 * @author    Conduction Development Team <info@conduction.nl>
 * @copyright 2024 Conduction B.V.
 * @license   EUPL-1.2 https://joinup.ec.europa.eu/collection/eupl/eupl-text-eupl-12
 *
 * @version GIT: <git_id>
 *
 * @link https://www.Integriq.nl
 *
 * @deprecated Mapping evaluation consolidated into OpenRegister (2026-08-03).
 * Every pure transformation function moved to
 * `OCA\OpenRegister\Twig\MappingRuntime`; the three that need Integriq's
 * own services — callSource, getTargetIdByOriginId, getOriginIdByTargetId — are
 * contributed to that engine via `RegisterMappingFunctionsEvent`
 * (see MappingFunctionRegistrationListener).
 *
 * This copy is retained only while Integriq's own MappingService still
 * exists. Do NOT add functions here: a function registered on this environment
 * is invisible to every mapping evaluated through OpenRegister, which is now
 * the engine everything else uses.
 *
 * NOTE: Twig\AuthenticationExtension is NOT deprecated. It templates outbound
 * request authentication in CallService and is genuinely this app's concern.
 */

namespace OCA\Integriq\Twig;

use GuzzleHttp\Exception\GuzzleException;
use InvalidArgumentException;
use OCA\Integriq\Service\CallServiceInterface;
use OCA\Integriq\Service\MappingLookupInterface;
use OCA\Integriq\Service\MappingServiceInterface;
use OCA\Integriq\Service\SourceMappingServiceInterface;
use OCA\Integriq\Service\SynchronizationContractServiceInterface;
use OCA\OpenRegister\Kernel\Contracts\Value\ObjectFindOptions;
use OCA\OpenRegister\Service\FileService;
use OCP\AppFramework\Db\DoesNotExistException;
use OCP\AppFramework\Db\MultipleObjectsReturnedException;
use OCP\DB\Exception;
use OCP\Files\File;
use RuntimeException;
use Symfony\Component\Uid\Uuid;
use Symfony\Component\Uid\UuidV4;
use Twig\Error\LoaderError;
use Twig\Error\SyntaxError;
use Twig\Extension\RuntimeExtensionInterface;

/**
 * Runtime that backs the mapping Twig filters and functions.
 *
 * @SuppressWarnings(PHPMD.CouplingBetweenObjects)
 * @SuppressWarnings(PHPMD.BooleanArgumentFlag)
 * @SuppressWarnings(PHPMD.CamelCaseMethodName)
 * @SuppressWarnings(PHPMD.StaticAccess)
 * @SuppressWarnings(PHPMD.UnusedFormalParameter)
 */
class MappingRuntime implements RuntimeExtensionInterface {
	/**
	 * Constructor.
	 *
	 * @param MappingServiceInterface $mappingService Service that executes mappings.
	 * @param CallServiceInterface $callService Service that performs outbound calls.
	 * @param FileService $fileService Service that resolves file metadata.
	 * @param SourceMappingServiceInterface $objectService Service that resolves OR objects.
	 * @param SynchronizationContractServiceInterface $synchronizationContractService Service for contract lookups.
	 * @param MappingLookupInterface|null $lookup The allowlisted register lookup; null refuses every lookup.
	 */
	public function __construct(
		private readonly MappingServiceInterface $mappingService,
		private readonly CallServiceInterface $callService,
		private readonly FileService $fileService,
		private readonly SourceMappingServiceInterface $objectService,
		private readonly SynchronizationContractServiceInterface $synchronizationContractService,
		private readonly ?MappingLookupInterface $lookup = null,
	) {

	}//end __construct()

	/**
	 * The field of the one object in an allowed register schema matching the filters.
	 *
	 * `{{ lookup('codelijsten/gemeenten', {'code': gemeente}, 'naam', '') }}`.
	 * Without the lookup service (a runtime built without it) every lookup is
	 * refused, never answered from an unguarded read.
	 *
	 * @param string              $schema  The schema, as `register/schema`.
	 * @param array<string,mixed> $filters Property filters.
	 * @param string              $field   The field to return.
	 * @param mixed               $default What none or several matches return.
	 *
	 * @return mixed
	 *
	 * @throws \RuntimeException When the lookup is refused.
	 *
	 * @spec openspec/changes/archive/2026-11-24-mapping-formats-and-lookups/specs/mapping-and-search/spec.md#requirement-a-mapping-can-look-up-a-value-in-an-allowed-register-schema-req-mfl-004
	 */
	public function lookup(string $schema, array $filters, string $field, mixed $default = null): mixed {
		if ($this->lookup === null) {
			throw new RuntimeException(message: sprintf('lookup() may not read "%s": lookups are not available here.', $schema));
		}

		return $this->lookup->lookup(schema: $schema, filters: $filters, field: $field, default: $default);
	}//end lookup()

	/**
	 * Encodes a string to base64.
	 *
	 * @param string $input The unencoded input.
	 *
	 * @return string The encoded output.
	 *
	 * @spec openspec/specs/authentication-twig/spec.md
	 */
	public function b64enc(string $input): string {
		return base64_encode(string: $input);
	}//end b64enc()

	/**
	 * Decodes a base64 encoded string to an unencoded string.
	 *
	 * @param string $input The encoded input.
	 *
	 * @return string The decoded output.
	 *
	 * @spec openspec/specs/authentication-twig/spec.md
	 */
	public function b64dec(string $input): string {
		return base64_decode(string: $input);
	}//end b64dec()

	/**
	 * Decodes a JSON encoded string to an associative array.
	 *
	 * @param string $input The encoded input.
	 *
	 * @return array The decoded output.
	 *
	 * @spec openspec/specs/authentication-twig/spec.md
	 */
	public function json_decode(string $input): array {
		return json_decode(json: $input, associative: true);
	}//end json_decode()

	/**
	 * Call source of given id or reference and return the result.
	 *
	 * @param string $sourceId The source to call.
	 * @param string $endpoint The endpoint to call.
	 * @param string $method The method to use.
	 * @param array $configuration The configuration to use.
	 * @param bool $decode Whether the output should be decoded (default true).
	 *
	 * @return array|string The resulting response.
	 *
	 * @throws GuzzleException
	 * @throws DoesNotExistException
	 * @throws MultipleObjectsReturnedException
	 * @throws Exception
	 * @throws LoaderError
	 * @throws SyntaxError
	 *
	 * @spec openspec/specs/authentication-twig/spec.md
	 */
	public function callSource(
		string $sourceId,
		string $endpoint,
		string $method = 'GET',
		array $configuration = [],
		bool $decode = true,
	): array|string {
		// System context (ocon#147): the `source` schema is admin-only now. A Twig mapping
		// runs inside the engine on behalf of a configured source, so the ENGINE needs the
		// source — the template never exposes it, and the triggering user must not be able
		// to read it.
		$orObjectService = $this->objectService->getOpenRegisters();
		$source = $orObjectService->find(
			id: $sourceId,
			options: new ObjectFindOptions(register: 'integriq', schema: 'source'),
			_rbac: false,
			_multitenancy: false
		);
		$sourceData = $source->getObject();

		if (str_contains(haystack: $endpoint, needle: ($sourceData['location'] ?? '')) === true) {
			$endpoint = substr(string: $endpoint, offset: strlen(string: ($sourceData['location'] ?? '')));
		}

		$response = $this->callService->call(source: $source, endpoint: $endpoint, method: $method, config: $configuration);
		$responseData = $response->getObject();

		return $responseData['response']['body'] ?? '';
	}//end callSource()

	/**
	 * Execute a mapping with given parameters.
	 *
	 * @param \OCA\OpenRegister\Db\Mapping|array|string|int $mapping The mapping to execute.
	 * @param array $input The input to run the mapping on.
	 * @param bool $list Whether the mapping runs on multiple instances of the object.
	 *
	 * @return array
	 *
	 * @spec openspec/specs/authentication-twig/spec.md
	 */
	public function executeMapping(\OCA\OpenRegister\Db\Mapping|array|string|int $mapping, array $input, bool $list = false): array {
		return $this->mappingService->executeMapping(
			mapping: $mapping,
			input: $input,
			list: $list
		);

	}//end executeMapping()

	/**
	 * Generate a UUID v4.
	 *
	 * @return UuidV4
	 *
	 * @spec openspec/specs/authentication-twig/spec.md
	 */
	public function generateUuid(): UuidV4 {
		return Uuid::v4();
	}//end generateUuid()

	/**
	 * The namespace `uuidFor()` derives its uuids under.
	 *
	 * 🔴 NEVER CHANGE IT. Every object a mapping already wrote with a derived id
	 * would be written again under a new one, next to the old one, on the next run.
	 */
	public const UUID_FOR_NAMESPACE = 'f3b6c1d2-8a4e-4f7b-9c2d-1e5a6b7c8d90';

	/**
	 * The RFC 4122 namespaces a mapping may name instead of a uuid.
	 *
	 * @var array<string, string>
	 */
	public const UUID_FOR_NAMED_NAMESPACES = [
		'dns' => '6ba7b810-9dad-11d1-80b4-00c04fd430c8',
		'url' => '6ba7b811-9dad-11d1-80b4-00c04fd430c8',
	];

	/**
	 * A UUID v5 for a name: the same name and namespace give the same uuid on every run and every install.
	 *
	 * A synchronization writes one target object per source item, so two
	 * objects written by two synchronizations cannot name each other through a
	 * lookup that only works once both exist. A mapping that derives both ids
	 * from the same source id can: the course marketplace sets give a course,
	 * its lesson and its placement ids derived from the provider course id, and
	 * OpenRegister takes a supplied id on create.
	 *
	 * The namespace defaults to integriq's own. A mapping that must reproduce
	 * ids another tool derived names that tool's namespace: a uuid, or `url` or
	 * `dns` for the RFC 4122 namespaces (`uuidFor('jira:case:' ~ id, 'url')`).
	 *
	 * @param string      $name      The name, e.g. `course-marketplace:go1:course:1830612`.
	 * @param string|null $namespace A namespace uuid, `url` or `dns`; null or empty for integriq's own.
	 *
	 * @return string The uuid.
	 *
	 * @throws InvalidArgumentException When the name is empty, which would give every caller the same uuid, or the namespace is no uuid.
	 *
	 * @spec openspec/changes/flow-mapping-functions-and-sync-nodes/specs/flow-sync-steps/spec.md#requirement-mappings-derive-deterministic-ids-under-a-chosen-namespace-req-fss-001
	 */
	public function uuidFor(string $name, ?string $namespace = null): string {
		if (trim($name) === '') {
			throw new InvalidArgumentException('uuidFor() needs a name: an empty one would give every caller the same uuid.');
		}

		// RFC 4122 section 4.3: SHA-1 over the namespace bytes and the name,
		// then the version (5) and variant (10xx) bits.
		$hash = sha1(hex2bin(str_replace('-', '', $this->uuidNamespace(namespace: $namespace))) . $name);

		return $this->uuidOfHash(hash: $hash);
	}//end uuidFor()

	/**
	 * Lay a SHA-1 hash out as a version 5 uuid.
	 *
	 * @param string $hash The 40 hex characters
	 *
	 * @return string The uuid
	 */
	private function uuidOfHash(string $hash): string {
		$timeHi = (hexdec(substr($hash, 12, 4)) & 0x0fff) | 0x5000;
		$clockSeq = (hexdec(substr($hash, 16, 4)) & 0x3fff) | 0x8000;

		return sprintf(
			'%s-%s-%04x-%04x-%s',
			substr($hash, 0, 8),
			substr($hash, 8, 4),
			$timeHi,
			$clockSeq,
			substr($hash, 20, 12)
		);
	}//end uuidOfHash()

	/**
	 * The namespace uuid `uuidFor()` hashes under, lower-cased.
	 *
	 * @param string|null $namespace A namespace uuid, `url` or `dns`; null or empty for integriq's own.
	 *
	 * @return string The namespace uuid.
	 *
	 * @throws InvalidArgumentException When the namespace is neither a named one nor a uuid.
	 */
	private function uuidNamespace(?string $namespace): string {
		$namespace = strtolower(trim((string)$namespace));
		if ($namespace === '') {
			return self::UUID_FOR_NAMESPACE;
		}

		if (isset(self::UUID_FOR_NAMED_NAMESPACES[$namespace]) === true) {
			return self::UUID_FOR_NAMED_NAMESPACES[$namespace];
		}

		if (preg_match('/^[0-9a-f]{8}-[0-9a-f]{4}-[0-9a-f]{4}-[0-9a-f]{4}-[0-9a-f]{12}$/', $namespace) !== 1) {
			throw new InvalidArgumentException(sprintf('uuidFor() namespace "%s" is not a uuid, "url" or "dns".', $namespace));
		}

		return $namespace;
	}//end uuidNamespace()

	/**
	 * Fetch the content of a specific file for an object.
	 *
	 * @param string|int $fileId The file node ID to fetch.
	 * @param string $objectId The object ID that owns the file.
	 *
	 * @return string|null The file contents when found; null when the object, the file or OpenRegister is missing.
	 *
	 * @spec openspec/specs/authentication-twig/spec.md
	 */
	public function getFileContents(string|int $fileId, string $objectId): ?string {
		// Read as the caller: a mapping sees only the files of objects its caller may read.
		$object = $this->objectService->getOpenRegisters()?->find(id: $objectId);
		if ($object === null) {
			return null;
		}

		foreach ($this->fileService->getFilesForEntity($object, false) as $file) {
			if ($file instanceof File === true && $file->getId() === (int)$fileId) {
				return $file->getContent();
			}
		}

		return null;
	}//end getFileContents()

	/**
	 * Fetch and format all files for an object.
	 *
	 * @param string $objectId The object ID to fetch files for.
	 *
	 * @return array The formatted file metadata list.
	 *
	 * @spec openspec/specs/authentication-twig/spec.md
	 */
	public function getFiles(string $objectId): array {
		$files = $this->fileService->getFiles(object: $objectId);

		$formattedFiles = [];
		foreach ($files as $file) {
			$formattedFiles[] = $this->fileService->formatFile($file);
		}

		return $formattedFiles;
	}//end getFiles()

	/**
	 * Creates a URL-friendly slug from text.
	 *
	 * Conversion steps:
	 * 1. Convert to lowercase
	 * 2. Replace spaces and underscores with hyphens
	 * 3. Remove special characters
	 * 4. Remove multiple consecutive hyphens
	 * 5. Trim hyphens from start and end
	 *
	 * Convert to lowercase.
	 *
	 * Replace spaces and underscores with hyphens.
	 *
	 * Remove all characters that are not a-z, 0-9, or hyphen.
	 *
	 * Replace multiple consecutive hyphens with single hyphen.
	 *
	 * Trim hyphens from start and end.
	 *
	 * @param string $text The text to convert to a slug.
	 *
	 * @return string The generated slug.
	 *
	 * @spec openspec/specs/authentication-twig/spec.md
	 */
	public function createSlug(string $text): string {
		$slug = strtolower($text);

		$slug = str_replace([' ', '_'], '-', $slug);

		$slug = preg_replace('/[^a-z0-9\-]/', '', $slug);

		$slug = preg_replace('/-+/', '-', $slug);

		$slug = trim($slug, '-');

		return $slug;
	}//end createSlug()

	/**
	 * Look up the targetId of the synchronization contract for a given originId.
	 *
	 * Use this in a mapping when a related object has already been pushed to an external
	 * system and you need its external ID (targetId) as a reference. For example, after
	 * uploading a file to zaaksysteem /case/prepare_file the returned UUID is stored as
	 * targetId; this function lets a subsequent mapping retrieve that UUID by the
	 * OpenRegister object's own id (@self.id / originId).
	 *
	 * @param string $originId UUID of the OpenRegister object (@self.id).
	 * @param string|null $synchronizationId Optional: scope the lookup to a specific
	 *                                       synchronization; when omitted the first matching
	 *                                       contract across all synchronizations is returned.
	 *
	 * @return string|null The targetId stored on the contract, or null when not found.
	 *
	 * @throws \OCP\DB\Exception
	 */
	public function getTargetIdByOriginId(string $originId, ?string $synchronizationId = null): ?string {
		if ($synchronizationId !== null) {
			$contract = $this->synchronizationContractService->findBySyncAndOrigin(
				synchronizationId: $synchronizationId,
				originId: $originId
			);
			if ($contract !== null) {
				return ($contract['targetId'] ?? null);
			}

			return null;
		}

		return $this->synchronizationContractService->findTargetIdByOriginId($originId);
	}//end getTargetIdByOriginId()

	/**
	 * Look up the originId of the synchronization contract for a given targetId.
	 *
	 * Symmetric counterpart of getTargetIdByOriginId(): given the external ID that
	 * was stored as targetId on a contract, returns the local OpenRegister object UUID
	 * (originId).  Useful when an inbound response or webhook contains an external
	 * reference and you need to find the corresponding local object.
	 *
	 * @param string $targetId The external target ID stored on the contract.
	 * @param string|null $synchronizationId Optional: scope the lookup to a specific
	 *                                       synchronization; when omitted the first matching
	 *                                       contract across all synchronizations is returned.
	 *
	 * @return string|null The originId stored on the contract, or null when not found.
	 *
	 * @throws \OCP\DB\Exception
	 */
	public function getOriginIdByTargetId(string $targetId, ?string $synchronizationId = null): ?string {
		$filters = ['targetId' => $targetId];
		if ($synchronizationId !== null) {
			$filters['synchronizationId'] = $synchronizationId;
		}

		$contracts = $this->synchronizationContractService->findAllObjects(filters: $filters);
		if (empty($contracts) === true) {
			return null;
		}

		$contract = $contracts[0]->jsonSerialize();
		$originId = ($contract['originId'] ?? null);
		if ($originId !== null && $originId !== '') {
			return $originId;
		}

		return null;
	}//end getOriginIdByTargetId()
}//end class
