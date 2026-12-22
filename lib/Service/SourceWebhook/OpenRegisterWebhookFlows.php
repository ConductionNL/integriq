<?php

/**
 * The flow a webhook delivers to, read from OpenRegister's flow catalogue.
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

use OCA\Integriq\Service\FlowReferenceResolver;
use OCP\IURLGenerator;
use Psr\Container\ContainerInterface;
use Throwable;

/**
 * A {@see WebhookFlows} over OpenRegister. A webhook trigger node carries the
 * token of its address in its configuration (stamped by OpenRegister on save);
 * the address is OpenRegister's flow hook path with that token, made absolute.
 *
 * @spec openspec/changes/source-webhook-registration/specs/source-webhooks/spec.md#requirement-a-source-registers-its-webhook-at-the-provider-from-configuration-req-swh-001
 */
final class OpenRegisterWebhookFlows implements WebhookFlows {
	/**
	 * OpenRegister's flow catalogue.
	 */
	private const CATALOGUE = 'OCA\OpenRegister\Service\Flow\FlowCatalogueInterface';

	/**
	 * OpenRegister's webhook trigger node type.
	 */
	private const TRIGGER_TYPE = 'openregister.trigger-webhook';

	/**
	 * OpenRegister's flow hook path, followed by the token.
	 */
	private const HOOK_PATH = '/index.php/apps/openregister/api/v1/flows/hooks/';

	/**
	 * Constructor.
	 *
	 * @param ContainerInterface    $container  Resolves the flow catalogue lazily.
	 * @param IURLGenerator         $urls       Makes the hook path absolute.
	 * @param FlowReferenceResolver $references Turns a flow slug into its uuid.
	 */
	public function __construct(
		private readonly ContainerInterface $container,
		private readonly IURLGenerator $urls,
		private readonly FlowReferenceResolver $references,
	) {
	}//end __construct()

	/**
	 * The flow's state and hook address, or null when it cannot be read.
	 *
	 * @param string      $flowId       The flow uuid or slug.
	 * @param string|null $organisation The organisation a slug is looked up in.
	 *
	 * @return array{enabled: bool, hookUrl: string}|null The flow.
	 *
	 * @spec openspec/changes/source-webhook-registration/specs/source-webhooks/spec.md#requirement-a-source-registers-its-webhook-at-the-provider-from-configuration-req-swh-001
	 */
	public function find(string $flowId, ?string $organisation=null): ?array {
		$uuid = $this->references->resolve(reference: $flowId, organisation: $organisation);
		if ($uuid === null) {
			return null;
		}

		try {
			$flow = $this->container->get(self::CATALOGUE)->find($uuid);
		} catch (Throwable) {
			return null;
		}

		$token = '';
		foreach ((array) ($flow->getNodes() ?? []) as $node) {
			if (is_array($node) === true && ($node['type'] ?? null) === self::TRIGGER_TYPE) {
				$token = (string) ($node['config']['token'] ?? '');
				break;
			}
		}

		$hookUrl = '';
		if ($token !== '') {
			$hookUrl = $this->urls->getAbsoluteURL(self::HOOK_PATH.$token);
		}

		return ['enabled' => ($flow->getEnabled() === true), 'hookUrl' => $hookUrl];
	}//end find()
}//end class
