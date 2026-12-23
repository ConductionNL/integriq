<?php

/**
 * Keeps a source's webhook registration at the provider in step with its configuration.
 *
 * @category Service
 * @package  OCA\Integriq\Service\SourceWebhook
 *
 * @author    Conduction Development Team <info@conduction.nl>
 * @copyright 2026 Conduction B.V.
 * @license   EUPL-1.2 https://joinup.ec.europa.eu/collection/eupl/eupl-text-eupl-12
 *
 * @version GIT: <git_id>
 *
 * @link https://www.Integriq.nl
 *
 * SPDX-FileCopyrightText: 2026 Conduction B.V. <info@conduction.nl>
 * SPDX-License-Identifier: EUPL-1.2
 */

declare(strict_types=1);

namespace OCA\Integriq\Service\SourceWebhook;

use OCA\Integriq\Service\ConnectionStoreInterface;
use OCA\OpenRegister\Db\ObjectEntity;

/**
 * The registration lifecycle of `source.configuration.webhook`:
 *
 * - `flow`: the flow whose webhook trigger address is registered (or `url`, a fixed address);
 * - `variables`: values the templates may use, such as a project list;
 * - `secret`: an optional credential reference whose secret the templates send as `{{ secret }}`;
 * - `registration`: `create`, `read`, `refresh` (`when` `{path, equals}`), `delete` requests,
 *   `idPath` and `idPattern` (where the answer holds the id), `perEvent` (one registration per
 *   event, `{{ event }}`), `perValue` (a context path such as `variables.repositories`: one
 *   registration per value, `{{ key }}`), `secretFrom` (`{path, credentialRef}`: a secret the provider answers,
 *   written to the broker) and `fingerprint` (the context paths whose change re-registers;
 *   by default the rendered create requests);
 * - `state`: `{ids, fingerprint}`, written by this class. Never a secret.
 *
 * Active means the source is enabled, the flow exists and is enabled, the run is not a
 * dry run and the caller did not switch it off. Active and unchanged: kept (and refreshed
 * when `refresh.when` holds). Active and changed: removed and registered again. Not active:
 * removed. A removal the provider refuses keeps its id for the next pass; 404 counts as gone.
 * `requires` (variable names that must not be empty) and `refusals` (an explanation per
 * HTTP status of a refused create) are read by {@see RegistrationRules}.
 *
 * A flow catalogue that cannot be read is not "absent": the pass answers `flow-unreadable`
 * and leaves the registration and its state alone.
 *
 * @spec openspec/changes/source-webhook-registration/specs/source-webhooks/spec.md#requirement-a-source-registers-its-webhook-at-the-provider-from-configuration-req-swh-001
 */
final class WebhookRegistration {
	/**
	 * The state key of a registration that is not per event.
	 */
	public const SINGLE = 'default';

	/**
	 * Refreshes kept registrations.
	 *
	 * @var WebhookRefresh
	 */
	private readonly WebhookRefresh $refresher;

	/**
	 * Deletes registrations at the provider.
	 *
	 * @var WebhookDeletes
	 */
	private readonly WebhookDeletes $deletes;

	/**
	 * Reads the package's refusals and required variables.
	 *
	 * @var RegistrationRules
	 */
	private readonly RegistrationRules $rules;

	/**
	 * Constructor.
	 *
	 * @param SourceRequests           $requests  Sends the registration requests.
	 * @param WebhookSecrets           $secrets   Reads and writes the secrets in the broker.
	 * @param WebhookFlows             $flows     The flow the webhook delivers to.
	 * @param WebhookTemplates         $templates Renders the request templates.
	 * @param ConnectionStoreInterface $store     Writes the state back onto the source.
	 * @param WebhookStateWrites       $writes    Marks the state writes as the registration's own.
	 */
	public function __construct(
		private readonly SourceRequests $requests,
		private readonly WebhookSecrets $secrets,
		private readonly WebhookFlows $flows,
		private readonly WebhookTemplates $templates,
		private readonly ConnectionStoreInterface $store,
		private readonly WebhookStateWrites $writes,
	) {
		$this->refresher = new WebhookRefresh(requests: $requests, templates: $templates);
		$this->rules     = new RegistrationRules();
		$this->deletes   = new WebhookDeletes(requests: $requests, templates: $templates);
	}//end __construct()

