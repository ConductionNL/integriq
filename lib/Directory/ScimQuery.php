<?php

/**
 * Reads the list, filter and PATCH parameters of a SCIM request.
 *
 * SPDX-FileCopyrightText: 2026 Conduction B.V. <info@conduction.nl>
 * SPDX-License-Identifier: EUPL-1.2
 *
 * @category Directory
 * @package  OCA\Integriq\Directory
 *
 * @author    Conduction Development Team <info@conduction.nl>
 * @copyright 2026 Conduction B.V.
 * @license   EUPL-1.2 https://joinup.ec.europa.eu/collection/eupl/eupl-text-eupl-12
 *
 * @link https://www.Integriq.nl
 *
 * @spec openspec/changes/archive/2026-10-07-directory-and-group-sync/specs/directory-sync/spec.md
 */

declare(strict_types=1);

namespace OCA\Integriq\Directory;

use OCP\IRequest;

/**
 * The query-string and body reading of the SCIM routes, kept out of the controller.
 */
final class ScimQuery {

	/**
	 * The page size used when the caller names none, or names one we cannot read.
	 *
	 * @var integer
	 */
	private const DEFAULT_PAGE_SIZE = 100;

	/**
	 * Set up with the request to read.
	 *
	 * @param IRequest $request The request.
	 */
	public function __construct(
		private readonly IRequest $request,
	) {

	}//end __construct()

	/**
	 * The caller's `count`, validated rather than silently coerced.
	 *
	 * `(int)$request->getParam('count', 100)` looked safe and was not. NC's
	 * `getParam()` returns the default only when the key is ABSENT, so
	 * `?count=` present-but-empty yields `''`, and PHP maps `''`, `'abc'`,
	 * `'undefined'` and `'null'` all to `0`. Once the page-size clamp moved above
	 * the exact-filter branch, that `0` began short-circuiting the lookup an
	 * identity system runs before deciding whether to create an account — so a
	 * client emitting a blank or malformed `count` was told the account does not
	 * exist and would create a duplicate, with nothing logged and nothing thrown
	 * (integriq#2104 review 5276350047).
	 *
	 * An absent or blank value takes the default; any other non-numeric value
	 * answers null, which the list routes refuse with 400 `invalidValue` (#2116).
	 * `count=0` and `count=-1` stay deliberate caller choices, which RFC 7644
	 * §3.4.2.4 defines: a negative value SHALL be read as 0, and 0 returns no
	 * resources.
	 *
	 * Shared by both list routes so the pair cannot drift apart.
	 *
	 * @return integer|null The requested page size, the default when none was given, or null when unreadable.
	 *
	 * @spec openspec/changes/harden-scim-consumer-authorization/specs/directory-sync/spec.md#requirement-scim-provisioning-creates-changes-and-deactivates-accounts-req-ds-003
	 */
	public function requestedCount(): ?int {
		$raw = $this->request->getParam('count');
		if ($raw === null || (is_string($raw) === true && trim($raw) === '')) {
			return self::DEFAULT_PAGE_SIZE;
		}

		// A value that is there and is no number is refused (RFC 7644 §3.12
		// invalidValue, #2116), so a client learns its request was malformed
		// instead of silently getting the default page.
		if (is_numeric($raw) === false) {
			return null;
		}

		return (int)$raw;

	}//end requestedCount()

	/**
	 * One resource cut to the caller's `attributes` or `excludedAttributes` (RFC 7644 §3.4.2.5, #2116).
	 *
	 * `attributes` keeps only the named attributes, `excludedAttributes` drops
	 * the named ones; `attributes` wins when both are sent. `id` and `schemas`
	 * are always returned. Names match case-insensitively, and a sub-attribute
	 * (`emails.value`) keeps or drops its whole top-level attribute.
	 *
	 * @param array<string,mixed> $resource The resource.
	 *
	 * @return array<string,mixed> The resource with only the selected attributes.
	 *
	 * @spec openspec/changes/archive/2026-10-07-directory-and-group-sync/specs/directory-sync/spec.md#requirement-scim-provisioning-creates-changes-and-deactivates-accounts-req-ds-003
	 */
	public function selectAttributes(array $resource): array {
		$keep = $this->attributeList(param: 'attributes');
		$drop = $this->attributeList(param: 'excludedAttributes');
		if ($keep === [] && $drop === []) {
			return $resource;
		}

		$selected = [];
		foreach ($resource as $name => $value) {
			$key = strtolower((string)$name);
			if (in_array($key, ['id', 'schemas'], true) === true) {
				$selected[$name] = $value;
				continue;
			}

			if ($keep !== []) {
				if (in_array($key, $keep, true) === true) {
					$selected[$name] = $value;
				}

				continue;
			}

			if (in_array($key, $drop, true) === false) {
				$selected[$name] = $value;
			}
		}//end foreach

		return $selected;

	}//end selectAttributes()

