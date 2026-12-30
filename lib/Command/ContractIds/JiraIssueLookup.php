<?php

/**
 * Integriq JiraIssueLookup: asks the Jira source for the id and site of an issue by its key.
 *
 * @category Service
 * @package  OCA\Integriq\Command\ContractIds
 *
 * @author    Conduction Development Team <info@conduction.nl>
 * @copyright 2026 Conduction B.V.
 * @license   EUPL-1.2 https://joinup.ec.europa.eu/collection/eupl/eupl-text-eupl-12
 *
 * SPDX-License-Identifier: EUPL-1.2
 * SPDX-FileCopyrightText: 2026 Conduction B.V. <info@conduction.nl>
 *
 * @link https://github.com/ConductionNL/integriq
 *
 * @spec openspec/changes/crm-ids-on-contracts/specs/jira-tempo-sync/spec.md#requirement-existing-leads-and-tickets-are-cleaned
 */

declare(strict_types=1);

namespace OCA\Integriq\Command\ContractIds;

use OCA\Integriq\Service\ConnectionStoreInterface;
use OCA\Integriq\Service\SourceWebhook\SourceRequests;
use OCA\OpenRegister\Db\ObjectEntity;

/**
 * One read of `GET /rest/api/3/issue/{key}?fields=id` on the `jira-cloud` source.
 *
 * A lead or ticket written before its contract existed holds only the issue
 * key, while a `crm-issues` contract is matched on the issue id. This read
 * gives the id, and the site the issue lives on from its `self` address.
 *
 * @spec openspec/changes/crm-ids-on-contracts/specs/jira-tempo-sync/spec.md#requirement-existing-leads-and-tickets-are-cleaned
 */
class JiraIssueLookup {

	/**
	 * The Jira source of the atlassian-jira-tempo package.
	 *
	 * @var string
	 */
	public const SOURCE = 'jira-cloud';

	/**
	 * The source, once looked up; false when there is none.
	 *
	 * @var ObjectEntity|false|null
	 */
	private ObjectEntity|false|null $source = null;

	/**
	 * Constructor.
	 *
	 * @param ConnectionStoreInterface $connections Finds the source by slug.
	 * @param SourceRequests           $requests    Sends the read through the call engine.
	 */
	public function __construct(
		private readonly ConnectionStoreInterface $connections,
		private readonly SourceRequests $requests,
	) {
	}//end __construct()

	/**
	 * The issue's id and site, or null when Jira does not answer with one.
	 *
	 * @param string $key The issue key.
	 *
	 * @return array{id: string, site: string}|null The id and the site address without a trailing slash.
	 *
	 * @spec openspec/changes/crm-ids-on-contracts/specs/jira-tempo-sync/spec.md#requirement-existing-leads-and-tickets-are-cleaned
	 */
	public function find(string $key): ?array {
		$source = $this->source();
		if ($source === null || preg_match('/^[A-Z][A-Z0-9_]*-[0-9]+$/', $key) !== 1) {
			return null;
		}

		$answer = $this->requests->send(source: $source, request: ['method' => 'GET', 'path' => '/rest/api/3/issue/' . $key . '?fields=id']);
		$issueId = trim((string)($answer['body']['id'] ?? ''));
		if ($answer['error'] !== '' || $issueId === '') {
			return null;
		}

		return ['id' => $issueId, 'site' => self::siteOf(self: (string)($answer['body']['self'] ?? ''))];
	}//end find()

	/**
	 * The scheme and host of an issue's REST address, '' when it has none.
	 *
	 * @param string $self The issue's `self` address.
	 *
	 * @return string The site address.
	 *
	 * @spec openspec/changes/crm-ids-on-contracts/specs/jira-tempo-sync/spec.md#requirement-existing-leads-and-tickets-are-cleaned
	 */
	public static function siteOf(string $self): string {
		$scheme = parse_url($self, PHP_URL_SCHEME);
		$host   = parse_url($self, PHP_URL_HOST);
		if (is_string($scheme) === false || is_string($host) === false) {
			return '';
		}

		return $scheme . '://' . $host;
	}//end siteOf()

	/**
	 * The Jira source, looked up once.
	 *
	 * @return ObjectEntity|null The source, or null when it is not installed.
	 */
	private function source(): ?ObjectEntity {
		if ($this->source === null) {
			$this->source = ($this->connections->findSourceBySlug(slug: self::SOURCE) ?? false);
		}

		if ($this->source === false) {
			return null;
		}

		return $this->source;
	}//end source()
}//end class
