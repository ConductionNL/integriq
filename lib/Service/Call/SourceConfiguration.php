<?php

/**
 * A source's `configuration`, split into request options and lifecycle settings.
 *
 * A source's configuration holds two kinds of settings. Request options shape
 * every outbound call: Guzzle's request options (`headers`, `query`, `auth`,
 * `timeout`, ...) and the call engine's own call settings (`authentication`,
 * `location`, the method overrides, `preRequest`/`postRequest`, ...). Lifecycle
 * settings describe the source itself: its webhook and app registration, its
 * connection probe, its pace, an adapter's settings. Only request options are
 * merged into a call, rendered as Twig and logged with it.
 *
 * Request options are declared: a top-level key is one when its name (or, for a
 * dotted key such as `headers.Accept`, its first segment) is in
 * {@see self::REQUEST_OPTIONS}, and every key under `configuration.request` is
 * one. Any other key is a lifecycle setting, so a new lifecycle setting stays
 * out of the request without the call engine knowing its name.
 *
 * @category Service
 * @package  OCA\Integriq\Service\Call
 *
 * @author    Conduction Development Team <info@conduction.nl>
 * @copyright 2026 Conduction B.V.
 * @license   EUPL-1.2 https://joinup.ec.europa.eu/collection/eupl/eupl-text-eupl-12
 *
 * SPDX-License-Identifier: EUPL-1.2
 * SPDX-FileCopyrightText: 2026 Conduction B.V. <info@conduction.nl>
 *
 * @link https://www.integriq.nl
 *
 * @spec openspec/changes/source-request-lifecycle-split/specs/http-call-engine/spec.md#requirement-only-a-sources-request-options-reach-a-call-req-srl-001
 */

declare(strict_types=1);

namespace OCA\Integriq\Service\Call;

/**
 * Splits a source configuration into request options and lifecycle settings.
 *
 * @spec openspec/changes/source-request-lifecycle-split/specs/http-call-engine/spec.md#requirement-only-a-sources-request-options-reach-a-call-req-srl-001
 */
final class SourceConfiguration implements SourceConfigurationSeparatorInterface {

	/**
	 * The sub-object that holds request options explicitly.
	 *
	 * @var string
	 */
	public const REQUEST_KEY = 'request';

	/**
	 * Guzzle's request options (every GuzzleHttp\RequestOptions value).
	 *
	 * @var string[]
	 */
	public const GUZZLE_OPTIONS = [
		'allow_redirects',
		'auth',
		'body',
		'cert',
		'cert_type',
		'connect_timeout',
		'cookies',
		'crypto_groups',
		'crypto_method',
		'crypto_method_max',
		'curl',
		'debug',
		'decode_content',
		'delay',
		'expect',
		'force_ip_resolve',
		'form_params',
		'headers',
		'http_errors',
		'idn_conversion',
		'json',
		'multipart',
		'multiplex',
		'on_headers',
		'on_stats',
		'on_trailers',
		'progress',
		'protocols',
		'proxy',
		'proxy_tls',
		'query',
		'read_timeout',
		'request_factory',
		'response_factory',
		'retries',
		'sink',
		'ssl_key',
		'ssl_key_type',
		'stream',
		'stream_context',
		'stream_factory',
		'synchronous',
		'timeout',
		'uri_factory',
		'verify',
		'version',
	];

	/**
	 * The call engine's call settings a source may declare at the top of its configuration.
	 *
	 * The body-capture flag is not one: only a listed caller keeps bodies
	 * (outbound-call-log REQ-OCD-010), never a source's configuration.
	 *
	 * @var string[]
	 */
	public const CALL_SETTINGS = [
		'authentication',
		'location',
		'createMethod',
		'updateMethod',
		'destroyMethod',
		'listMethod',
		'readMethod',
		'preRequest',
		'postRequest',
		'logFields',
		'retryPolicy',
		'pagination',
	];

	/**
	 * Call settings read from the top of the configuration only, never from `request`.
	 *
	 * The credential broker and the base URL resolution read them from the
	 * source's configuration directly.
	 *
	 * @var string[]
	 */
	public const TOP_LEVEL_ONLY = ['authentication', 'location'];

	/**
	 * Lifecycle settings integriq reads from a source's configuration.
	 *
	 * Not needed to keep them out of a call (every undeclared key stays out); the
	 * {@see self::separate()} migration leaves these where their readers expect them.
	 *
	 * @var string[]
	 */
	public const LIFECYCLE_SETTINGS = [
		'acceptedStatusCodes',
		'acceptsProviderRequests',
		'accessToken',
		'accountSid',
		'action',
		'algorithm',
		'applicatie',
		'approval',
		'attribution',
		'avgBsnPolicy',
		'backfillFrom',
		'baseUrl',
		'berichtsoorten',
		'callerLookupSource',
		'caseIdentificationStrategy',
		'certificateRef',
		'channelId',
		'client_assertion_type',
		'client_secret',
		'compositeFanout',
		'cursor',
		'cursorField',
		'decompress',
		'decompressMaxBytes',
		'directory',
		'endpoint',
		'environment',
		'error',
		'expiryWarningDays',
		'export',
		'fetch_file',
		'fileFetchMode',
		'flow',
		'format',
		'freeMessageTemplates',
		'handlerGroup',
		'historyLocation',
		'hostKeyFingerprint',
		'html',
		'htmlFields',
		'htmlSelector',
		'idPosition',
		'import',
		'isEnabled',
		'isTest',
		'linkedTypes',
		'maxConcurrentFetches',
		'maxFileSize',
		'maxInFlightFetchBytes',
		'maxPages',
		'method',
		'mock',
		'mockMeta',
		'mockMode',
		'mockParticipants',
		'mockResponse',
		'mockStatuses',
		'objectNameField',
		'onderwerpobject',
		'organisatie',
		'organisatieId',
		'organisation_id',
		'owningApp',
		'ownerUid',
		'pace',
		'pageSize',
		'paginationFirstPage',
		'paginationIn',
		'paginationMode',
		'paginationQuery',
		'paging',
		'password',
		'permanentWsdl',
		'plugin',
		'port',
		'preferSource',
		'probeEndpoint',
		'probeExpect',
		'probeSteps',
		'provider',
		'referentienummer',
		'registration',
		'relationFields',
		'requestedBy',
		'resultsPosition',
		'rootPath',
		'routeProvider',
		'secret',
		'senderId',
		'soapVersion',
		'synchronization',
		'synchronizationConfig',
		'templateMapping',
		'tenant',
		'totalPosition',
		'translationProvider',
		'type',
		'unique',
		'username',
		'webhook',
		'webhookSignature',
		'webhook_signature',
		'workspaceAdapter',
		'wsdl',
		'zipMembers',
	];

