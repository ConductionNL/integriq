<?php

/**
 * Integriq ZGW Version Translation Service.
 *
 * Core of the zgw-version-translation change: resolves the resource
 * translator by slug, short-circuits to passthrough when `fromVersion ===
 * toVersion`, invokes the correct translator direction, and persists a
 * `zgw_version_translation_log` record for every attempt — mirrors
 * {@see FscCallService} (resolve-then-dispatch + per-attempt persistence).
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
 * @spec openspec/specs/zgw-version-translation/spec.md
 */

declare(strict_types=1);

namespace OCA\Integriq\Service;

use DateTime;
use OCA\Integriq\Exception\ZgwUnknownResourceException;
use OCA\Integriq\Exception\ZgwVersionTranslationException;
use OCA\Integriq\Service\ZgwVersion\CaseTranslator;
use OCA\Integriq\Service\ZgwVersion\CaseTypeTranslator;
use OCA\Integriq\Service\ZgwVersion\DecisionTranslator;
use OCA\Integriq\Service\ZgwVersion\InformatieObjectTranslator;
use OCA\Integriq\Service\ZgwVersion\ResultTranslator;
use OCA\Integriq\Service\ZgwVersion\RolTranslator;
use OCA\Integriq\Service\ZgwVersion\StatusTranslator;
use OCA\Integriq\Service\ZgwVersion\ZgwResourceTranslatorInterface;
use OCA\OpenRegister\Kernel\Contracts\Value\ObjectFindTarget;
use OCA\OpenRegister\Kernel\Contracts\Value\ObjectSaveOptions;
use OCA\OpenRegister\Service\ObjectService as ORObjectService;

/**
 * Orchestrates resource+version resolution, translator dispatch, and
 * translation-log persistence.
 *
 * @SuppressWarnings(PHPMD.CouplingBetweenObjects)
 * @SuppressWarnings(PHPMD.LongVariable)
 *
 * @spec openspec/specs/zgw-version-translation/spec.md
 */
class ZgwVersionTranslationService implements ZgwVersionTranslationServiceInterface {

	/**
	 * OpenRegister register slug holding the translation log.
	 *
	 * @var string
	 */
	public const REGISTER = 'integriq';

	/**
	 * OR schema slug for a `zgw_version_translation_log` record.
	 *
	 * @var string
	 */
	public const SCHEMA_LOG = 'zgw_version_translation_log';

	/**
	 * Resolved translators keyed by resource slug.
	 *
	 * @var array<string, ZgwResourceTranslatorInterface>
	 */
	private array $translators;

	/**
	 * Constructor.
	 *
	 * @param ZgwVersionNegotiationService $negotiationService The version negotiation service.
	 * @param ORObjectService $objectService OR object service for log persistence.
	 * @param CaseTranslator $caseTranslator The `zaak` translator.
	 * @param CaseTypeTranslator $caseTypeTranslator The `zaaktype` translator.
	 * @param InformatieObjectTranslator $informatieObjectTranslator The `enkelvoudiginformatieobject` translator.
	 * @param DecisionTranslator $decisionTranslator The `besluit` translator.
	 * @param RolTranslator $roleTranslator The `rol` translator.
	 * @param StatusTranslator $statusTranslator The `status` translator.
	 * @param ResultTranslator $resultTranslator The `resultaat` translator.
	 */
	public function __construct(
		private readonly ZgwVersionNegotiationService $negotiationService,
		private readonly ORObjectService $objectService,
		CaseTranslator $caseTranslator,
		CaseTypeTranslator $caseTypeTranslator,
		InformatieObjectTranslator $informatieObjectTranslator,
		DecisionTranslator $decisionTranslator,
		RolTranslator $roleTranslator,
		StatusTranslator $statusTranslator,
		ResultTranslator $resultTranslator,
	) {
		$this->translators = [];
		foreach ([
			$caseTranslator,
			$caseTypeTranslator,
			$informatieObjectTranslator,
			$decisionTranslator,
			$roleTranslator,
			$statusTranslator,
			$resultTranslator,
		] as $translator
		) {
			$this->translators[$translator->getResource()] = $translator;
		}

	}//end __construct()

