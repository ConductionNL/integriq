<?php

/**
 * Integriq FlowToken.
 *
 * Mutable container that carries the original + amended request / response /
 * sync-input / sync-output payloads across the rule pipeline.
 *
 * @category Service
 * @package  OCA\Integriq\Service\Helper
 *
 * @author    Conduction Development Team <info@conduction.nl>
 * @copyright 2024 Conduction B.V.
 * @license   EUPL-1.2 https://joinup.ec.europa.eu/collection/eupl/eupl-text-eupl-12
 *
 * @version GIT: <git_id>
 *
 * @link https://www.Integriq.nl
 *
 * SPDX-FileCopyrightText: 2025 Conduction B.V. <info@conduction.nl>
 * SPDX-License-Identifier: EUPL-1.2
 */

namespace OCA\Integriq\Service\Helper;

use OCA\Integriq\Util\SafeXmlParser;
use OCP\AppFramework\Http\Response;
use OCP\IRequest;

/**
 * Container for original + amended payloads passed through the rule pipeline.
 *
 * @SuppressWarnings(PHPMD.BooleanArgumentFlag)
 */
class FlowToken {

	/**
	 * Original request snapshot.
	 *
	 * @var array
	 */
	private array $requestOriginal;

	/**
	 * Amended request snapshot.
	 *
	 * @var array
	 */
	private array $requestAmended;

	/**
	 * Original response snapshot.
	 *
	 * @var array
	 */
	private array $responseOriginal;

	/**
	 * Amended response snapshot.
	 *
	 * @var array
	 */
	private array $responseAmended;

	/**
	 * Original sync input snapshot.
	 *
	 * @var array
	 */
	private array $syncInputOriginal;

	/**
	 * Amended sync input snapshot.
	 *
	 * @var array
	 */
	private array $syncInputAmended;

	/**
	 * Original sync output snapshot.
	 *
	 * @var array
	 */
	private array $syncOutputOriginal;

	/**
	 * Amended sync output snapshot.
	 *
	 * @var array
	 */
	private array $syncOutputAmended;

	/**
	 * Constructor.
	 *
	 * @param $requestOriginal Original inbound request or pre-built array payload.
	 * @param $responseOriginal Original outbound response or pre-built array payload.
	 * @param array $syncInputOriginal Original sync input snapshot.
	 * @param array $syncOutputOriginal Original sync output snapshot.
	 * @param string|null $path Request path used when serialising a Request.
	 *
	 * @spec openspec/specs/flow-token-helper/spec.md
	 */
	public function __construct(
		IRequest|array $requestOriginal = [],
		Response|array $responseOriginal = [],
		array $syncInputOriginal = [],
		array $syncOutputOriginal = [],
		?string $path = null,
	) {
		$this->setRequestOriginal(requestOriginal: $requestOriginal, path: $path);
		$this->setRequestAmended(requestAmended: $this->getRequestOriginal());

		$this->setResponseOriginal(responseOriginal: $responseOriginal);
		$this->setResponseAmended(responseAmended: $this->getResponseOriginal());

		$this->setSyncInputOriginal(syncInputOriginal: $syncInputOriginal);
		$this->setSyncInputAmended(syncInputAmended: $this->getSyncInputOriginal());

		$this->setSyncOutputOriginal(syncOutputOriginal: $syncOutputOriginal);
		$this->setSyncOutputAmended(syncOutputAmended: $this->getSyncOutputOriginal());

	}//end __construct()

	/**
	 * Filter $_SERVER for HTTP_* headers, optionally including proxy headers.
	 *
	 * @param array $server Server array (typically $request->server).
	 * @param boolean $proxyHeaders Whether to include X-Forwarded-* / X-Real-IP / X-Original-URI.
	 *
	 * @return array Map of lowercase header name to value.
	 *
	 * @spec openspec/specs/flow-token-helper/spec.md
	 */
	private function getHeaders(array $server, bool $proxyHeaders = false): array {
		$headers = [];
		foreach ($server as $key => $value) {
			if ($this->isKeptHeader(key: (string)$key, proxyHeaders: $proxyHeaders) === true) {
				$headers[strtolower(string: substr(string: (string)$key, offset: 5))] = $value;
			}
		}

		return $headers;

	}//end getHeaders()