	/**
	 * Bring the source's webhook registration in line with its configuration.
	 *
	 * @param ObjectEntity         $source  The source, read raw.
	 * @param array<string, mixed> $options `active` (false switches it off), `dryRun`, `variables` (merged over the source's).
	 *
	 * @return array{outcome: string, error?: string} `registered`, `kept`, `refreshed`, `removed`, `absent`,
	 *                                                 `flow-unreadable`, `dry-run`, `not-configured`, `no-secret`, `no-hook-url`,
	 *                                                 `no-targets` or a failure.
	 *
	 * @spec openspec/changes/source-webhook-registration/specs/source-webhooks/spec.md#requirement-a-source-registers-its-webhook-at-the-provider-from-configuration-req-swh-001
	 */
	public function ensure(ObjectEntity $source, array $options=[]): array {
		$data    = (array) $source->getObject();
		$webhook = ($data['configuration']['webhook'] ?? null);
		if (is_array($webhook) === false || is_array($webhook['registration'] ?? null) === false) {
			return ['outcome' => 'not-configured'];
		}

		if (($options['dryRun'] ?? false) === true) {
			return ['outcome' => 'dry-run'];
		}

		$run = new WebhookRun(source: $source, webhook: $webhook);
		$target = $this->readTarget(source: $source, options: $options);
		if (isset($target['outcome']) === true) {
			return $target;
		}

		if ($target['active'] === false) {
			return $this->remove(run: $run, outcome: 'absent', variables: (array) ($webhook['variables'] ?? []));
		}

		if ($target['hookUrl'] === '') {
			return ['outcome' => 'no-hook-url'];
		}

		$context = $this->context(webhook: $webhook, hookUrl: $target['hookUrl'], options: $options);
		if ($context === null) {
			return ['outcome' => 'no-secret'];
		}

		return ($this->missing(run: $run, context: $context) ?? $this->converge(run: $run, context: $context));
	}//end ensure()

	/**
	 * The target, or the `flow-unreadable` outcome when the flow catalogue cannot be read.
	 *
	 * @param ObjectEntity         $source  The source.
	 * @param array<string, mixed> $options The caller's options.
	 *
	 * @return array{active: bool, hookUrl: string}|array{outcome: string, error: string}
	 */
	private function readTarget(ObjectEntity $source, array $options): array {
		try {
			return $this->target(source: $source, options: $options);
		} catch (WebhookFlowsUnreadable $error) {
			return ['outcome' => 'flow-unreadable', 'error' => $error->getMessage()];
		}
	}//end readTarget()

	/**
	 * Whether the registration should exist, and the address it points at.
	 *
	 * @param ObjectEntity         $source  The source; its organisation resolves a flow slug.
	 * @param array<string, mixed> $options The caller's options.
	 *
	 * @return array{active: bool, hookUrl: string}
	 *
	 * @throws WebhookFlowsUnreadable When the flow catalogue cannot be read.
	 */
	private function target(ObjectEntity $source, array $options): array {
		$data    = (array) $source->getObject();
		$webhook = (array) ($data['configuration']['webhook'] ?? []);
		if (($data['isEnabled'] ?? true) === false || ($options['active'] ?? true) === false) {
			return ['active' => false, 'hookUrl' => ''];
		}

		$flowId = trim((string) ($webhook['flow'] ?? ''));
		if ($flowId === '') {
			return ['active' => true, 'hookUrl' => trim((string) ($webhook['url'] ?? ''))];
		}

		$flow = $this->flows->find(flowId: $flowId, organisation: $source->getOrganisation());
		if ($flow === null || $flow['enabled'] === false) {
			return ['active' => false, 'hookUrl' => ''];
		}

		return ['active' => true, 'hookUrl' => $flow['hookUrl']];
	}//end target()

	/**
	 * The template context, or null when a configured secret cannot be read.
	 *
	 * @param array<string, mixed> $webhook The webhook configuration.
	 * @param string               $hookUrl The address registered.
	 * @param array<string, mixed> $options The caller's options.
	 *
	 * @return array<string, mixed>|null
	 */
	private function context(array $webhook, string $hookUrl, array $options): ?array {
		$secret = '';
		$ref    = ($webhook['secret']['credentialRef'] ?? null);
		if (is_array($ref) === true) {
			$secret = $this->secrets->read(ref: $ref);
			if ($secret === '') {
				return null;
			}
		}

		$variables = array_replace((array) ($webhook['variables'] ?? []), (array) ($options['variables'] ?? []));

		return ['hookUrl' => $hookUrl, 'secret' => $secret, 'variables' => $variables];
	}//end context()

