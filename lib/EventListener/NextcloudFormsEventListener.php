<?php

/**
 * Integriq Nextcloud Forms Submission EventListener.
 *
 * Normalizes the Forms app's submission-created event into the CloudEvents
 * `event` envelope, when the `forms` app is installed.
 *
 * @category EventListener
 * @package  OCA\Integriq\EventListener
 *
 * @author    Conduction Development Team <info@conduction.nl>
 * @copyright 2026 Conduction B.V.
 * @license   EUPL-1.2 https://joinup.ec.europa.eu/collection/eupl/eupl-text-eupl-12
 *
 * @link https://www.Integriq.nl
 *
 * @spec openspec/specs/nextcloud-event-triggers/spec.md#requirement-forms-submission-events-must-be-normalized-to-cloudevents-when-the-forms-app-is-installed-req-004
 *
 * SPDX-FileCopyrightText: 2026 Conduction B.V. <info@conduction.nl>
 * SPDX-License-Identifier: EUPL-1.2
 */

declare(strict_types=1);

namespace OCA\Integriq\EventListener;

use OCA\Forms\Events\FormSubmittedEvent;
use OCA\Integriq\Service\EventServiceInterface;
use OCP\EventDispatcher\Event;
use OCP\EventDispatcher\IEventListener;
use Psr\Log\LoggerInterface;

/**
 * Listener that normalizes a Forms submission-created event into a CloudEvent.
 *
 * Class names/accessors verified against the public `nextcloud/forms`
 * source (`lib/Events/{AbstractFormEvent,FormSubmittedEvent}.php`, `main`
 * branch, fetched during this change's implementation) rather than a live
 * installed instance (neither this repo's nor the checked server checkout
 * has the `forms` app present) — see `discovery.md`.
 * `Application::appEnabledForAnyone($appManager, 'forms')` gates registration in
 * `Application.php::register()` (REQ-004); this listener is never
 * constructed on an instance without the app.
 *
 * `FormSubmittedEvent` does not expose the submitted `Submission` entity via
 * a public getter — only `getForm()` (inherited from `AbstractFormEvent`,
 * always present) and, when available, `getWebhookSerializable()` (present
 * on BOTH of `AbstractFormEvent`'s conditional class bodies — the
 * `IWebhookCompatibleEvent`-implementing branch used on NC 30+ and the
 * plain-`Event` branch used on older NC — so it is effectively always
 * present regardless of NC version). This listener therefore reads
 * `getForm()` for `formId`/title, and defensively adds the submission
 * payload from `getWebhookSerializable()['submission']` when the method
 * exists.
 *
 * @spec openspec/specs/nextcloud-event-triggers/spec.md#requirement-forms-submission-events-must-be-normalized-to-cloudevents-when-the-forms-app-is-installed-req-004
 */
class NextcloudFormsEventListener implements IEventListener {

	/**
	 * The CloudEvents `source` this producer stamps on every event.
	 *
	 * @var string
	 */
	private const SOURCE = '/nextcloud/forms';

	/**
	 * CloudEvent type of a form submission.
	 *
	 * @var string
	 */
	private const TYPE = 'com.nextcloud.forms.submission.created';

	/**
	 * Constructor.
	 *
	 * @param EventServiceInterface $eventService Service for managing CloudEvents.
	 * @param LoggerInterface $logger Logger instance.
	 */
	public function __construct(
		private readonly EventServiceInterface $eventService,
		private readonly LoggerInterface $logger,
	) {

	}//end __construct()

	/**
	 * Handle a fired Forms submission event by normalizing and forwarding it.
	 *
	 * @param Event $event The incoming event.
	 *
	 * @return void
	 *
	 * @spec openspec/specs/nextcloud-event-triggers/spec.md#requirement-forms-submission-events-must-be-normalized-to-cloudevents-when-the-forms-app-is-installed-req-004
	 */
	public function handle(Event $event): void {
		if ($event instanceof FormSubmittedEvent === false || method_exists($event, 'getForm') === false) {
			return;
		}

		try {
			// Firehose gate: no configured subscriptions anywhere on this
			// instance means the outbound-webhooks capability is unused — do
			// not pay a persistence cost for every form submission fleet-wide.
			if ($this->eventService->hasActiveSubscriptions() === false) {
				return;
			}

			$this->eventService->handleNextcloudEvent(type: self::TYPE, payload: $this->payloadOf(form: $event->getForm(), event: $event));
		} catch (\Throwable $e) {
			// Broad catch is deliberate: this listener runs synchronously
			// inside the Forms submission operation that triggered it.
			$this->logFailure(exception: $e, event: $event);
		}

	}//end handle()

	/**
	 * The CloudEvent payload of a submission.
	 *
	 * @param object $form  The submitted-to form.
	 * @param Event  $event The form submitted event.
	 *
	 * @return array<string,mixed> The payload.
	 *
	 * @spec openspec/changes/archive/2026-11-29-nextcloud-event-hub-verification/tasks.md
	 */
	private function payloadOf(object $form, Event $event): array {
		$formId = (string)$form->getId();
		$submission = $this->submissionOf(event: $event);

		// REQ-004: the subject is the submission, not the form; a form has
		// many submissions and a subject filter must tell them apart. Only
		// when the event carries no submission does the form id stand in.
		$subject = $formId;
		if (is_array($submission) === true && isset($submission['id']) === true) {
			$subject = (string)$submission['id'];
		}

		return [
			'source' => self::SOURCE,
			'subject' => $subject,
			'data' => [
				'formId' => $formId,
				'formTitle' => $this->titleOf(form: $form),
				'submission' => $submission,
			],
		];
	}//end payloadOf()

	/**
	 * The submission the event serializes for webhooks, if it does.
	 *
	 * @param Event $event The form submitted event.
	 *
	 * @return mixed The submission, or null.
	 */
	private function submissionOf(Event $event): mixed {
		if (method_exists($event, 'getWebhookSerializable') === true) {
			return ($event->getWebhookSerializable()['submission'] ?? null);
		}

		return null;
	}//end submissionOf()

	/**
	 * The form's title, if the form has one.
	 *
	 * @param object $form The form.
	 *
	 * @return mixed The title, or null.
	 */
	private function titleOf(object $form): mixed {
		// Forms' Form serves getTitle() through Entity::__call: method_exists() is false for it.
		if (is_callable([$form, 'getTitle']) === true) {
			return $form->getTitle();
		}

		return null;
	}//end titleOf()

	/**
	 * Log a submission event that could not be processed.
	 *
	 * @param \Throwable $exception Why it failed.
	 * @param Event      $event     The submission event.
	 *
	 * @return void
	 */
	private function logFailure(\Throwable $exception, Event $event): void {
		$this->logger->error(
			'Failed to process Nextcloud Forms submission event: ' . $exception->getMessage(),
			[
				'exception' => $exception,
				'event' => get_class($event),
			]
		);
	}//end logFailure()
}//end class
