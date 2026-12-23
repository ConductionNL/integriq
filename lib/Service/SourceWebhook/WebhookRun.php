<?php

/**
 * One source's webhook configuration during one ensure pass.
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

use OCA\OpenRegister\Db\ObjectEntity;

/**
 * Reads the parts of `configuration.webhook` the lifecycle needs: the requests,
 * the registration keys, where the answer holds the id and the secret, and the
 * kept state.
 *
 * @spec openspec/changes/source-webhook-registration/specs/source-webhooks/spec.md#requirement-a-source-registers-its-webhook-at-the-provider-from-configuration-req-swh-001
 */
final class WebhookRun {
	/**
	 * Constructor.
	 *
	 * @param ObjectEntity         $source  The source.
	 * @param array<string, mixed> $webhook Its `configuration.webhook`.
	 */
	public function __construct(
		public readonly ObjectEntity $source,
		private readonly array $webhook,
	) {
	}//end __construct()

	/**
	 * A request template of the registration: `create`, `read`, `refresh` or `delete`.
	 *
	 * @param string $name The request.
	 *
	 * @return array<string, mixed> The template, [] when not configured.
	 *
	 * @spec openspec/changes/source-webhook-registration/specs/source-webhooks/spec.md#requirement-a-source-registers-its-webhook-at-the-provider-from-configuration-req-swh-001
	 */
	public function request(string $name): array {
		$request = ($this->webhook['registration'][$name] ?? []);
		if (is_array($request) === false) {
			return [];
		}

		return $request;
	}//end request()

	/**
	 * The registration keys: each value of the list `perValue` names in the context (such as
	 * `variables.repositories`), each event of `perEvent`, or the single key. A key is the
	 * `{{ key }}` (and `{{ event }}`) of its requests. An empty `perValue` list has no keys.
	 *
	 * @param array<string, mixed> $context The template context.
	 *
	 * @return list<string>
	 *
	 * @spec openspec/changes/source-webhook-registration/specs/source-webhooks/spec.md#requirement-a-source-registers-its-webhook-at-the-provider-from-configuration-req-swh-001
	 */
	public function keys(array $context=[]): array {
		$perValue = trim((string) ($this->webhook['registration']['perValue'] ?? ''));
		if ($perValue !== '') {
			$values = $this->valueAt(data: $context, path: $perValue);
			$values = array_map('strval', array_filter((array) $values, 'is_scalar'));

			return array_values(array_unique(array_filter($values, static fn (string $value): bool => $value !== '')));
		}

		$events = array_map('strval', (array) ($this->webhook['registration']['perEvent'] ?? []));
		$events = array_values(array_filter($events, static fn (string $event): bool => $event !== ''));
		if ($events === []) {
			return [WebhookRegistration::SINGLE];
		}

		return $events;
	}//end keys()

	/**
	 * The context paths a fingerprint covers; [] for the rendered create requests.
	 *
	 * @return list<string>
	 *
	 * @spec openspec/changes/source-webhook-registration/specs/source-webhooks/spec.md#requirement-a-source-registers-its-webhook-at-the-provider-from-configuration-req-swh-001
	 */
	public function fingerprintPaths(): array {
		return array_values(array_map('strval', (array) ($this->webhook['registration']['fingerprint'] ?? [])));
	}//end fingerprintPaths()

	/**
	 * The kept provider ids by registration key.
	 *
	 * @return array<string, string>
	 *
	 * @spec openspec/changes/source-webhook-registration/specs/source-webhooks/spec.md#requirement-a-source-registers-its-webhook-at-the-provider-from-configuration-req-swh-001
	 */
	public function ids(): array {
		$ids = [];
		foreach ((array) ($this->webhook['state']['ids'] ?? []) as $key => $id) {
			if ((string) $id !== '') {
				$ids[(string) $key] = (string) $id;
			}
		}

		return $ids;
	}//end ids()

