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
 * @spec openspec/changes/source-webhook-registration/specs/source-webhooks/spec.md#requirement-a-source-registers-its-webhook-at-the-provider-from-configuration-req-swh-001
 */
final class OpenRegisterWebhookFlows implements WebhookFlows {
	/**
	 * OpenRegister's flow catalogue.
	 */
	private const CATALOGUE = 'OCA\OpenRegister\Service\Flow\FlowCatalogueInterface';

	/**
	 * OpenRegister's organisation-scoped flow lookup, which needs no session.
	 */
	private const LOOKUP = 'OCA\OpenRegister\Service\Flow\FlowOrganisationLookupInterface';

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
	 * The flow's state and hook address, or null when it does not exist.
	 *
	 * @param string      $flowId       The flow uuid or slug.
	 * @param string|null $organisation The organisation a slug is looked up in.
	 *
	 * @return array{enabled: bool, hookUrl: string}|null The flow.
	 *
	 * @throws WebhookFlowsUnreadable When the catalogue cannot be read.
	 *
	 * @spec openspec/changes/source-webhook-registration/specs/source-webhooks/spec.md#requirement-a-source-registers-its-webhook-at-the-provider-from-configuration-req-swh-001
	 */
	public function find(string $flowId, ?string $organisation=null): ?array {
		$uuid = $this->references->resolve(reference: $flowId, organisation: $organisation);
		if ($uuid === null) {
			return null;
		}

		$flow = $this->catalogued(uuid: $uuid, organisation: $organisation);
		if ($flow === null) {
			return null;
		}

		return ['enabled' => ($flow->getEnabled() === true), 'hookUrl' => $this->hookUrl(nodes: (array) ($flow->getNodes() ?? []))];
	}//end find()

	/**
	 * The flow from the catalogue: null only when the catalogue says it does not exist.
	 *
	 * Any other failure, such as a catalogue service that does not resolve, is not
	 * absence: it is logged and thrown, so the registration is left alone.
	 *
	 * @param string      $uuid         The flow uuid.
	 * @param string|null $organisation The source's organisation.
	 *
	 * @return object|null The flow entity.
	 *
	 * @throws WebhookFlowsUnreadable When the catalogue cannot be read.
	 */
	private function catalogued(string $uuid, ?string $organisation): ?object {
		try {
			return $this->read(uuid: $uuid, organisation: $organisation);
		} catch (DoesNotExistException) {
			return null;
		} catch (Throwable $error) {
			$this->logger->error('Integriq could not read OpenRegister\'s flow catalogue for a webhook registration.', ['exception' => $error]);
			throw new WebhookFlowsUnreadable(message: 'The flow catalogue could not be read; see the Nextcloud log.', previous: $error);
		}
	}//end catalogued()

	/**
	 * Read the flow: in the source's organisation without a session when OpenRegister
	 * offers that lookup, else through the catalogue (the session's organisation).
	 *
	 * The occ, cron and scheduled ensure flows have no session, so the catalogue
	 * would answer "No such flow" there and a pass would remove the registration.
	 *
	 * @param string      $uuid         The flow uuid.
	 * @param string|null $organisation The source's organisation.
	 *
	 * @return object The flow entity.
	 *
	 * @spec openspec/changes/fix-webhook-registration-paths-and-refusals/specs/source-webhooks/spec.md#requirement-a-registration-without-a-session-finds-its-flow-in-the-sources-organisation
	 */
	private function read(string $uuid, ?string $organisation): object {
		if ((string) $organisation !== '' && $this->container->has(self::LOOKUP) === true) {
			return $this->container->get(self::LOOKUP)->findInOrganisation($uuid, (string) $organisation);
		}

		return $this->container->get(self::CATALOGUE)->find($uuid);
	}//end read()

	/**
	 * The absolute address of the flow's webhook trigger, '' when it has none.
	 *
	 * @param array<mixed> $nodes The flow's nodes.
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
	 * The hook path with the token, made absolute; '' without a token.
	 *
	 * @param string $token The trigger's token.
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
