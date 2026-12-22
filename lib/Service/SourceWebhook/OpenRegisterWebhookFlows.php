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
use OCP\AppFramework\Db\DoesNotExistException;
use OCP\IURLGenerator;
use Psr\Container\ContainerInterface;
use Psr\Log\LoggerInterface;
use Throwable;

/**
 * A {@see WebhookFlows} over OpenRegister. A webhook trigger node carries the
 * token of its address in its configuration (stamped by OpenRegister on save);
 * the address is OpenRegister's flow hook path with that token, made absolute.
 *
 * Only a flow the catalogue says does not exist is absent. A catalogue that
 * cannot be resolved, or that fails, is an error: it is logged and thrown as
 * {@see WebhookFlowsUnreadable}, never answered as "absent", because an absent
 * flow removes the registration at the provider.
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
	 * @param LoggerInterface       $logger     Records why the catalogue could not be read.
	 */
	public function __construct(
		private readonly ContainerInterface $container,
		private readonly IURLGenerator $urls,
		private readonly FlowReferenceResolver $references,
		private readonly LoggerInterface $logger,
	) {
	}//end __construct()

	/**
	 * The flow's state and hook address, or null when the flow does not exist.
	 *
	 * @param string      $flowId       The flow uuid or slug.
	 * @param string|null $organisation The organisation a slug is looked up in.
	 *
	 * @return array{enabled: bool, hookUrl: string}|null The flow.
	 *
	 * @throws WebhookFlowsUnreadable When the flow catalogue cannot be resolved or fails.
	 *
	 * @spec openspec/changes/source-webhook-registration/specs/source-webhooks/spec.md#requirement-a-source-registers-its-webhook-at-the-provider-from-configuration-req-swh-001
	 */
	public function find(string $flowId, ?string $organisation=null): ?array {
		$uuid = $this->references->resolve(reference: $flowId, organisation: $organisation);
		if ($uuid === null) {
			return null;
		}

		$flow = $this->flow(uuid: $uuid);
		if ($flow === null) {
			return null;
		}

		return ['enabled' => ($flow->getEnabled() === true), 'hookUrl' => $this->hookUrl(nodes: (array) ($flow->getNodes() ?? []))];
	}//end find()

	/**
	 * The flow from OpenRegister's catalogue, or null when it does not exist.
	 *
	 * @param string $uuid The flow uuid.
	 *
	 * @return object|null The flow.
	 *
	 * @throws WebhookFlowsUnreadable When the catalogue cannot be resolved or fails.
	 */
	private function flow(string $uuid): ?object {
		try {
			return $this->container->get(self::CATALOGUE)->find($uuid);
		} catch (DoesNotExistException) {
			return null;
		} catch (Throwable $error) {
			$this->logger->error('Source webhook: OpenRegister\'s flow catalogue could not be read.', ['exception' => $error, 'flow' => $uuid]);
			throw new WebhookFlowsUnreadable('OpenRegister\'s flow catalogue could not be read: '.$error->getMessage(), 0, $error);
		}
	}//end flow()

	/**
	 * The absolute hook address of the flow's webhook trigger, or '' when it has none.
	 *
	 * @param array<int, mixed> $nodes The flow's nodes.
	 *
	 * @return string
	 */
	private function hookUrl(array $nodes): string {
		foreach ($nodes as $node) {
			if (is_array($node) === true && ($node['type'] ?? null) === self::TRIGGER_TYPE) {
				return $this->absolute(token: (string) ($node['config']['token'] ?? ''));
			}
		}

		return '';
	}//end hookUrl()

	/**
	 * OpenRegister's hook path with the token, made absolute, or '' without a token.
	 *
	 * @param string $token The webhook trigger's token.
	 *
	 * @return string
	 */
	private function absolute(string $token): string {
		if ($token === '') {
			return '';
		}

		return $this->urls->getAbsoluteURL(self::HOOK_PATH.$token);
	}//end absolute()
}//end class