	/**
	 * Keep a registration whose fingerprint still matches, else replace it.
	 *
	 * @param WebhookRun           $run     The registration being ensured.
	 * @param array<string, mixed> $context The template context.
	 *
	 * @return array{outcome: string, error?: string}
	 */
	private function converge(WebhookRun $run, array $context): array {
		$creates = $this->creates(run: $run, context: $context);
		if ($creates === []) {
			return $this->nothingToRegister(run: $run, variables: (array) $context['variables']);
		}

		$fingerprint = $this->fingerprint(run: $run, context: $context, creates: $creates);
		$kept        = $run->ids();
		if ($kept !== [] && array_keys($kept) === array_keys($creates) && $run->fingerprint() === $fingerprint) {
			return $this->refresher->refresh(run: $run, context: $context);
		}

		$removed = $this->remove(run: $run, outcome: 'absent', variables: (array) $context['variables']);
		if ($removed['outcome'] === 'remove-failed') {
			return $removed;
		}

		return $this->register(run: $run, creates: $creates, fingerprint: $fingerprint, variables: (array) $context['variables']);
	}//end converge()

	/**
	 * The rendered create request per registration key (the event, or `default`).
	 *
	 * @param WebhookRun           $run     The registration being ensured.
	 * @param array<string, mixed> $context The template context.
	 *
	 * @return array<string, array<string, mixed>>
	 */
	private function creates(WebhookRun $run, array $context): array {
		$creates = [];
		foreach ($run->keys(context: $context) as $key) {
			$creates[$key] = $this->templates->render(request: $run->request(name: 'create'), context: $context + ['event' => $key, 'key' => $key]);
		}

		return $creates;
	}//end creates()

	/**
	 * A per-value registration whose list is empty: whatever was registered is removed, nothing is created.
	 *
	 * @param WebhookRun           $run       The registration being ensured.
	 * @param array<string, mixed> $variables The template variables.
	 *
	 * @return array{outcome: string, error?: string} `no-targets`, or `remove-failed`.
	 *
	 * @spec openspec/changes/fix-webhook-registration-per-repository/specs/source-webhooks/spec.md#requirement-a-registration-may-be-made-once-per-value-of-a-list
	 */
	private function nothingToRegister(WebhookRun $run, array $variables): array {
		$removed = $this->remove(run: $run, outcome: 'no-targets', variables: $variables);
		if ($removed['outcome'] === 'remove-failed') {
			return $removed;
		}

		return ['outcome' => 'no-targets', 'error' => 'The list that registration.perValue names is empty: there is nothing to register a webhook for.'];
	}//end nothingToRegister()

	/**
	 * The fingerprint of what is wanted: the named context paths, or the rendered create requests.
	 *
	 * A secret in either is hashed first, so the fingerprint can be stored.
	 *
	 * @param WebhookRun                          $run     The registration being ensured.
	 * @param array<string, mixed>                $context The template context.
	 * @param array<string, array<string, mixed>> $creates The rendered create requests.
	 *
	 * @return string
	 */
	private function fingerprint(WebhookRun $run, array $context, array $creates): string {
		$context['secret'] = hash('sha256', (string) $context['secret']);
		$paths = $run->fingerprintPaths();
		$basis = [$creates, $context['secret']];
		if ($paths !== []) {
			$basis = [];
			foreach ($paths as $path) {
				$basis[$path] = $run->valueAt(data: $context, path: $path);
			}
		}

		return hash('sha256', (string) json_encode($basis));
	}//end fingerprint()

	/**
	 * The refusal for a registration whose required variable is empty, or null.
	 *
	 * @param WebhookRun           $run     The registration being ensured.
	 * @param array<string, mixed> $context The template context.
	 *
	 * @return array{outcome: string, error: string}|null
	 *
	 * @spec openspec/changes/fix-webhook-registration-paths-and-refusals/specs/source-webhooks/spec.md#requirement-a-registration-with-an-empty-required-variable-is-refused
	 */
	private function missing(WebhookRun $run, array $context): ?array {
		$name = $this->rules->missingVariable(run: $run, variables: (array) $context['variables']);
		if ($name === '') {
			return null;
		}

		$error = 'Set configuration.webhook.variables.'.$name.' on the source: the webhook is not registered while it is empty.';
		return ['outcome' => 'missing-variable', 'error' => $error];
	}//end missing()