	/**
	 * Whether a server key is a request header the token keeps.
	 *
	 * Only `HTTP_*` keys are headers. Without proxy headers, the forwarding
	 * headers a proxy adds (`X-Forwarded-*`, `X-Real-IP`, `X-Original-URI`)
	 * are dropped.
	 *
	 * @param string $key          The server key.
	 * @param bool   $proxyHeaders Whether proxy headers are kept.
	 *
	 * @return bool
	 *
	 * @spec openspec/specs/flow-token-helper/spec.md
	 */
	private function isKeptHeader(string $key, bool $proxyHeaders): bool {
		if (str_starts_with($key, 'HTTP_') === false) {
			return false;
		}

		if ($proxyHeaders === true) {
			return true;
		}

		return str_starts_with(haystack: $key, needle: 'HTTP_X_FORWARDED') === false
			&& in_array($key, ['HTTP_X_REAL_IP', 'HTTP_X_ORIGINAL_URI'], true) === false;

	}//end isKeptHeader()

	/**
	 * Gets the raw content for a http request from the input stream.
	 *
	 * @return string The raw content body for a http request.
	 *
	 * @spec openspec/specs/flow-token-helper/spec.md
	 */
	private function getRawContent(): string {
		$content = file_get_contents(filename: 'php://input');
		if ($content === false) {
			return '';
		}

		return $content;
	}//end getRawContent()

	/**
	 * Check if content appears to be XML.
	 *
	 * @param string $content Content to check.
	 *
	 * @return boolean True if content is valid XML.
	 *
	 * @spec openspec/specs/flow-token-helper/spec.md
	 */
	private function looksLikeXml(string $content): bool {
		// Suppress XML errors.
		libxml_use_internal_errors(true);

		// Use the safe parser so the XXE loader cannot leak in from SOAPService.
		$result = (SafeXmlParser::parse($content) !== false);

		// Clear any XML errors.
		libxml_clear_errors();

		return $result;
	}//end looksLikeXml()

	/**
	 * Read a multipart/form-data body as [fields, files].
	 *
	 * On POST, PHP has already parsed the body into $_POST and $_FILES and the
	 * input stream is consumed, so those are the body. For any other method the
	 * body is only readable through request_parse_body(), which exists from
	 * PHP 8.4 on; on PHP 8.3 (allowed by composer.json) such a body cannot be
	 * parsed and counts as empty, and a malformed body counts as empty too.
	 *
	 * @param string $method The request method.
	 *
	 * @return array{0: array, 1: array} The form fields and the uploaded files.
	 *
	 * @SuppressWarnings(PHPMD.Superglobals) On POST the consumed body exists only as $_POST and $_FILES; IRequest exposes no list of uploads.
	 *
	 * @spec openspec/specs/flow-token-helper/spec.md
	 */
	private function readMultipartBody(string $method): array {
		if (strtoupper($method) === 'POST') {
			return [$_POST, $_FILES];
		}

		if (function_exists('request_parse_body') === false) {
			return [[], []];
		}

		try {
			return request_parse_body();
		} catch (\Throwable) {
			return [[], []];
		}
	}//end readMultipartBody()

	/**
	 * Parse a multipart/form-data body: the form fields plus each readable upload's contents.
	 *
	 * @param string $method The HTTP method of the inbound request.
	 *
	 * @return array The form fields merged with the uploaded files' contents.
	 *
	 * @spec openspec/specs/flow-token-helper/spec.md
	 */
	private function parseMultipartContent(string $method): array {
		[$post, $files] = $this->readMultipartBody(method: $method);

		$parsedFiles = array_filter(array_map(callback: $this->readUpload(...), array: $files), callback: is_string(...));

		return array_merge($post, $parsedFiles);
	}//end parseMultipartContent()

	/**
	 * The contents of one received upload, or false when it is not a single readable file.
	 *
	 * Only a single, successfully received upload has a readable tmp_name; a failed
	 * upload or a name[] group is left out instead of read as ''.
	 *
	 * @param mixed $file One entry of the uploaded-files array.
	 *
	 * @return string|false The file contents, or false.
	 *
	 * @spec openspec/specs/flow-token-helper/spec.md
	 */
	private function readUpload(mixed $file): string|false {
		$tmpName = $file['tmp_name'] ?? null;
		if (is_string($tmpName) === false || $tmpName === '' || ($file['error'] ?? UPLOAD_ERR_OK) !== UPLOAD_ERR_OK) {
			return false;
		}

		return file_get_contents($tmpName);
	}//end readUpload()

	/**
	 * Whether the content type or the body itself says the body is XML.
	 *
	 * @param string $contentType The request Content-Type header.
	 * @param string $content The raw request body.
	 *
	 * @return bool True when the body should be tried as XML.
	 *
	 * @spec openspec/specs/flow-token-helper/spec.md
	 */
	private function isXmlContent(string $contentType, string $content): bool {
		return in_array($contentType, ['application/xml', 'text/xml'], true) === true
			|| ($contentType === '' && $this->looksLikeXml(content: $content) === true);
	}//end isXmlContent()

