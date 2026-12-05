<?php

/**
 * Lets an adapter read its capabilities and auth modes from its connector manifest entry.
 *
 * @category Service
 * @package  OCA\Integriq\Service\Adapter
 *
 * @author    Conduction Development Team <info@conduction.nl>
 * @copyright 2026 Conduction B.V.
 * @license   EUPL-1.2 https://joinup.ec.europa.eu/collection/eupl/eupl-text-eupl-12
 *
 * @link https://conduction.nl
 *
 * SPDX-FileCopyrightText: 2026 Conduction B.V. <info@conduction.nl>
 * SPDX-License-Identifier: EUPL-1.2
 */

declare(strict_types=1);

namespace OCA\Integriq\Service\Adapter;

/**
 * Reads the entry whose id is the adapter's own id from the app manifest, or from another
 * manifest handed over with withConnectorManifest().
 *
 * @spec openspec/specs/data-infra-connectors/spec.md#requirement-each-registered-adapter-shall-declare-its-connector-manifest-entry-per-adr-024-with-a-fixed-minimum-field-set-req-dic-002
 */
trait ReadsConnectorManifest {

	/**
	 * The manifest entries; the app's own manifest until one is set.
	 *
	 * @var ConnectorManifest|null
	 */
	private ?ConnectorManifest $connectorManifest = null;

	/**
	 * The adapter id, which is also its manifest entry id.
	 *
	 * @return string
	 *
	 * @spec openspec/specs/data-infra-connectors/spec.md#requirement-each-registered-adapter-shall-declare-its-connector-manifest-entry-per-adr-024-with-a-fixed-minimum-field-set-req-dic-002
	 */
	abstract public function getId(): string;

	/**
	 * A copy of this adapter that reads its entry from another manifest.
	 *
	 * @param ConnectorManifest $connectorManifest The manifest entries to read from.
	 *
	 * @return static
	 *
	 * @spec openspec/specs/data-infra-connectors/spec.md#requirement-each-registered-adapter-shall-declare-its-connector-manifest-entry-per-adr-024-with-a-fixed-minimum-field-set-req-dic-002
	 */
	public function withConnectorManifest(ConnectorManifest $connectorManifest): static {
		$copy = clone $this;
		$copy->connectorManifest = $connectorManifest;
		return $copy;
	}//end withConnectorManifest()

	/**
	 * How the adapter authenticates, as its manifest entry declares (REQ-DIC-002).
	 *
	 * @return array<int,string>
	 *
	 * @spec openspec/specs/data-infra-connectors/spec.md#requirement-each-registered-adapter-shall-declare-its-connector-manifest-entry-per-adr-024-with-a-fixed-minimum-field-set-req-dic-002
	 */
	public function getAuthModes(): array {
		return $this->connectorManifest()->authModes(id: $this->getId());
	}//end getAuthModes()

	/**
	 * The manifest entries this adapter reads from.
	 *
	 * @return ConnectorManifest
	 *
	 * @spec openspec/specs/data-infra-connectors/spec.md#requirement-each-registered-adapter-shall-declare-its-connector-manifest-entry-per-adr-024-with-a-fixed-minimum-field-set-req-dic-002
	 */
	protected function connectorManifest(): ConnectorManifest {
		if ($this->connectorManifest === null) {
			$this->connectorManifest = new ConnectorManifest();
		}

		return $this->connectorManifest;
	}//end connectorManifest()
}//end trait
