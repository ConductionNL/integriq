<?php

/**
 * Integriq Training Company Lookup Service.
 *
 * Answers "is this company a recognised training company (leerbedrijf)?"
 * from the `sbb` source an administrator configured. The source is read
 * through RegistrySourceGateway, so a source in mock mode answers from its
 * shipped response and nothing leaves the instance.
 *
 * The source answers a list of training companies under `leerbedrijven`,
 * each with `kvkNummer`, `erkenningsnummer` and `einddatumErkenning`. The
 * company asked for is picked from that list by its KVK number or its
 * erkenningsnummer, so a company the source does not list is `found: false`.
 *
 * @category EventListener
 * @package  OCA\Integriq\EventListener
 *
 * @author    Conduction Development Team <info@conduction.nl>
 * @copyright 2026 Conduction B.V.
 * @license   EUPL-1.2 https://joinup.ec.europa.eu/collection/eupl/eupl-text-eupl-12
 *
 * SPDX-License-Identifier: EUPL-1.2
 * SPDX-FileCopyrightText: 2026 Conduction B.V. <info@conduction.nl>
 *
 * @link https://conduction.nl
 *
 * @spec openspec/changes/archive/2026-11-28-sources-sbb-training-company-lookup/specs/training-company-lookup/spec.md#requirement-a-sibling-app-asks-whether-a-company-is-a-recognised-training-company-req-tcl-001
 */

declare(strict_types=1);

namespace OCA\Integriq\EventListener;

use OCA\Integriq\PropertySource\Exception\MissingSourceConfigurationException;
use OCA\Integriq\PropertySource\RegistrySourceGateway;
use OCA\Integriq\Service\ConnectionStoreInterface;
use OCA\OpenRegister\Db\ObjectEntity;
use Throwable;

/**
 * Looks a company up in the configured training company source.
 *
 * @spec openspec/changes/archive/2026-11-28-sources-sbb-training-company-lookup/specs/training-company-lookup/spec.md#requirement-a-sibling-app-asks-whether-a-company-is-a-recognised-training-company-req-tcl-001
 */
class TrainingCompanyLookupService {

	public const PROVIDER_ID = 'training-company-lookup';
	public const SOURCE_SBB  = 'sbb';
	public const ENDPOINT    = '/leerbedrijven';

	public const REFUSAL_UNKNOWN_SOURCE = 'unknown-source';
	public const REFUSAL_INVALID        = 'invalid-request';
	public const REFUSAL_NOT_AVAILABLE  = 'source-not-available';
	public const REFUSAL_DISABLED       = 'source-disabled';
	public const REFUSAL_UNAVAILABLE    = 'source-unavailable';

	/**
	 * The sources this lookup knows, by request name, to the slug of the source object.
	 *
	 * @var array<string,string>
	 */
	private const SOURCES = [self::SOURCE_SBB => 'sbb'];

	/**
	 * Constructor.
	 *
	 * @param ConnectionStoreInterface $connectionStore Finds the configured source.
	 * @param RegistrySourceGateway    $gateway         Reads the source, mock mode included.
	 */
	public function __construct(
		private readonly ConnectionStoreInterface $connectionStore,
		private readonly RegistrySourceGateway $gateway,
	) {
	}//end __construct()

	/**
	 * Look a company up.
	 *
	 * @param array<string,mixed> $request `source` and `number` (a KVK number or an erkenningsnummer).
	 *
	 * @return array{answer?: array{found: bool, erkenningNumber: ?string, endDate: ?string}, refusal?: array{code: string, reason: string}}
	 *
	 * @spec openspec/changes/archive/2026-11-28-sources-sbb-training-company-lookup/specs/training-company-lookup/spec.md#requirement-a-sibling-app-asks-whether-a-company-is-a-recognised-training-company-req-tcl-001
	 */
	public function lookup(array $request): array {
		$sourceName = (string)($request['source'] ?? '');
		$number     = trim((string)($request['number'] ?? ''));
		if (isset(self::SOURCES[$sourceName]) === false) {
			return self::refusal(code: self::REFUSAL_UNKNOWN_SOURCE, reason: 'No training company source is named "' . $sourceName . '".');
		}

		if ($number === '') {
			return self::refusal(code: self::REFUSAL_INVALID, reason: 'A KVK number or an erkenningsnummer is required.');
		}

		$slug   = self::SOURCES[$sourceName];
		$source = $this->connectionStore->findSourceBySlug(slug: $slug);
		if (($source instanceof ObjectEntity) === false) {
			return self::refusal(code: self::REFUSAL_NOT_AVAILABLE, reason: 'No ' . $sourceName . ' source is configured.');
		}

		if (($source->getObject()['isEnabled'] ?? true) === false) {
			return self::refusal(code: self::REFUSAL_DISABLED, reason: 'The ' . $sourceName . ' source is switched off.');
		}

		try {
			$body = $this->gateway->read(
				providerId: self::PROVIDER_ID,
				sourceSlug: $slug,
				endpoint: self::ENDPOINT,
				query: self::query(number: $number)
			);
		} catch (MissingSourceConfigurationException) {
			return self::refusal(code: self::REFUSAL_NOT_AVAILABLE, reason: 'No ' . $sourceName . ' source is configured.');
		} catch (Throwable) {
			return self::refusal(code: self::REFUSAL_UNAVAILABLE, reason: 'The ' . $sourceName . ' source did not answer.');
		}

		return ['answer' => self::answerFor(body: $body, number: $number)];
	}//end lookup()

