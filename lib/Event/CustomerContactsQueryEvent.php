<?php

/**
 * Integriq Klantcontacten Query Event.
 *
 * Dispatched once per read of the served VNG Klantinteracties `klantcontacten`
 * resource, so every app that holds contact moments can answer with them in the
 * VNG shape, without integriq ever reading another app's store (ADR-041).
 *
 * A listener reads with the signed-in account's own access checks. A listener
 * that cannot answer stays silent; the endpoint then lists nothing from it.
 *
 * @category Event
 * @package  OCA\Integriq\Event
 *
 * @author    Conduction Development Team <info@conduction.nl>
 * @copyright 2026 Conduction B.V.
 * @license   EUPL-1.2 https://joinup.ec.europa.eu/collection/eupl/eupl-text-eupl-12
 *
 * SPDX-FileCopyrightText: 2026 Conduction B.V. <info@conduction.nl>
 * SPDX-License-Identifier: EUPL-1.2
 *
 * @version GIT: <git_id>
 *
 * @link https://www.conduction.nl
 *
 * @spec openspec/changes/klantcontacten-served/specs/vng-klantinteracties-adapter/spec.md#requirement-klantcontacten-are-served-from-the-apps-that-hold-contact-moments-req-005
 */

declare(strict_types=1);

namespace OCA\Integriq\Event;

use OCP\EventDispatcher\Event;

/**
 * Asks every app that holds contact moments for one page of klantcontacten.
 *
 * @spec openspec/changes/klantcontacten-served/specs/vng-klantinteracties-adapter/spec.md#requirement-klantcontacten-are-served-from-the-apps-that-hold-contact-moments-req-005
 */
class CustomerContactsQueryEvent extends Event {

	/**
	 * The answers, keyed by app id.
	 *
	 * @var array<string, array{results: array<int, array<string, mixed>>, count: int}>
	 */
	private array $answers = [];

	/**
	 * Constructor.
	 *
	 * @param string      $userId   The signed-in account the answer is for; a listener answers only under it.
	 * @param integer     $page     The 1-based page asked for.
	 * @param integer     $pageSize The page size.
	 * @param string|null $uuid     One klantcontact asked for by uuid, or null for a list.
	 *
	 * @spec openspec/changes/klantcontacten-served/specs/vng-klantinteracties-adapter/spec.md#requirement-klantcontacten-are-served-from-the-apps-that-hold-contact-moments-req-005
	 */
	public function __construct(
		private readonly string $userId,
		private readonly int $page,
		private readonly int $pageSize,
		private readonly ?string $uuid=null,
	) {
		parent::__construct();

	}//end __construct()

	/**
	 * The signed-in account the answer is for.
	 *
	 * A listener reads under this account's access checks and stays silent when
	 * the account acting in the request is a different one.
	 *
	 * @return string The account id.
	 *
	 * @spec openspec/changes/klantcontacten-served/specs/vng-klantinteracties-adapter/spec.md#requirement-klantcontacten-are-served-from-the-apps-that-hold-contact-moments-req-005
	 */
	public function getUserId(): string {
		return $this->userId;

	}//end getUserId()

	/**
	 * The 1-based page asked for.
	 *
	 * @return integer The page.
	 *
	 * @spec openspec/changes/klantcontacten-served/specs/vng-klantinteracties-adapter/spec.md#requirement-klantcontacten-are-served-from-the-apps-that-hold-contact-moments-req-005
	 */
	public function getPage(): int {
		return $this->page;

	}//end getPage()

	/**
	 * The page size.
	 *
	 * @return integer The page size.
	 *
	 * @spec openspec/changes/klantcontacten-served/specs/vng-klantinteracties-adapter/spec.md#requirement-klantcontacten-are-served-from-the-apps-that-hold-contact-moments-req-005
	 */
	public function getPageSize(): int {
		return $this->pageSize;

	}//end getPageSize()

	/**
	 * The klantcontact asked for by uuid, or null when a list is asked.
	 *
	 * @return string|null The uuid.
	 *
	 * @spec openspec/changes/klantcontacten-served/specs/vng-klantinteracties-adapter/spec.md#requirement-klantcontacten-are-served-from-the-apps-that-hold-contact-moments-req-005
	 */
	public function getUuid(): ?string {
		return $this->uuid;

	}//end getUuid()

	/**
	 * Answer for one app: its klantcontacten on the asked page and its total.
	 *
	 * Each klantcontact is in the VNG shape and carries its `uuid`; integriq adds
	 * the self `url`.
	 *
	 * @param string                           $appId   The app id answering.
	 * @param array<int, array<string, mixed>> $results The klantcontacten on the asked page.
	 * @param integer                          $count   How many klantcontacten the app holds in total.
	 *
	 * @return void
	 *
	 * @spec openspec/changes/klantcontacten-served/specs/vng-klantinteracties-adapter/spec.md#requirement-klantcontacten-are-served-from-the-apps-that-hold-contact-moments-req-005
	 */
	public function answer(string $appId, array $results, int $count): void {
		$this->answers[$appId] = ['results' => array_values($results), 'count' => max(0, $count)];

	}//end answer()

	/**
	 * Every answer given, keyed by app id.
	 *
	 * @return array<string, array{results: array<int, array<string, mixed>>, count: int}> The answers.
	 *
	 * @spec openspec/changes/klantcontacten-served/specs/vng-klantinteracties-adapter/spec.md#requirement-klantcontacten-are-served-from-the-apps-that-hold-contact-moments-req-005
	 */
	public function getAnswers(): array {
		return $this->answers;

	}//end getAnswers()
}//end class
