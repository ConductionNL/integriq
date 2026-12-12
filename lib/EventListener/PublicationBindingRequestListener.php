<?php

/**
 * Integriq PublicationBindingRequestListener.
 *
 * Answers a sibling app's request for the publication category of an object
 * type, or for the organisation identifier of a governance body, from the
 * bindings an administrator keeps (change publication-regime-mappings-from-decidiq).
 *
 * @category EventListener
 * @package  OCA\Integriq\EventListener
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

namespace OCA\Integriq\EventListener;

use OCA\Integriq\Event\MappingExecutionRequestedEvent;
use OCA\Integriq\Service\Publication\PublicationBindingTable;
use OCP\EventDispatcher\Event;
use OCP\EventDispatcher\IEventListener;
use Psr\Log\LoggerInterface;
use Throwable;

/**
 * The two binding requests, answered through MappingExecutionRequestedEvent.
 *
 * `publication-category` takes `{schema, object}` and answers
 * `{category, label, binding}`; `organisation-identifier` takes `{body}` and
 * answers `{identifier, label, binding}`. A request with no active binding is
 * refused `not-found` and never answered with a default; a binding that does
 * not list the asking app in `callableBy` is refused `not-allowed`. Every
 * other slug is left to MappingExecutionRequestedListener. Registered ahead of
 * it, so a binding request never reaches the mapping lookup.
 *
 * @template-implements IEventListener<Event>
 *
 * @spec openspec/changes/publication-regime-mappings-from-decidiq/specs/woo-index-mapping/spec.md#requirement-an-object-type-is-bound-to-a-publication-category-req-woom-004
 */
class PublicationBindingRequestListener implements IEventListener {

	/**
	 * The slug a sibling asks for the publication category of an object under.
	 */
	public const SLUG_CATEGORY = 'publication-category';

	/**
	 * The slug a sibling asks for the organisation identifier of a body under.
	 */
	public const SLUG_IDENTIFIER = 'organisation-identifier';

	/**
	 * Constructor.
	 *
	 * @param PublicationBindingTable $table  The binding rows.
	 * @param LoggerInterface         $logger Logger.
	 */
	public function __construct(
		private readonly PublicationBindingTable $table,
		private readonly LoggerInterface $logger,
	) {

	}//end __construct()

	/**
	 * Answer a binding request, or leave the event alone.
	 *
	 * @param Event $event The event.
	 *
	 * @return void
	 *
	 * @spec openspec/changes/publication-regime-mappings-from-decidiq/specs/woo-index-mapping/spec.md#requirement-an-object-type-is-bound-to-a-publication-category-req-woom-004
	 * @spec openspec/changes/publication-regime-mappings-from-decidiq/specs/woo-index-mapping/spec.md#requirement-a-governance-body-is-bound-to-its-national-organisation-identifier-req-woom-005
	 */
	public function handle(Event $event): void {
		$slug = '';
		if ($event instanceof MappingExecutionRequestedEvent) {
			$slug = $event->getMappingSlug();
		}

		if (in_array($slug, [self::SLUG_CATEGORY, self::SLUG_IDENTIFIER], true) === false) {
			return;
		}

		try {
			$this->answer(event: $event, slug: $slug);
		} catch (Throwable $failure) {
			$this->logger->warning(
				'[integriq] binding request "' . $slug . '" failed for ' . $event->getSourceApp()
				. ' (correlation ' . $event->getCorrelationId() . '): ' . $failure->getMessage()
			);
			$event->refuse(reason: sprintf('The binding request "%s" failed.', $slug), code: 'failed');
		}

	}//end handle()

	/**
	 * Look the binding up and answer, or refuse.
	 *
	 * @param MappingExecutionRequestedEvent $event The request.
	 * @param string                         $slug  One of the SLUG_* values.
	 *
	 * @return void
	 *
	 * @spec openspec/changes/publication-regime-mappings-from-decidiq/specs/woo-index-mapping/spec.md#requirement-an-object-type-is-bound-to-a-publication-category-req-woom-004
	 */
	private function answer(MappingExecutionRequestedEvent $event, string $slug): void {
		$input = $event->getInput();
		$body = (string)($input['body'] ?? '');
		$row = null;
		$subject = sprintf('governance body "%s"', $body);
		if ($slug === self::SLUG_IDENTIFIER) {
			$row = $this->table->identifierFor(body: $body);
		}

		if ($slug === self::SLUG_CATEGORY) {
			$schema = (string)($input['schema'] ?? '');
			$row = $this->table->categoryFor(schema: $schema, object: (array)($input['object'] ?? []));
			$subject = sprintf('object type "%s"', $schema);
		}

		if ($row === null) {
			$event->refuse(reason: sprintf('No active binding for the %s.', $subject), code: 'not-found');
			return;
		}

		if (in_array($event->getSourceApp(), (array)($row['callableBy'] ?? []), true) === false) {
			$event->refuse(
				reason: sprintf('The binding for the %s does not list "%s" in callableBy.', $subject, $event->getSourceApp()),
				code: 'not-allowed'
			);
			return;
		}

		$event->setOutput($this->output(slug: $slug, row: $row));

	}//end answer()

	/**
	 * The answer for a matched row.
	 *
	 * @param string              $slug One of the SLUG_* values.
	 * @param array<string,mixed> $row  The matched binding.
	 *
	 * @return array<string,string>
	 */
	private function output(string $slug, array $row): array {
		if ($slug === self::SLUG_CATEGORY) {
			return [
				'category' => (string)($row['category'] ?? ''),
				'label' => (string)($row['label'] ?? ''),
				'binding' => (string)($row['id'] ?? ''),
			];
		}

		return [
			'identifier' => (string)($row['identifier'] ?? ''),
			'label' => (string)($row['label'] ?? ''),
			'binding' => (string)($row['id'] ?? ''),
		];

	}//end output()
}//end class