	/**
	 * The resource slugs this service can translate.
	 *
	 * @return string[]
	 *
	 * @spec openspec/specs/zgw-version-translation/spec.md#requirement-per-resource-translator-seam-with-a-literal-leak-guard-req-001
	 */
	public function getSupportedResources(): array {
		return array_keys($this->translators);
	}//end getSupportedResources()

	/**
	 * Translate one resource payload from `$fromVersion` to `$toVersion`.
	 *
	 * @param string $resource The ZGW resource slug.
	 * @param string $fromVersion The source version.
	 * @param string $toVersion The target version.
	 * @param array<string, mixed> $payload The payload to translate.
	 *
	 * @return array<string, mixed> The translated (or, on passthrough, unchanged) payload.
	 *
	 * @throws ZgwUnknownResourceException When `$resource` has no registered translator.
	 * @throws ZgwVersionTranslationException When negotiation or translation fails
	 *                                        (a `status: failed` log record IS persisted first).
	 *
	 * @spec openspec/specs/zgw-version-translation/spec.md#requirement-persistence-and-observability-zgw-version-translation-log-req-004
	 */
	public function translate(string $resource, string $fromVersion, string $toVersion, array $payload): array {
		$request = $this->requestOf(resource: $resource, fromVersion: $fromVersion, toVersion: $toVersion, payload: $payload);

		$this->assertTranslatable(request: $request);
		if ($fromVersion === $toVersion) {
			$this->logOutcome(request: $request, status: 'passthrough');

			return $payload;
		}

		$this->negotiationService->assertImplementedVersion(version: $fromVersion);
		$this->negotiationService->assertImplementedVersion(version: $toVersion);

		return $this->translateLogged(request: $request);
	}//end translate()

	/**
	 * The translation request value object.
	 *
	 * @param string $resource The ZGW resource.
	 * @param string $fromVersion The version translated from.
	 * @param string $toVersion The version translated to.
	 * @param array $payload The payload to translate.
	 *
	 * @return ZgwTranslationRequest The request.
	 */
	private function requestOf(string $resource, string $fromVersion, string $toVersion, array $payload): ZgwTranslationRequest {
		$request = new ZgwTranslationRequest(resource: $resource, payload: $payload);
		$request->fromVersion = $fromVersion;
		$request->toVersion = $toVersion;

		return $request;
	}//end requestOf()

	/**
	 * Refuse an unknown version, then an unknown resource.
	 *
	 * @param ZgwTranslationRequest $request The translation.
	 *
	 * @return void
	 *
	 * @throws ZgwUnknownResourceException When the resource has no registered translator.
	 */
	private function assertTranslatable(ZgwTranslationRequest $request): void {
		$this->negotiationService->assertKnownVersion(version: $request->fromVersion);
		$this->negotiationService->assertKnownVersion(version: $request->toVersion);

		if (isset($this->translators[$request->resource]) === false) {
			throw new ZgwUnknownResourceException(
				message: 'Unknown ZGW resource "' . $request->resource . '" — supported resources are: '
					. implode(', ', $this->getSupportedResources()) . '.'
			);
		}
	}//end assertTranslatable()

	/**
	 * Translate with the resource's translator and log the outcome, a failure before it is rethrown.
	 *
	 * @param ZgwTranslationRequest $request The translation.
	 *
	 * @return array<string, mixed> The translated payload.
	 *
	 * @throws ZgwVersionTranslationException When the translation fails.
	 */
	private function translateLogged(ZgwTranslationRequest $request): array {
		$translator = $this->translators[$request->resource];

		try {
			$translated = $this->dispatch(request: $request, translator: $translator);
		} catch (ZgwVersionTranslationException $exception) {
			$this->logFailure(request: $request, exception: $exception);
			throw $exception;
		}

		$this->logOutcome(request: $request, status: 'success');

		return $translated;
	}//end translateLogged()

