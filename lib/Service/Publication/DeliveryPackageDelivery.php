<?php

/**
 * Integriq DeliveryPackageDelivery.
 *
 * Delivers a built package through its configured source and reads the
 * register's reference from the answer (change publication-regime-mappings-from-decidiq).
 *
 * @category Service
 * @package  OCA\Integriq\Service\Publication
 *
 * @author    Conduction Development Team <info@conduction.nl>
 * @copyright 2026 Conduction B.V.
 * @license   EUPL-1.2 https://joinup.ec.europa.eu/collection/eupl/eupl-text-eupl-12
 *
 * SPDX-FileCopyrightText: 2026 Conduction B.V. <info@conduction.nl>
 * SPDX-License-Identifier: EUPL-1.2
 *
 * @link https://conduction.nl
 */

declare(strict_types=1);

namespace OCA\Integriq\Service\Publication;

use OCA\Integriq\Service\CallServiceInterface;
use OCA\Integriq\Service\ConnectionStoreInterface;
use Psr\Log\LoggerInterface;
use Throwable;

/**
 * One delivery: POST the package to the source its `sourceSlug` names.
 *
 * A 2xx answer that carries a reference delivers the package; no source, a
 * failed call, a non-2xx answer or an answer without a reference is a
 * delivery error. The source, the endpoint on it and the answer field that
 * holds the reference are package data, so the real register is an
 * environment matter and tests run against a stubbed source.
 *
 * @spec openspec/changes/publication-regime-mappings-from-decidiq/specs/woo-index-mapping/spec.md#requirement-a-delivery-package-carries-sealed-document-versions-to-the-national-register-req-woom-006
 */
class DeliveryPackageDelivery {

	/**
	 * The answer field that holds the register's reference when the package names none.
	 */
	public const DEFAULT_REFERENCE_FIELD = 'reference';

	/**
	 * Constructor.
	 *
	 * @param ConnectionStoreInterface $connections Finds the source by slug.
	 * @param CallServiceInterface     $calls       Makes the call.
	 * @param LoggerInterface          $logger      Logger.
	 */
	public function __construct(
		private readonly ConnectionStoreInterface $connections,
		private readonly CallServiceInterface $calls,
		private readonly LoggerInterface $logger,
	) {

	}//end __construct()

	/**
	 * Deliver a package.
	 *
	 * @param array<string,mixed> $package The package data.
	 * @param string              $uuid    The package's uuid.
	 *
	 * @return array{reference: string, error: string} The register's reference, or why there is none.
	 *
	 * @spec openspec/changes/publication-regime-mappings-from-decidiq/specs/woo-index-mapping/spec.md#requirement-a-delivery-package-carries-sealed-document-versions-to-the-national-register-req-woom-006
	 */
	public function deliver(array $package, string $uuid): array {
		$slug = trim((string)($package['sourceSlug'] ?? ''));
		$source = null;
		if ($slug !== '') {
			$source = $this->connections->findSourceBySlug(slug: $slug);
		}

		if ($source === null) {
			return ['reference' => '', 'error' => sprintf('No delivery source is configured under "%s".', $slug)];
		}

		try {
			$callLog = $this->calls->call(
				source: $this->connections->readSourceRaw(source: $source),
				endpoint: (string)($package['deliveryEndpoint'] ?? ''),
				method: 'POST',
				config: ['json' => $this->payload(package: $package, uuid: $uuid)]
			);
		} catch (Throwable $failure) {
			$this->logger->warning('[integriq] delivery of package ' . $uuid . ' through "' . $slug . '" failed: ' . $failure->getMessage());
			return ['reference' => '', 'error' => 'The delivery call failed: ' . $failure->getMessage()];
		}

		return $this->outcome(data: (array)$callLog->getObject(), field: trim((string)($package['remoteReferenceField'] ?? '')));

	}//end deliver()

	/**
	 * What is sent: the package's identity and its sealed versions.
	 *
	 * @param array<string,mixed> $package The package data.
	 * @param string              $uuid    The package's uuid.
	 *
	 * @return array<string,mixed>
	 */
	private function payload(array $package, string $uuid): array {
		return [
			'package' => $uuid,
			'title' => (string)($package['title'] ?? ''),
			'document' => (string)($package['document'] ?? ''),
			'versions' => array_values(array_map('strval', (array)($package['versions'] ?? []))),
		];

	}//end payload()

	/**
	 * The reference a call log's answer carries, or the error.
	 *
	 * @param array<string,mixed> $data  The call log's object.
	 * @param string              $field The answer field that holds the reference.
	 *
	 * @return array{reference: string, error: string}
	 */
	private function outcome(array $data, string $field): array {
		$status = (int)($data['statusCode'] ?? $data['response']['statusCode'] ?? 0);
		$body = ($data['response']['body'] ?? null);
		if (is_string($body) === true) {
			$body = json_decode($body, true);
		}

		$body = (array)($body ?? []);
		if ($status < 200 || $status > 299) {
			$reason = ($body['title'] ?? $body['detail'] ?? $body['error'] ?? sprintf('The register answered HTTP %d.', $status));
			return ['reference' => '', 'error' => (string)$reason];
		}

		if ($field === '') {
			$field = self::DEFAULT_REFERENCE_FIELD;
		}

		$reference = $body[$field] ?? '';
		if (is_scalar($reference) === false || trim((string)$reference) === '') {
			return ['reference' => '', 'error' => sprintf('The register accepted the package but its answer has no "%s".', $field)];
		}

		return ['reference' => trim((string)$reference), 'error' => ''];

	}//end outcome()
}//end class
