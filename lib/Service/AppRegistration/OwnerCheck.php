<?php

/**
 * Checks that a named app owner is an organisation before the browser goes to the provider.
 *
 * @category Service
 * @package  OCA\Integriq\Service\AppRegistration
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

namespace OCA\Integriq\Service\AppRegistration;

use Exception;
use InvalidArgumentException;
use OCP\Http\Client\IClientService;

/**
 * One unauthenticated GET to the provider's public owner lookup. The rule comes from configuration:
 *
 * - `url`: the rendered lookup address of the owner;
 * - `field` and `equals`: the answer's field and the value an organisation carries;
 * - `label`: the provider's name, used in the refusal.
 *
 * Anything but a 200 whose field equals the value refuses the owner. The check fails closed: a timeout,
 * a rate limit or a server error refuses too, so the browser never reaches the provider unchecked.
 *
 * @spec openspec/changes/github-app-manifest-flow/specs/github-app-connection/spec.md#requirement-an-organisation-owner-is-checked-before-the-browser-leaves-req-gha-009
 */
class OwnerCheck {
	/**
	 * Seconds the lookup may take.
	 */
	private const TIMEOUT = 5;

	/**
	 * Constructor.
	 *
	 * @param IClientService $clients The HTTP client factory.
	 */
	public function __construct(
		private readonly IClientService $clients,
	) {
	}//end __construct()

	/**
	 * Refuse an owner that is not an organisation.
	 *
	 * @param array<string, mixed> $rule  `url`, `field`, `equals` and `label`.
	 * @param string               $owner The typed owner name.
	 *
	 * @return void
	 *
	 * @throws InvalidArgumentException When the owner does not exist, is not an organisation or could not be checked.
	 *
	 * @spec openspec/changes/github-app-manifest-flow/specs/github-app-connection/spec.md#requirement-an-organisation-owner-is-checked-before-the-browser-leaves-req-gha-009
	 */
	public function assert(array $rule, string $owner): void {
		$answer = $this->fetch(url: (string) ($rule['url'] ?? ''));
		if ($answer['status'] === 404) {
			throw new InvalidArgumentException(message: 'No organisation called '.$owner.' exists.');
		}

		if ($answer['status'] !== 200) {
			throw new InvalidArgumentException(message: 'Could not check the organisation '.$owner.', try again.');
		}

		$found = $answer['body'][(string) ($rule['field'] ?? '')] ?? null;
		if ($found === null || $found !== ($rule['equals'] ?? '')) {
			throw new InvalidArgumentException(message: $this->notAnOrganisation(rule: $rule, owner: $owner));
		}
	}//end assert()

	/**
	 * The refusal for an owner that exists but is not an organisation.
	 *
	 * @param array<string, mixed> $rule  The rule, for its `label`.
	 * @param string               $owner The typed owner name.
	 *
	 * @return string
	 */
	private function notAnOrganisation(array $rule, string $owner): string {
		$label = trim((string) ($rule['label'] ?? '')).' ';
		if ($label === ' ') {
			$label = '';
		}

		return $owner.' is a personal '.$label.'account, not an organisation. Choose your personal account, or type the organisation\'s name.';
	}//end notAnOrganisation()

	/**
	 * The lookup's status and decoded body; status 0 when it could not be made.
	 *
	 * @param string $url The lookup address.
	 *
	 * @return array{status: int, body: array<array-key, mixed>}
	 */
	private function fetch(string $url): array {
		if (str_starts_with($url, 'https://') === false) {
			return ['status' => 0, 'body' => []];
		}

		try {
			$response = $this->clients->newClient()->get($url, ['timeout' => self::TIMEOUT, 'http_errors' => false]);
		} catch (Exception) {
			return ['status' => 0, 'body' => []];
		}

		$body = json_decode((string) $response->getBody(), true);
		if (is_array($body) === false) {
			$body = [];
		}

		return ['status' => $response->getStatusCode(), 'body' => $body];
	}//end fetch()
}//end class