	/**
	 * Persist a `success` or `passthrough` log record.
	 *
	 * @param ZgwTranslationRequest $request The translation.
	 * @param string $status `success` or `passthrough`.
	 *
	 * @return void
	 */
	private function logOutcome(ZgwTranslationRequest $request, string $status): void {
		$this->persistLog(resource: $request->resource, fromVersion: $request->fromVersion, toVersion: $request->toVersion, status: $status, error: null);
	}//end logOutcome()

	/**
	 * Persist a `failed` log record with the failure's detail.
	 *
	 * @param ZgwTranslationRequest $request The translation.
	 * @param ZgwVersionTranslationException $exception The failure.
	 *
	 * @return void
	 */
	private function logFailure(ZgwTranslationRequest $request, ZgwVersionTranslationException $exception): void {
		$this->persistLog(
			resource: $request->resource,
			fromVersion: $request->fromVersion,
			toVersion: $request->toVersion,
			status: 'failed',
			error: $exception->getMessage()
		);
	}//end logFailure()

	/**
	 * Invoke the correct translator direction for a `1.0`↔`1.6` pair.
	 *
	 * @param ZgwTranslationRequest $request The translation: its payload and version pair.
	 * @param ZgwResourceTranslatorInterface $translator The resolved translator.
	 *
	 * @return array<string, mixed> The translated payload.
	 *
	 * @throws ZgwVersionTranslationException When `fromVersion`/`toVersion` is not a
	 *                                        supported `1.0`↔`1.6` pair (should be
	 *                                        unreachable once both are asserted
	 *                                        implemented, kept as a defensive guard).
	 */
	private function dispatch(ZgwTranslationRequest $request, ZgwResourceTranslatorInterface $translator): array {
		if ($request->fromVersion === ZgwVersionNegotiationService::VERSION_CANONICAL
			&& $request->toVersion === ZgwVersionNegotiationService::VERSION_STABILITY
		) {
			return $translator->translateToV16(payload: $request->payload);
		}

		if ($request->fromVersion === ZgwVersionNegotiationService::VERSION_STABILITY
			&& $request->toVersion === ZgwVersionNegotiationService::VERSION_CANONICAL
		) {
			return $translator->translateToV1x(payload: $request->payload);
		}

		throw new ZgwVersionTranslationException(
			message: 'Unsupported translation direction "' . $request->fromVersion . '" -> "' . $request->toVersion . '".'
		);

	}//end dispatch()

	/**
	 * Persist one `zgw_version_translation_log` record.
	 *
	 * Engine-written record; the schema is admin-only to write through the object API
	 * (99-audit-records-lockdown, integriq#2145).
	 *
	 * @param string $resource The ZGW resource slug.
	 * @param string $fromVersion The source version.
	 * @param string $toVersion The target version.
	 * @param string $status One of `success`, `passthrough`, `failed`.
	 * @param string|null $error The failure detail, when `$status === 'failed'`.
	 *
	 * @return void
	 *
	 * @spec openspec/specs/zgw-version-translation/spec.md#requirement-persistence-and-observability-zgw-version-translation-log-req-004
	 */
	private function persistLog(string $resource, string $fromVersion, string $toVersion, string $status, ?string $error): void {
		$this->objectService->saveObject(
			object: [
				'resource' => $resource,
				'fromVersion' => $fromVersion,
				'toVersion' => $toVersion,
				'status' => $status,
				'error' => $error,
				'translatedAt' => (new DateTime())->format('c'),
			],
			options: new ObjectSaveOptions(target: new ObjectFindTarget(register: self::REGISTER, schema: self::SCHEMA_LOG)),
			_rbac: false
		);

	}//end persistLog()
}//end class
