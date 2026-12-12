<?php

/**
 * A connector set as one of OpenRegister's shareable configuration types.
 *
 * SPDX-FileCopyrightText: 2026 Conduction B.V. <info@conduction.nl>
 * SPDX-License-Identifier: EUPL-1.2
 *
 * Integriq does not share anything itself (ADR-022). OpenRegister owns the
 * bundle, the signature and the transport; this type only turns a connector
 * set into a portable document and back. The document is integriq's own
 * export (`ConfigurationService::exportConfiguration`), so a shared set carries
 * the same credential redactions as a downloaded export. Applying a bundle
 * always runs the import preview; OpenRegister's install, behind its own gates,
 * is the administrator's confirmation.
 *
 * @category Service
 * @package  OCA\Integriq\Service\Sharing
 *
 * @author    Conduction Development Team <info@conduction.nl>
 * @copyright 2026 Conduction B.V.
 * @license   EUPL-1.2 https://joinup.ec.europa.eu/collection/eupl/eupl-text-eupl-12
 *
 * @version GIT: <git_id>
 *
 * @link https://www.Integriq.nl
 *
 * @spec openspec/specs/configuration-export-import/spec.md
 */

declare(strict_types=1);

namespace OCA\Integriq\Service\Sharing;

use InvalidArgumentException;
use OCA\Integriq\Service\ActionAuthServiceInterface;
use OCA\Integriq\Service\ConfigurationImportPreviewServiceInterface;
use OCA\Integriq\Service\ConfigurationServiceInterface;
use OCA\OpenRegister\Service\Config\IShareableConfigType;
use OCP\IUser;
use OCP\IUserSession;
use RuntimeException;

/**
 * Serialises a connector set to integriq's export document and applies one back.
 *
 * @spec openspec/specs/configuration-export-import/spec.md#requirement-a-connector-set-is-shared-through-openregisters-configuration-sharing-req-cshr-001
 */
class ConnectorSetShareableType implements IShareableConfigType {

	/**
	 * The type id, also the bundle's `type`.
	 */
	public const TYPE_ID = 'integriq.connectorset';

	/**
	 * The bundle format version.
	 */
	public const BUNDLE_VERSION = '1.0.0';

	/**
	 * Constructor.
	 *
	 * No HTTP client of any kind: the share opens no connection of its own.
	 *
	 * @param ConfigurationServiceInterface              $configurationService Exports and imports a connector set.
	 * @param ConfigurationImportPreviewServiceInterface $previewService       Classifies an import before it writes.
	 * @param ActionAuthServiceInterface                 $actionAuth           The ADR-023 action gate.
	 * @param IUserSession                               $userSession          The acting user.
	 */
	public function __construct(
		private readonly ConfigurationServiceInterface $configurationService,
		private readonly ConfigurationImportPreviewServiceInterface $previewService,
		private readonly ActionAuthServiceInterface $actionAuth,
		private readonly IUserSession $userSession,
	) {

	}//end __construct()

	/**
	 * The type id.
	 *
	 * @return string The id.
	 *
	 * @spec openspec/specs/configuration-export-import/spec.md#requirement-a-connector-set-is-shared-through-openregisters-configuration-sharing-req-cshr-001
	 */
	public function getId(): string {
		return self::TYPE_ID;
	}//end getId()

	/**
	 * The display name.
	 *
	 * @return string The name.
	 *
	 * @spec openspec/specs/configuration-export-import/spec.md#requirement-a-connector-set-is-shared-through-openregisters-configuration-sharing-req-cshr-001
	 */
	public function getDisplayName(): string {
		return 'Connector set';
	}//end getDisplayName()

	/**
	 * The discovery topic.
	 *
	 * @return string The topic.
	 *
	 * @spec openspec/specs/configuration-export-import/spec.md#requirement-a-connector-set-is-shared-through-openregisters-configuration-sharing-req-cshr-001
	 */
	public function getTopic(): string {
		return 'integriq-connectorset';
	}//end getTopic()

	/**
	 * Package a connector set: `{type, version, components}`.
	 *
	 * @param array $selection `{configuration: <configuration id>}`.
	 *
	 * @return array The bundle, integriq's export document with the type and version added.
	 *
	 * @throws InvalidArgumentException When no configuration is named.
	 *
	 * @spec openspec/specs/configuration-export-import/spec.md#requirement-credentials-never-travel-with-a-shared-set-req-cshr-003
	 */
	public function serialise(array $selection): array {
		$this->actionAuth->requireAction(user: $this->signedInUser(), action: 'configuration.export');

		$configurationId = (string)($selection['configuration'] ?? '');
		if ($configurationId === '') {
			throw new InvalidArgumentException('A connector set is shared by its configuration id');
		}

		$document = $this->configurationService->exportConfiguration(configurationId: $configurationId);

		return ['type' => self::TYPE_ID, 'version' => self::BUNDLE_VERSION] + $document;
	}//end serialise()

	/**
	 * Apply a bundle: always the preview, then the import unless the bundle asks for a dry run.
	 *
	 * OpenRegister calls this only for an install an administrator started,
	 * after its own gates (install group, source allowlist, signature and
	 * trusted key). That install is the confirmation: a published bundle is
	 * signed as the publisher exported it, so a `confirmed` flag the receiver
	 * would have to add cannot travel in it, and requiring one left every
	 * shared set answering a preview and writing nothing. A bundle carrying
	 * `confirmed: false` is a dry run: the preview only. The signature block
	 * (`provenance`) is OpenRegister's envelope and is not imported.
	 *
	 * @param array $bundle A bundle produced by this type.
	 *
	 * @return array `{preview, installed}`; `installed` is empty for a dry run.
	 *
	 * @throws InvalidArgumentException When the bundle is not a connector set.
	 *
	 * @spec openspec/specs/configuration-export-import/spec.md#requirement-a-connector-set-is-shared-through-openregisters-configuration-sharing-req-cshr-001
	 * @spec openspec/specs/configuration-export-import/spec.md#requirement-sharing-a-connector-set-does-not-need-github-req-cshr-002
	 */
	public function deserialise(array $bundle): array {
		$this->actionAuth->requireAction(user: $this->signedInUser(), action: 'configuration.import');

		if (($bundle['type'] ?? self::TYPE_ID) !== self::TYPE_ID) {
			throw new InvalidArgumentException('The bundle is not a connector set');
		}

		$dryRun   = (array_key_exists('confirmed', $bundle) === true && $bundle['confirmed'] !== true);
		$document = $bundle;
		unset($document['type'], $document['version'], $document['confirmed'], $document['provenance']);

		$preview = $this->previewService->preview(oas: $document);
		if ($dryRun === true) {
			return ['preview' => $preview, 'installed' => []];
		}

		return [
			'preview'   => $preview,
			'installed' => $this->configurationService->importConfiguration(oas: $document),
		];
	}//end deserialise()

	/**
	 * The signed-in user, the one the action gate judges.
	 *
	 * @return IUser The user.
	 *
	 * @throws RuntimeException When nobody is signed in.
	 */
	private function signedInUser(): IUser {
		$user = $this->userSession->getUser();
		if ($user === null) {
			throw new RuntimeException('Sharing a connector set needs a signed-in user');
		}

		return $user;
	}//end signedInUser()
}//end class