	/**
	 * Whether a top-level configuration key is a request option.
	 *
	 * @param string $key The key; a dotted key counts by its first segment.
	 *
	 * @return boolean True for a declared Guzzle option or call setting.
	 *
	 * @spec openspec/changes/source-request-lifecycle-split/specs/http-call-engine/spec.md#requirement-only-a-sources-request-options-reach-a-call-req-srl-001
	 */
	public function isRequestOption(string $key): bool {
		$root = explode('.', $key, 2)[0];

		return in_array($root, self::GUZZLE_OPTIONS, true) === true
			|| in_array($root, self::CALL_SETTINGS, true) === true;
	}//end isRequestOption()

	/**
	 * The request options of a configuration: the declared top-level keys, then `request`.
	 *
	 * A key under `request` wins over the same top-level key. `authentication`
	 * and `location` under `request` are ignored ({@see self::TOP_LEVEL_ONLY}).
	 * Dotted keys are returned as they are; the caller expands them.
	 *
	 * @param array $configuration The source's configuration.
	 *
	 * @return array The request options.
	 *
	 * @spec openspec/changes/source-request-lifecycle-split/specs/http-call-engine/spec.md#requirement-only-a-sources-request-options-reach-a-call-req-srl-001
	 */
	public function requestOptions(array $configuration): array {
		$options = [];
		foreach ($configuration as $key => $value) {
			if ($this->isRequestOption(key: (string) $key) === true) {
				$options[$key] = $value;
			}
		}

		$explicit = ($configuration[self::REQUEST_KEY] ?? null);
		if (is_array($explicit) === false) {
			return $options;
		}

		foreach (self::TOP_LEVEL_ONLY as $key) {
			unset($explicit[$key]);
		}

		return array_replace_recursive($options, $explicit);
	}//end requestOptions()

	/**
	 * The lifecycle settings of a configuration: every key that is not a request option.
	 *
	 * @param array $configuration The source's configuration.
	 *
	 * @return array The lifecycle settings.
	 *
	 * @spec openspec/changes/source-request-lifecycle-split/specs/http-call-engine/spec.md#requirement-only-a-sources-request-options-reach-a-call-req-srl-001
	 */
	public function lifecycleSettings(array $configuration): array {
		$settings = [];
		foreach ($configuration as $key => $value) {
			if ((string) $key === self::REQUEST_KEY || $this->isRequestOption(key: (string) $key) === true) {
				continue;
			}

			$settings[$key] = $value;
		}

		return $settings;
	}//end lifecycleSettings()

	/**
	 * Copy the keys a call carried before the split, but that are neither declared request options nor known lifecycle settings, into `request`.
	 *
	 * Before the split every key of a configuration was merged into a call, so a
	 * key the call engine does not declare (an option of a newer Guzzle, a
	 * custom handler option) reached the request. Copying it into `request`
	 * keeps it there. The top-level key is kept as well, so a reader of it that
	 * is not in {@see self::LIFECYCLE_SETTINGS} still finds it. A key `request`
	 * already holds is left alone.
	 *
	 * @param array $configuration The source's configuration.
	 *
	 * @return array{configuration: array, copied: string[]} The configuration, and the keys copied.
	 *
	 * @spec openspec/changes/source-request-lifecycle-split/specs/http-call-engine/spec.md#requirement-a-repair-step-keeps-every-existing-source-sending-what-it-sent-req-srl-002
	 */
	public function separate(array $configuration): array {
		$explicit = ($configuration[self::REQUEST_KEY] ?? []);
		if (array_key_exists(self::REQUEST_KEY, $configuration) === true && is_array($explicit) === false) {
			// A scalar `request` was a request option of its own before the split; leave the configuration as it is.
			return ['configuration' => $configuration, 'copied' => []];
		}

		$copied = [];
		foreach ($configuration as $key => $value) {
			$key = (string) $key;
			if ($key === self::REQUEST_KEY
				|| $this->isRequestOption(key: $key) === true
				|| in_array(explode('.', $key, 2)[0], self::LIFECYCLE_SETTINGS, true) === true
				|| array_key_exists($key, $explicit) === true
			) {
				continue;
			}

			$explicit[$key] = $value;
			$copied[]       = $key;
		}

		if ($copied !== []) {
			$configuration[self::REQUEST_KEY] = $explicit;
		}

		return ['configuration' => $configuration, 'copied' => $copied];
	}//end separate()
}//end class
