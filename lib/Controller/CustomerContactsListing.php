<?php

/**
 * The served VNG Klantinteracties `klantcontacten` resource, read half.
 *
 * Integriq holds no contact moments. It asks the apps that do through
 * {@see \OCA\Integriq\Event\CustomerContactsQueryEvent}, adds each klantcontact's
 * self `url`, and pages the result in the VNG envelope.
 *
 * @category Controller
 * @package  OCA\Integriq\Controller
 *
 * @author    Conduction Development Team <info@conduction.nl>
 * @copyright 2026 Conduction B.V.
 * @license   EUPL-1.2 https://joinup.ec.europa.eu/collection/eupl/eupl-text-eupl-12
 *
 * SPDX-FileCopyrightText: 2026 Conduction B.V. <info@conduction.nl>
 * SPDX-License-Identifier: EUPL-1.2
 *
 * @link https://www.conduction.nl
 *
 * @spec openspec/changes/klantcontacten-served/specs/vng-klantinteracties-adapter/spec.md#requirement-klantcontacten-are-served-from-the-apps-that-hold-contact-moments-req-005
 */

declare(strict_types=1);

namespace OCA\Integriq\Controller;

use OCA\Integriq\Event\CustomerContactsQueryEvent;
use OCP\EventDispatcher\IEventDispatcher;

/**
 * Lists and shows klantcontacten from the apps that answer the query event.
 *
 * @spec openspec/changes/klantcontacten-served/specs/vng-klantinteracties-adapter/spec.md#requirement-klantcontacten-are-served-from-the-apps-that-hold-contact-moments-req-005
 */
class CustomerContactsListing {

	/**
	 * The VNG default page size.
	 */
	public const PAGE_SIZE = 100;

	/**
	 * Constructor.
	 *
	 * @param IEventDispatcher $dispatcher Asks the apps that hold contact moments.
	 */
	public function __construct(
		private readonly IEventDispatcher $dispatcher,
	) {

	}//end __construct()

	/**
	 * One page of klantcontacten in the VNG envelope.
	 *
	 * @param string  $userId  The signed-in account the answer is for.
	 * @param string  $baseUrl The absolute URL of `/klantinteracties/api/v1`.
	 * @param integer $page    The 1-based page; anything below 1 reads as 1.
	 *
	 * @return array{status: int, body: array<string, mixed>}
	 *
	 * @spec openspec/changes/klantcontacten-served/specs/vng-klantinteracties-adapter/spec.md#requirement-klantcontacten-are-served-from-the-apps-that-hold-contact-moments-req-005
	 */
	public function index(string $userId, string $baseUrl, int $page=1): array {
		$page  = max(1, $page);
		$event = new CustomerContactsQueryEvent(userId: $userId, page: $page, pageSize: self::PAGE_SIZE);
		$this->dispatcher->dispatchTyped($event);

		$results = [];
		$count   = 0;
		foreach ($event->getAnswers() as $answer) {
			$count += $answer['count'];
			foreach ($answer['results'] as $contact) {
				$results[] = $this->withUrl(contact: $contact, baseUrl: $baseUrl);
			}
		}

		$list     = $baseUrl.'/klantcontacten';
		$next     = null;
		$previous = null;
		if (($page * self::PAGE_SIZE) < $count) {
			$next = $list.'?page='.($page + 1);
		}

		if ($page > 1) {
			$previous = $list.'?page='.($page - 1);
		}

		return [
			'status' => 200,
			'body'   => [
				'count'    => $count,
				'next'     => $next,
				'previous' => $previous,
				'results'  => $results,
			],
		];

	}//end index()

	/**
	 * One klantcontact by uuid, or a 404 problem when no app answers for it.
	 *
	 * @param string $userId  The signed-in account the answer is for.
	 * @param string $baseUrl The absolute URL of `/klantinteracties/api/v1`.
	 * @param string $uuid    The klantcontact.
	 *
	 * @return array{status: int, body: array<string, mixed>}
	 *
	 * @spec openspec/changes/klantcontacten-served/specs/vng-klantinteracties-adapter/spec.md#requirement-klantcontacten-are-served-from-the-apps-that-hold-contact-moments-req-005
	 */
	public function show(string $userId, string $baseUrl, string $uuid): array {
		$uuid = trim($uuid);
		if ($uuid !== '') {
			$event = new CustomerContactsQueryEvent(userId: $userId, page: 1, pageSize: 1, uuid: $uuid);
			$this->dispatcher->dispatchTyped($event);

			foreach ($event->getAnswers() as $answer) {
				foreach ($answer['results'] as $contact) {
					if ((string)($contact['uuid'] ?? '') === $uuid) {
						return ['status' => 200, 'body' => $this->withUrl(contact: $contact, baseUrl: $baseUrl)];
					}
				}
			}
		}

		return [
			'status' => 404,
			'body'   => [
				'type'   => 'NotFound',
				'code'   => 'not_found',
				'title'  => 'Niet gevonden.',
				'status' => 404,
				'detail' => 'No klantcontact with this uuid.',
			],
		];

	}//end show()

	/**
	 * The klantcontact with its self `url`.
	 *
	 * @param array<string, mixed> $contact The klantcontact as an app answered it.
	 * @param string               $baseUrl The absolute URL of `/klantinteracties/api/v1`.
	 *
	 * @return array<string, mixed>
	 */
	private function withUrl(array $contact, string $baseUrl): array {
		$contact['url'] = $baseUrl.'/klantcontacten/'.rawurlencode((string)($contact['uuid'] ?? ''));

		return $contact;

	}//end withUrl()
}//end class