	/**
	 * Decode an XML body into an array, or null when the body is not XML or does not parse.
	 *
	 * @param string $contentType The request Content-Type header.
	 * @param string $content The raw request body.
	 *
	 * @return array|null The decoded structure, or null on a parse failure.
	 *
	 * @spec openspec/specs/flow-token-helper/spec.md
	 */
	private function decodeXml(string $contentType, string $content): ?array {
		if ($this->isXmlContent(contentType: $contentType, content: $content) === false) {
			return null;
		}

		libxml_use_internal_errors(true);
		$xml = SafeXmlParser::parse($content);
		libxml_clear_errors();

		return match ($xml) {
			false => null,
			default => json_decode(json_encode($xml), true),
		};
	}//end decodeXml()

	/**
	 * Parse raw content into structured data based on content type.
	 *
	 * @param $request The inbound request used to determine content type and fallback parameters.
	 *
	 * @return mixed Parsed data (array for JSON/XML) or original string.
	 *
	 * @spec openspec/specs/flow-token-helper/spec.md
	 */
	private function parseContent(IRequest $request): mixed {
		$contentType = $request->getHeader('Content-Type');

		if (str_contains($contentType, 'multipart/form-data') === true) {
			return $this->parseMultipartContent(method: $request->getMethod());
		}

		$content = $this->getRawContent();

		// Try JSON decode first. Only an object or array body becomes the
		// parameters: a scalar body (5, "text", true) cannot be merged into them.
		$json = json_decode($content, true);
		if (is_array($json) === true) {
			return $json;
		}

		// Try XML decode if content type suggests XML or content looks like XML,
		// else return the request parameters as fallback.
		$xml = $this->decodeXml(contentType: $contentType, content: $content);

		return $xml ?? $request->getParams();
	}//end parseContent()

	/**
	 * Set the original request, normalising Request objects into an array shape.
	 *
	 * @param $requestOriginal The original request payload.
	 * @param string|null $path Path used when serialising a Request.
	 *
	 * @SuppressWarnings(PHPMD.Superglobals) The request's HTTP headers are read from $_SERVER; IRequest exposes no list of all of them.
	 *
	 * @return array The stored array shape.
	 *
	 * @spec openspec/specs/flow-token-helper/spec.md
	 */
	public function setRequestOriginal(array|IRequest $requestOriginal, ?string $path = null): array {
		if ($requestOriginal instanceof IRequest) {
			$request = $requestOriginal;
			$requestOriginal = [
				'method' => $request->getMethod(),
				'headers' => $this->getHeaders(server: $_SERVER, proxyHeaders: true),
				'parameters' => array_merge($request->getParams(), $this->parseContent(request: $request)),
				'path' => $path,
			];
		}

		$this->requestOriginal = $requestOriginal;

		return $this->requestOriginal;
	}//end setRequestOriginal()

	/**
	 * Get the original request snapshot.
	 *
	 * @return array
	 *
	 * @spec openspec/specs/flow-token-helper/spec.md
	 */
	public function getRequestOriginal(): array {
		return $this->requestOriginal;
	}//end getRequestOriginal()

	/**
	 * Set the amended request snapshot.
	 *
	 * @param array $requestAmended Amended request snapshot.
	 *
	 * @return array
	 *
	 * @spec openspec/specs/flow-token-helper/spec.md
	 */
	public function setRequestAmended(array $requestAmended): array {
		$this->requestAmended = $requestAmended;

		return $this->requestAmended;
	}//end setRequestAmended()

	/**
	 * Get the amended request snapshot.
	 *
	 * @return array
	 *
	 * @spec openspec/specs/flow-token-helper/spec.md
	 */
	public function getRequestAmended(): array {
		return $this->requestAmended;
	}//end getRequestAmended()

	/**
	 * Set the original response, normalising Response objects into an array shape.
	 *
	 * @param array|Response $responseOriginal Original response or pre-built array payload.
	 *
	 * @return array The stored array shape.
	 *
	 * @spec openspec/specs/flow-token-helper/spec.md
	 */
	public function setResponseOriginal(array|Response $responseOriginal): array {
		if ($responseOriginal instanceof Response) {
			$data = [];
			if (method_exists($responseOriginal, 'getData') === true) {
				$data = $responseOriginal->getData();
			}

			$responseOriginal = [
				'data' => $data,
				'headers' => $responseOriginal->getHeaders(),
				'status' => $responseOriginal->getStatus(),
				'cookies' => $responseOriginal->getCookies(),
			];
		}

		$this->responseOriginal = $responseOriginal;

		return $responseOriginal;
	}//end setResponseOriginal()