	/**
	 * Create the registrations, store the secrets they answer and keep their ids.
	 *
	 * @param WebhookRun                          $run         The registration being ensured.
	 * @param array<string, array<string, mixed>> $creates     The rendered create requests.
	 * @param string                              $fingerprint The fingerprint of what is wanted.
	 * @param array<string, mixed>                $variables   The template variables.
	 *
	 * @return array{outcome: string, error?: string}
	 */
	private function register(WebhookRun $run, array $creates, string $fingerprint, array $variables): array {
		$made = ['ids' => [], 'secrets' => []];
		foreach ($creates as $key => $create) {
			$answer = $this->requests->send(source: $run->source, request: $create);
			$id     = $run->idOf(body: $answer['body']);
			$secret = $run->secretOf(body: $answer['body']);
			if ($answer['error'] !== '' || $id === '' || $secret === null) {
				$this->keep(run: $run, ids: $made['ids'], fingerprint: '');
				return ['outcome' => 'register-failed', 'error' => $this->failure(run: $run, answer: $answer)];
			}

			$made['ids'][$key] = $id;
			if ($secret !== '') {
				$made['secrets'][$key] = $secret;
			}
		}

		if ($this->storeSecrets(run: $run, secrets: $made['secrets']) === false) {
			$left = $this->deletes->all(run: $run, ids: $made['ids'], variables: $variables);
			$this->keep(run: $run, ids: $left, fingerprint: '');
			return $this->deletes->failedStore(left: $left);
		}

		$this->keep(run: $run, ids: $made['ids'], fingerprint: $fingerprint);
		return ['outcome' => 'registered'];
	}//end register()

	/**
	 * Why a create failed, secret-free: the package's explanation for the status first.
	 *
	 * @param WebhookRun           $run    The registration being ensured.
	 * @param array<string, mixed> $answer The source's answer: status, body and error.
	 *
	 * @return string
	 */
	private function failure(WebhookRun $run, array $answer): string {
		$hint = $this->rules->refusalFor(run: $run, status: (int) ($answer['status'] ?? 0));
		if ($hint !== '') {
			return $hint;
		}

		if ($answer['error'] !== '') {
			return (string) $answer['error'];
		}

		return 'The provider answered without an id or secret.';
	}//end failure()

	/**
	 * Write the provider's secrets to the broker: one plain secret, or a JSON object per event.
	 *
	 * @param WebhookRun            $run     The registration being ensured.
	 * @param array<string, string> $secrets Key => secret.
	 *
	 * @return bool True when there is nothing to store or the broker took it.
	 */
	private function storeSecrets(WebhookRun $run, array $secrets): bool {
		$ref = $run->secretTarget();
		if ($ref === null) {
			return true;
		}

		$value = (string) json_encode((object) $secrets);
		if (array_keys($secrets) === [self::SINGLE]) {
			$value = $secrets[self::SINGLE];
		}

		return $this->secrets->write(ref: $ref, secret: $value);
	}//end storeSecrets()

	/**
	 * Remove the kept registrations; a refused removal keeps its id.
	 *
	 * @param WebhookRun           $run       The registration being ensured.
	 * @param string               $outcome   The outcome when nothing was kept.
	 * @param array<string, mixed> $variables The template variables a delete request may name.
	 *
	 * @return array{outcome: string, error?: string} `removed`, the given outcome, or `remove-failed`.
	 */
	private function remove(WebhookRun $run, string $outcome, array $variables): array {
		$ids = $run->ids();
		if ($ids === []) {
			return ['outcome' => $outcome];
		}

		$left = $this->deletes->all(run: $run, ids: $ids, variables: $variables);
		$this->keep(run: $run, ids: $left, fingerprint: '');
		if ($left !== []) {
			return ['outcome' => 'remove-failed', 'error' => 'The provider refused a removal.'];
		}

		return ['outcome' => 'removed'];
	}//end remove()

	/**
	 * Keep the state on the source: the ids and the fingerprint, never a secret.
	 *
	 * @param WebhookRun            $run         The registration being ensured.
	 * @param array<string, string> $ids         Key => provider id.
	 * @param string                $fingerprint The fingerprint, '' to force a new registration next time.
	 *
	 * @return void
	 *
	 * @throws \RuntimeException When the source can no longer be written.
	 */
	private function keep(WebhookRun $run, array $ids, string $fingerprint): void {
		$webhook = $run->withState(state: ['ids' => $ids, 'fingerprint' => $fingerprint]);
		$uuid    = (string) $run->source->getUuid();
		$this->writes->during(uuid: $uuid, write: fn () => $this->store->updateSource(uuid: $uuid, changes: ['configuration' => ['webhook' => $webhook]]));
	}//end keep()
}//end class
