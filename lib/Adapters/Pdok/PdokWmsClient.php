<?php

/**
 * Abstract PDOK WMS adapter (OGC Web Map Service).
 *
 * Defines the polymorphic surface — `getCapabilities()`, `getMap()`,
 * `flavour()` — for the PDOK WMS dataset family. The mock flavour returns a
 * pre-recorded GetCapabilities document + a deterministic 1x1 PNG; the HTTP
 * flavour issues real outbound requests to `service.pdok.nl/...`.
 *
 * DI in {@see \OCA\Integriq\Adapters\AdaptersRegistrar} resolves this
 * abstract to the appropriate concrete flavour, gated on `pdok.feature_flag`.
 *
 * @category Adapter
 * @package  OCA\Integriq\Adapters\Pdok
 *
 * @author    Conduction Development Team <info@conduction.nl>
 * @copyright 2026 Conduction B.V.
 * @license   EUPL-1.2 https://joinup.ec.europa.eu/collection/eupl/eupl-text-eupl-12
 *
 * SPDX-License-Identifier: EUPL-1.2
 * SPDX-FileCopyrightText: 2026 Conduction B.V. <info@conduction.nl>
 *
 * @link https://www.integriq.nl
 */

declare(strict_types=1);

namespace OCA\Integriq\Adapters\Pdok;

/**
 * Polymorphic base for the PDOK WMS adapter family.
 *
 * Concrete subclasses live next to this file:
 *  - {@see PdokWmsClientMock} — deterministic canned XML + 1x1 PNG.
 *  - {@see PdokWmsClientHttp} — real OGC WMS calls against `service.pdok.nl`.
 *
 * `getCapabilities()` returns the raw GetCapabilities XML document for the
 * requested dataset; `getMap()` returns the binary PNG/JPEG produced by the
 * GetMap request. The dataset key matches the PDOK service slug (e.g.
 * `bgt`, `bag`, `top10nl`).
 */
abstract class PdokWmsClient {
	/**
	 * Return the GetCapabilities XML for the requested dataset.
	 *
	 * @param string $dataset PDOK WMS dataset key (e.g. `bgt`, `bag`).
	 *
	 * @return string The raw XML capabilities document.
	 */
	abstract public function getCapabilities(string $dataset): string;

	/**
	 * Render a GetMap PNG for the requested dataset, bbox and crs.
	 *
	 * @param string $dataset PDOK WMS dataset key.
	 * @param string $layer Layer name (per the dataset capabilities).
	 * @param array{0:float,1:float,2:float,3:float} $bbox Bounding box (minx,miny,maxx,maxy).
	 * @param array{crs?:string,width?:int,height?:int,format?:string} $view How to render it: CRS identifier
	 *                                                                       (default `EPSG:28992`), pixel width and
	 *                                                                       height (default 512) and image MIME type
	 *                                                                       (default `image/png`).
	 *
	 * @return string Raw image bytes.
	 */
	abstract public function getMap(
		string $dataset,
		string $layer,
		array $bbox,
		array $view = [],
	): string;

	/**
	 * Flavour identifier (mock | http).
	 *
	 * @return string
	 */
	abstract public function flavour(): string;
}//end class
