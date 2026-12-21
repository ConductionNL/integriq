<?php

/**
 * Renders the request templates of a webhook registration.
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

use Twig\Environment;
use Twig\Extension\SandboxExtension;
use Twig\Loader\ArrayLoader;
use Twig\Sandbox\SecurityPolicy;

/**
 * Every text value of a request (method, path, body leaves) is a Twig template
 * over `hookUrl`, `secret`, `event`, `id` and `variables`. Other values (lists,
 * numbers, booleans) are sent as written. The sandbox allows only control flow
 * and plain text filters, and nothing is HTML-escaped.
 *
 * @spec openspec/changes/source-webhook-registration/specs/source-webhooks/spec.md#requirement-a-source-registers-its-webhook-at-the-provider-from-configuration-req-swh-001
 */
final class WebhookTemplates {
	/**
	 * The sandboxed environment.
	 *
	 * @var Environment
	 */
	private readonly Environment $twig;

	/**
	 * Constructor.
	 *
	 * @psalm-suppress InternalClass  Twig marks its sandbox extension internal; the call engine and the
	 * @psalm-suppress InternalMethod authentication service build their sandboxes the same way.
	 */
	public function __construct() {
		$this->twig = new Environment(loader: new ArrayLoader(), options: ['autoescape' => false, 'strict_variables' => false]);
		$this->twig->addExtension(
			new SandboxExtension(
				policy: new SecurityPolicy(
					allowedTags: ['if', 'for', 'set'],
					allowedFilters: ['join', 'sort', 'upper', 'lower', 'trim', 'default', 'replace', 'url_encode', 'json_encode', 'length', 'first', 'last'],
					allowedFunctions: []
				),
				sandboxed: true
			)
		);
	}//end __construct()

	/**
	 * Render every text value of a request.
	 *
	 * @param array<string, mixed> $request The request template.
	 * @param array<string, mixed> $context The template context.
	 *
	 * @return array<string, mixed> The rendered request.
	 *
	 * @spec openspec/changes/source-webhook-registration/specs/source-webhooks/spec.md#requirement-a-source-registers-its-webhook-at-the-provider-from-configuration-req-swh-001
	 */
	public function render(array $request, array $context): array {
		foreach ($request as $name => $value) {
			if (is_string($value) === true) {
				$request[$name] = $this->twig->createTemplate($value)->render($context);
				continue;
			}

			if (is_array($value) === true) {
				$request[$name] = $this->render(request: $value, context: $context);
			}
		}

		return $request;
	}//end render()
}//end class