	/**
	 * A comma-separated attribute list parameter as lower-case top-level names.
	 *
	 * @param string $param The request parameter.
	 *
	 * @return string[] The names, empty when the parameter is absent or blank.
	 *
	 * @spec openspec/changes/archive/2026-10-07-directory-and-group-sync/specs/directory-sync/spec.md#requirement-scim-provisioning-creates-changes-and-deactivates-accounts-req-ds-003
	 */
	public function attributeList(string $param): array {
		$raw = $this->request->getParam($param);
		if (is_string($raw) === false || trim($raw) === '') {
			return [];
		}

		$names = [];
		foreach (explode(',', $raw) as $name) {
			$name = $this->topLevelName(raw: $name);
			if ($name !== '') {
				$names[] = $name;
			}
		}

		return array_values(array_unique($names));

	}//end attributeList()

	/**
	 * The top-level attribute a requested name refers to.
	 *
	 * A URN-qualified name ends in its attribute; a sub-attribute keeps its parent.
	 *
	 * @param string $raw One name as the client sent it.
	 *
	 * @return string The lower-cased attribute name, empty when none.
	 */
	private function topLevelName(string $raw): string {
		$name = strtolower(trim($raw));
		$name = substr($name, (int)strrpos(':'.$name, ':'));

		return explode('.', $name)[0];

	}//end topLevelName()

	/**
	 * The caller's 1-based `startIndex` (RFC 7644 §3.4.2.4): a value below 1, or
	 * none that reads as a number, is read as 1.
	 *
	 * @return integer The start index, at least 1.
	 *
	 * @spec openspec/changes/archive/2026-10-07-directory-and-group-sync/specs/directory-sync/spec.md#requirement-scim-provisioning-creates-changes-and-deactivates-accounts-req-ds-003
	 */
	public function requestedStartIndex(): int {
		$raw = $this->request->getParam('startIndex');
		if (is_numeric($raw) === false) {
			return 1;
		}

		return max(1, (int)$raw);

	}//end requestedStartIndex()

	/**
	 * Read an exact-match value out of a SCIM `filter` query parameter.
	 *
	 * Only the `eq` form is honoured, which is the one an identity system uses
	 * to look an account up before deciding to create it.
	 *
	 * @param string $attribute The SCIM attribute name.
	 *
	 * @return string The value, or the empty string when the filter does not name it.
	 *
	 * @spec openspec/changes/archive/2026-10-07-directory-and-group-sync/specs/directory-sync/spec.md#requirement-scim-provisioning-creates-changes-and-deactivates-accounts-req-ds-003
	 */
	public function filterValue(string $attribute): string {
		$filter = (string)$this->request->getParam('filter', '');
		if ($filter === '') {
			return '';
		}

		$pattern = '/^' . preg_quote($attribute, '/') . '\s+eq\s+"([^"]*)"$/i';
		if (preg_match($pattern, trim($filter), $matches) === 1) {
			return $matches[1];
		}

		return '';

	}//end filterValue()

	/**
	 * Flatten a SCIM PATCH body into the resource shape upsertUser reads.
	 *
	 * @param array<string,mixed> $body The request body.
	 *
	 * @return array<string,mixed> The resource fields the patch sets.
	 *
	 * @spec openspec/changes/archive/2026-10-07-directory-and-group-sync/specs/directory-sync/spec.md#requirement-scim-provisioning-creates-changes-and-deactivates-accounts-req-ds-003
	 */
	public function normalisePatch(array $body): array {
		$operations = ($body['Operations'] ?? $body['operations'] ?? null);
		if (is_array($operations) === false) {
			return $body;
		}

		$resource = [];
		foreach ($operations as $operation) {
			if (is_array($operation) === false) {
				continue;
			}

			$path = (string)($operation['path'] ?? '');
			$value = ($operation['value'] ?? null);

			if ($path === '' && is_array($value) === true) {
				$resource = array_merge($resource, $value);
				continue;
			}

			if ($path !== '') {
				$resource[$path] = $value;
			}
		}

		return $resource;

	}//end normalisePatch()
}//end class
