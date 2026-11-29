<?php

/**
 * Integriq Customer Contacts Query Event.
 *
 * Dispatched once per read of the served VNG Klantinteracties `klantcontacten`
 * resource, so every app that holds contact moments can answer with them in the
 * VNG shape, without integriq ever reading another app's store (ADR-041).
 *
 * A listener reads under `$userId`'s own access checks and stays silent when the
 * account acting in the request is a different one. A listener that cannot
 * answer stays silent; the endpoint then lists nothing from it.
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

/**
 * Asks every app that holds contact moments for one page of klantcontacten.
 *
 * @spec openspec/changes/klantcontacten-served/specs/vng-klantinteracties-adapter/spec.md#requirement-klantcontacten-are-served-from-the-apps-that-hold-contact-moments-req-005
 */
class CustomerContactsQueryEvent extends \OCP\EventDispatcher\Event {

	/**
	 * The answers, keyed by app id: the klantcontacten on the asked page and the app's total.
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
		public readonly string $userId,
		public readonly int $page,
		public readonly int $pageSize,
		public readonly ?string $uuid=null,
	) {
	}//end __construct()

	/**
	 * Answer for one app. Each klantcontact is in the VNG shape with its `uuid`;
	 * integriq adds the self `url`.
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