	/**
	 * The kept fingerprint.
	 *
	 * @return string
	 *
	 * @spec openspec/changes/source-webhook-registration/specs/source-webhooks/spec.md#requirement-a-source-registers-its-webhook-at-the-provider-from-configuration-req-swh-001
	 */
	public function fingerprint(): string {
		return (string) ($this->webhook['state']['fingerprint'] ?? '');
	}//end fingerprint()

	/**
	 * The provider's id in a create answer, at `idPath`, narrowed by the first group of `idPattern`.
	 *
	 * @param array<mixed> $body The decoded answer.
	 *
	 * @return string The id, or ''.
	 *
	 * @spec openspec/changes/source-webhook-registration/specs/source-webhooks/spec.md#requirement-a-source-registers-its-webhook-at-the-provider-from-configuration-req-swh-001
	 */
	public function idOf(array $body): string {
		$value = $this->valueAt(data: $body, path: (string) ($this->webhook['registration']['idPath'] ?? 'id'));
		if (is_scalar($value) === false) {
			return '';
		}

		$id      = (string) $value;
		$pattern = (string) ($this->webhook['registration']['idPattern'] ?? '');
		if ($pattern === '') {
			return $id;
		}

		if (preg_match($pattern, $id, $match) === 1 && isset($match[1]) === true) {
			return $match[1];
		}

		return '';
	}//end idOf()

	/**
	 * The secret in a create answer at `secretFrom.path`: '' when none is configured, null when it is missing.
	 *
	 * @param array<mixed> $body The decoded answer.
	 *
	 * @return string|null
	 *
	 * @spec openspec/changes/source-webhook-registration/specs/source-webhooks/spec.md#requirement-a-source-registers-its-webhook-at-the-provider-from-configuration-req-swh-001
	 */
	public function secretOf(array $body): ?string {
		if ($this->secretTarget() === null) {
			return '';
		}

		$value = $this->valueAt(data: $body, path: (string) ($this->webhook['registration']['secretFrom']['path'] ?? ''));
		if (is_string($value) === false || $value === '') {
			return null;
		}

		return $value;
	}//end secretOf()

	/**
	 * The credential reference a provider-issued secret is written to, or null.
	 *
	 * @return array<string, mixed>|null
	 *
	 * @spec openspec/changes/source-webhook-registration/specs/source-webhooks/spec.md#requirement-a-source-registers-its-webhook-at-the-provider-from-configuration-req-swh-001
	 */
	public function secretTarget(): ?array {
		$ref = ($this->webhook['registration']['secretFrom']['credentialRef'] ?? null);
		if (is_array($ref) === false || $ref === []) {
			return null;
		}

		return $ref;
	}//end secretTarget()

	/**
	 * The webhook configuration with a new state.
	 *
	 * @param array<string, mixed> $state The ids and fingerprint.
	 *
	 * @return array<string, mixed>
	 *
	 * @spec openspec/changes/source-webhook-registration/specs/source-webhooks/spec.md#requirement-a-source-registers-its-webhook-at-the-provider-from-configuration-req-swh-001
	 */
	public function withState(array $state): array {
		$webhook          = $this->webhook;
		$webhook['state'] = $state;

		return $webhook;
	}//end withState()

	/**
	 * The value at a dot path.
	 *
	 * @param array<mixed> $data The data.
	 * @param string       $path The dot path.
	 *
	 * @return mixed The value, or null.
	 *
	 * @spec openspec/changes/source-webhook-registration/specs/source-webhooks/spec.md#requirement-a-source-registers-its-webhook-at-the-provider-from-configuration-req-swh-001
	 */
	public function valueAt(array $data, string $path): mixed {
		if ($path === '') {
			return null;
		}

		$value = $data;
		foreach (explode('.', $path) as $segment) {
			if (is_array($value) === false || array_key_exists($segment, $value) === false) {
				return null;
			}

			$value = $value[$segment];
		}

		return $value;
	}//end valueAt()
}//end class