	/**
	 * The query for a number: eight digits is a KVK number, anything else an erkenningsnummer.
	 *
	 * @param string $number The number asked for.
	 *
	 * @return array<string,string> The query parameters.
	 *
	 * @spec openspec/changes/archive/2026-11-28-sources-sbb-training-company-lookup/specs/training-company-lookup/spec.md#requirement-a-sibling-app-asks-whether-a-company-is-a-recognised-training-company-req-tcl-001
	 */
	public static function query(string $number): array {
		if (preg_match('/^\d{8}$/', $number) === 1) {
			return ['kvkNummer' => $number];
		}

		return ['erkenningsnummer' => $number];
	}//end query()

	/**
	 * Pick the company asked for out of the source's answer.
	 *
	 * @param array<string,mixed> $body   The decoded answer.
	 * @param string              $number The number asked for.
	 *
	 * @return array{found: bool, erkenningNumber: ?string, endDate: ?string}
	 *
	 * @spec openspec/changes/archive/2026-11-28-sources-sbb-training-company-lookup/specs/training-company-lookup/spec.md#requirement-a-sibling-app-asks-whether-a-company-is-a-recognised-training-company-req-tcl-001
	 */
	public static function answerFor(array $body, string $number): array {
		$companies = $body['leerbedrijven'] ?? [];
		if (is_array($companies) === false) {
			$companies = [];
		}

		foreach ($companies as $company) {
			if (is_array($company) === false || self::matches(company: $company, number: $number) === false) {
				continue;
			}

			return [
				'found'           => true,
				'erkenningNumber' => self::text(value: $company['erkenningsnummer'] ?? null),
				'endDate'         => self::date(value: $company['einddatumErkenning'] ?? null),
			];
		}

		return ['found' => false, 'erkenningNumber' => null, 'endDate' => null];
	}//end answerFor()

	/**
	 * Whether a listed company is the one asked for.
	 *
	 * @param array<string,mixed> $company A listed company.
	 * @param string              $number  The number asked for.
	 *
	 * @return bool True when its KVK number or erkenningsnummer is the number.
	 */
	private static function matches(array $company, string $number): bool {
		foreach (['kvkNummer', 'erkenningsnummer'] as $field) {
			$value = $company[$field] ?? null;
			if (is_scalar($value) === true && trim((string)$value) === $number) {
				return true;
			}
		}

		return false;
	}//end matches()

	/**
	 * A date as Y-m-d, or null when it is absent or unreadable.
	 *
	 * @param mixed $value The source's date.
	 *
	 * @return string|null The date.
	 */
	private static function date(mixed $value): ?string {
		if (is_string($value) === false || preg_match('/^(\d{4}-\d{2}-\d{2})/', $value, $match) !== 1) {
			return null;
		}

		[$year, $month, $day] = array_map('intval', explode('-', $match[1]));
		if (checkdate($month, $day, $year) === false) {
			return null;
		}

		return $match[1];
	}//end date()

	/**
	 * A scalar as a non-empty string, or null.
	 *
	 * @param mixed $value The source's value.
	 *
	 * @return string|null The text.
	 */
	private static function text(mixed $value): ?string {
		if (is_scalar($value) === false || trim((string)$value) === '') {
			return null;
		}

		return trim((string)$value);
	}//end text()

	/**
	 * A refusal result.
	 *
	 * @param string $code   The code.
	 * @param string $reason The reason.
	 *
	 * @return array{refusal: array{code: string, reason: string}}
	 */
	private static function refusal(string $code, string $reason): array {
		return ['refusal' => ['code' => $code, 'reason' => $reason]];
	}//end refusal()
}//end class
