<?php

/**
 * Where the next page of a synchronization's source starts, as plain JSON.
 *
 * @category Service
 * @package  OCA\Integriq\Service\Synchronization
 *
 * @author    Conduction Development Team <info@conduction.nl>
 * @copyright 2026 Conduction B.V.
 * @license   EUPL-1.2 https://joinup.ec.europa.eu/collection/eupl/eupl-text-eupl-12
 *
 * SPDX-License-Identifier: EUPL-1.2
 * SPDX-FileCopyrightText: 2026 Conduction B.V. <info@conduction.nl>
 *
 * @link https://www.integriq.nl
 *
 * @spec openspec/changes/source-paginate-page-at-a-time/specs/flow-sync-steps/spec.md#requirement-a-synchronization-reads-one-page-from-a-cursor-req-spp-001
 */

declare(strict_types=1);

namespace OCA\Integriq\Service\Synchronization;

/**
 * The position of a page read, carried between page reads by whoever drives them (a flow loop).
 *
 * It holds only what paging changes, never the request's headers or its
 * configured query, so it can sit in a run log without carrying a credential:
 *
 * - `page`: the page number;
 * - `endpoint`: the next URL, for a source that pages by `next` link or `Link` header;
 * - `token`: the page token, for a source that pages by body token;
 * - `lastPage`: the page count a `Link: rel="last"` header or a body total announced;
 * - `watermark`: the incremental cursor the first page was read with, so every
 *   page of one read asks for the same window even when the stored cursor moves;
 * - `resumeFrom`: the highest `cursorField` value of the pages read so far, so a read whose
 *   `token` the source stopped accepting can start again from that date.
 */
final class SourcePageCursor {

	/**
	 * Describe a position.
	 *
	 * @param int         $page             The page number, from 1.
	 * @param string|null $endpoint         The next URL, or null to keep the configured endpoint.
	 * @param bool|null   $usesNextEndpoint Whether the source pages by next URL; null when not yet known.
	 * @param string|null $token            The page token, or null.
	 * @param int|null    $lastPage         The announced page count, or null.
	 * @param mixed       $watermark        The incremental cursor of the read, or null.
	 *
	 * @spec openspec/changes/source-paginate-page-at-a-time/specs/flow-sync-steps/spec.md#requirement-a-synchronization-reads-one-page-from-a-cursor-req-spp-001
	 */
	public function __construct(
		public readonly int $page=1,
		public readonly ?string $endpoint=null,
		public readonly ?bool $usesNextEndpoint=null,
		public readonly ?string $token=null,
		public readonly ?int $lastPage=null,
		public readonly mixed $watermark=null,
	) {
	}//end __construct()

	/**
	 * The highest cursor value read so far, set through {@see self::withResumeFrom()}.
	 *
	 * @var string|null
	 */
	private ?string $resumeFrom = null;

	/**
	 * The highest `cursorField` value read so far, or null.
	 *
	 * @return string|null
	 *
	 * @spec openspec/changes/page-token-refused-resume/specs/flow-sync-steps/spec.md#requirement-a-refused-page-token-resumes-the-read-by-date-req-spp-010
	 */
	public function resumeFrom(): ?string {
		return $this->resumeFrom;
	}//end resumeFrom()

	/**
	 * This position with the highest cursor value read so far.
	 *
	 * @param string|null $resumeFrom The value, or null for none.
	 *
	 * @return self A copy carrying the value.
	 *
	 * @spec openspec/changes/page-token-refused-resume/specs/flow-sync-steps/spec.md#requirement-a-refused-page-token-resumes-the-read-by-date-req-spp-010
	 */
	public function withResumeFrom(?string $resumeFrom): self {
		$copy = new self(
			page: $this->page,
			endpoint: $this->endpoint,
			usesNextEndpoint: $this->usesNextEndpoint,
			token: $this->token,
			lastPage: $this->lastPage,
			watermark: $this->watermark
		);
		$copy->resumeFrom = $resumeFrom;

		return $copy;
	}//end withResumeFrom()

	/**
	 * Read a cursor from its JSON form; null or an empty array is the first page.
	 *
	 * @param array<string, mixed>|null $cursor The cursor as a previous read returned it.
	 *
	 * @return self|null The position, or null for the first page.
	 *
	 * @spec openspec/changes/source-paginate-page-at-a-time/specs/flow-sync-steps/spec.md#requirement-a-synchronization-reads-one-page-from-a-cursor-req-spp-001
	 */
	public static function fromArray(?array $cursor): ?self {
		if ($cursor === null || $cursor === []) {
			return null;
		}

		$at = new self(
			page: max(1, (int)($cursor['page'] ?? 1)),
			endpoint: self::text(value: ($cursor['endpoint'] ?? null)),
			usesNextEndpoint: self::flag(value: ($cursor['usesNextEndpoint'] ?? null)),
			token: self::text(value: ($cursor['token'] ?? null)),
			lastPage: self::count(value: ($cursor['lastPage'] ?? null)),
			watermark: ($cursor['watermark'] ?? null)
		);

		return $at->withResumeFrom(resumeFrom: self::text(value: ($cursor['resumeFrom'] ?? null)));
	}//end fromArray()

	/**
	 * The cursor as JSON, without the keys that are not set.
	 *
	 * @return array<string, mixed> The JSON form.
	 *
	 * @spec openspec/changes/source-paginate-page-at-a-time/specs/flow-sync-steps/spec.md#requirement-a-synchronization-reads-one-page-from-a-cursor-req-spp-001
	 */
	public function toArray(): array {
		return array_filter(
			[
				'page' => $this->page,
				'endpoint' => $this->endpoint,
				'usesNextEndpoint' => $this->usesNextEndpoint,
				'token' => $this->token,
				'lastPage' => $this->lastPage,
				'watermark' => $this->watermark,
				'resumeFrom' => $this->resumeFrom,
			],
			static fn (mixed $value): bool => $value !== null
		);
	}//end toArray()

	/**
	 * A non-empty string, or null.
	 *
	 * @param mixed $value The value.
	 *
	 * @return string|null
	 */
	private static function text(mixed $value): ?string {
		if (is_scalar($value) === false || (string)$value === '') {
			return null;
		}

		return (string)$value;
	}//end text()

	/**
	 * A boolean, or null.
	 *
	 * @param mixed $value The value.
	 *
	 * @return bool|null
	 */
	private static function flag(mixed $value): ?bool {
		if (is_bool($value) === false) {
			return null;
		}

		return $value;
	}//end flag()

	/**
	 * A positive whole number, or null.
	 *
	 * @param mixed $value The value.
	 *
	 * @return int|null
	 */
	private static function count(mixed $value): ?int {
		if (is_numeric($value) === false || (int)$value < 1) {
			return null;
		}

		return (int)$value;
	}//end count()
}//end class