	/**
	 * Get the original response snapshot.
	 *
	 * @return array
	 *
	 * @spec openspec/specs/flow-token-helper/spec.md
	 */
	public function getResponseOriginal(): array {
		return $this->responseOriginal;
	}//end getResponseOriginal()

	/**
	 * Set the amended response snapshot.
	 *
	 * @param array $responseAmended Amended response snapshot.
	 *
	 * @return array
	 *
	 * @spec openspec/specs/flow-token-helper/spec.md
	 */
	public function setResponseAmended(array $responseAmended): array {
		$this->responseAmended = $responseAmended;

		return $this->responseAmended;
	}//end setResponseAmended()

	/**
	 * Get the amended response snapshot.
	 *
	 * @return array
	 *
	 * @spec openspec/specs/flow-token-helper/spec.md
	 */
	public function getResponseAmended(): array {
		return $this->responseAmended;
	}//end getResponseAmended()

	/**
	 * Set the original sync input snapshot.
	 *
	 * @param array $syncInputOriginal Original sync input snapshot.
	 *
	 * @return array
	 *
	 * @spec openspec/specs/flow-token-helper/spec.md
	 */
	public function setSyncInputOriginal(array $syncInputOriginal): array {
		$this->syncInputOriginal = $syncInputOriginal;

		return $this->syncInputOriginal;
	}//end setSyncInputOriginal()

	/**
	 * Get the original sync input snapshot.
	 *
	 * @return array
	 *
	 * @spec openspec/specs/flow-token-helper/spec.md
	 */
	public function getSyncInputOriginal(): array {
		return $this->syncInputOriginal;
	}//end getSyncInputOriginal()

	/**
	 * Set the amended sync input snapshot.
	 *
	 * @param array $syncInputAmended Amended sync input snapshot.
	 *
	 * @return array
	 *
	 * @spec openspec/specs/flow-token-helper/spec.md
	 */
	public function setSyncInputAmended(array $syncInputAmended): array {
		$this->syncInputAmended = $syncInputAmended;
		return $this->syncInputAmended;
	}//end setSyncInputAmended()

	/**
	 * Get the amended sync input snapshot.
	 *
	 * @return array
	 *
	 * @spec openspec/specs/flow-token-helper/spec.md
	 */
	public function getSyncInputAmended(): array {
		return $this->syncInputAmended;
	}//end getSyncInputAmended()

	/**
	 * Set the original sync output snapshot.
	 *
	 * @param array $syncOutputOriginal Original sync output snapshot.
	 *
	 * @return array
	 *
	 * @spec openspec/specs/flow-token-helper/spec.md
	 */
	public function setSyncOutputOriginal(array $syncOutputOriginal): array {
		$this->syncOutputOriginal = $syncOutputOriginal;
		return $this->syncOutputOriginal;
	}//end setSyncOutputOriginal()

	/**
	 * Get the original sync output snapshot.
	 *
	 * @return array
	 *
	 * @spec openspec/specs/flow-token-helper/spec.md
	 */
	public function getSyncOutputOriginal(): array {
		return $this->syncOutputOriginal;
	}//end getSyncOutputOriginal()

	/**
	 * Set the amended sync output snapshot.
	 *
	 * @param array $syncOutputAmended Amended sync output snapshot.
	 *
	 * @return array
	 *
	 * @spec openspec/specs/flow-token-helper/spec.md
	 */
	public function setSyncOutputAmended(array $syncOutputAmended): array {
		$this->syncOutputAmended = $syncOutputAmended;
		return $this->syncOutputAmended;
	}//end setSyncOutputAmended()

	/**
	 * Get the amended sync output snapshot.
	 *
	 * @return array
	 *
	 * @spec openspec/specs/flow-token-helper/spec.md
	 */
	public function getSyncOutputAmended(): array {
		return $this->syncOutputAmended;
	}//end getSyncOutputAmended()

	/**
	 * Serialise the FlowToken into an array suitable for json encoding.
	 *
	 * @return array
	 *
	 * @spec openspec/specs/flow-token-helper/spec.md
	 */
	public function __serialize(): array {
		return [
			'requestOriginal' => $this->requestOriginal,
			'requestAmended' => $this->requestAmended,
			'responseOriginal' => $this->responseOriginal,
			'responseAmended' => $this->responseAmended,
			'syncInputOriginal' => $this->syncInputOriginal,
			'syncInputAmended' => $this->syncInputAmended,
			'syncOutputOriginal' => $this->syncOutputOriginal,
			'syncOutputAmended' => $this->syncOutputAmended,
		];

	}//end __serialize()
}//end class
