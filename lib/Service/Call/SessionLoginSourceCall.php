<?php

/**
 * Sends the calls of a `session-login` source: log in, send with the session token, renew once.
 *
 * The login is judged by the source's read-only guard before it is built, like any
 * other call of the source, so a read-only source logs in only when it declares its
 * login in `readOnlyAllow`. The login body's credential placeholders are resolved
 * through the credential broker only at that moment, and the session token is kept in
 * memory for the life of this object; nothing is written back.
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
 */

declare(strict_types=1);

namespace OCA\Integriq\Service\Call;

use GuzzleHttp\ClientInterface;
use GuzzleHttp\Psr7\Response;
use OCA\Integriq\Exception\SessionLoginException;
use OCA\Integriq\Service\BrokeredCallConfigurationException;
use OCA\Integriq\Service\BrokeredCallServiceInterface;
use Psr\Http\Message\ResponseInterface;
use Throwable;

/**
 * Logs a `session-login` source in through a declared login call and sends its calls with the token.
 *
 * @spec openspec/changes/eboekhouden-shillinq-package/specs/http-call-engine/spec.md#requirement-a-source-can-log-in-with-a-session-it-opens-through-a-login-call-req-slg-001
 */
final class SessionLoginSourceCall {
	/**
	 * The source `auth` value this sender serves.
	 */
	public const TYPE = 'session-login';

	/**
	 * The session header per source uuid, held in memory only.
	 *
	 * @var array<string,array<string,string>>
	 */
	private array $sessions = [];

	/**
	 * Constructor.
	 *
	 * @param BrokeredCallServiceInterface $broker   Resolves the login body's credential placeholders.
	 * @param ClientInterface              $client   Sends the login, the calls and the logout.
	 * @param SessionCallRecorder|null     $recorder Records each login without its body or token.
	 */
	public function __construct(
		private readonly BrokeredCallServiceInterface $broker,
		private readonly ClientInterface $client,
		private readonly ?SessionCallRecorder $recorder = null,
	) {
	}//end __construct()

	/**
	 * Whether a source logs in with a session login.
	 *
	 * @param array<string,mixed> $sourceData The source's data.
	 *
	 * @return bool
	 *
	 * @spec openspec/changes/eboekhouden-shillinq-package/specs/http-call-engine/spec.md#requirement-a-source-can-log-in-with-a-session-it-opens-through-a-login-call-req-slg-001
	 */
	public static function applies(array $sourceData): bool {
		return is_string($sourceData['auth'] ?? null) === true
			&& strtolower(trim($sourceData['auth'])) === self::TYPE;
	}//end applies()

	/**
	 * Send one call in the source's session; a session failure answers 502 with a JSON `error`.
	 *
	 * @param array{source: \OCA\OpenRegister\Db\ObjectEntity, method: string, url: string, options: array} $request The call.
	 *
	 * @return ResponseInterface
	 *
	 * @spec openspec/changes/eboekhouden-shillinq-package/specs/http-call-engine/spec.md#scenario-the-first-call-logs-in-and-carries-the-session-token
	 * @spec openspec/changes/eboekhouden-shillinq-package/specs/http-call-engine/spec.md#scenario-a-read-only-source-that-does-not-declare-its-login-sends-nothing
	 */
	public function send(array $request): ResponseInterface {
		try {
			return $this->sendInSession(request: $request);
		} catch (SessionLoginException $exception) {
			return new Response(
				status: 502,
				headers: ['Content-Type' => 'application/json'],
				body: (string)json_encode(['error' => $exception->getMessage()], JSON_UNESCAPED_SLASHES)
			);
		}
	}//end send()

	/**
	 * Send a call with the session header, logging in again and repeating once on a 401.
	 *
	 * @param array $request The call.
	 *
	 * @return ResponseInterface
	 *
	 * @spec openspec/changes/eboekhouden-shillinq-package/specs/http-call-engine/spec.md#scenario-an-expired-session-is-renewed-once
	 */
	private function sendInSession(array $request): ResponseInterface {
		$settings = new SessionLoginSettings(sourceData: $request['source']->getObject());
		if ($settings->isLogout(method: $request['method'], url: $request['url']) === true) {
			return $this->logout(request: $request);
		}

		$response = $this->sendWith(request: $request, header: $this->session(request: $request, settings: $settings));
		if ($response->getStatusCode() !== 401) {
			return $response;
		}

		$this->forget(request: $request);

		return $this->sendWith(request: $request, header: $this->session(request: $request, settings: $settings));
	}//end sendInSession()

	/**
	 * Send the declared logout with the session header and forget the session.
	 *
	 * Without an open session nothing is sent: there is nothing to end.
	 *
	 * @param array $request The logout call.
	 *
	 * @return ResponseInterface
	 *
	 * @spec openspec/changes/eboekhouden-shillinq-package/specs/http-call-engine/spec.md#scenario-the-logout-call-ends-the-session
	 */
	private function logout(array $request): ResponseInterface {
		$header = ($this->sessions[self::key(request: $request)] ?? null);
		if ($header === null) {
			return new Response(status: 204);
		}

		$this->forget(request: $request);

		return $this->sendWith(request: $request, header: $header);
	}//end logout()

	/**
	 * The session header of the source, logging in when there is none yet.
	 *
	 * @param array                $request  The call.
	 * @param SessionLoginSettings $settings The source's session description.
	 *
	 * @return array<string,string>
	 */
	private function session(array $request, SessionLoginSettings $settings): array {
		$key = self::key(request: $request);
		if (isset($this->sessions[$key]) === false) {
			$this->sessions[$key] = $settings->headerFrom(response: $this->login(request: $request, settings: $settings));
		}

		return $this->sessions[$key];
	}//end session()

	/**
	 * Send the login call, after the read-only guard has let it through.
	 *
	 * @param array                $request  The call that needs the session.
	 * @param SessionLoginSettings $settings The source's session description.
	 *
	 * @return ResponseInterface The login's successful answer.
	 *
	 * @throws SessionLoginException When the guard refuses the login, or the login fails.
	 */
	private function login(array $request, SessionLoginSettings $settings): ResponseInterface {
		$sourceData = $request['source']->getObject();
		$this->guardReadOnly(sourceData: $sourceData, settings: $settings);

		$response = $this->transfer(
			line: $settings->loginLine(),
			target: [
				'source'  => $request['source'],
				'url'     => $settings->loginUrl(),
				'options' => $settings->loginOptions(resolved: $this->resolved(sourceData: $sourceData)),
			]
		);
		$this->guardAccepted(response: $response);

		return $response;
	}//end login()

	/**
	 * Refuse a login answer that is not a 2xx.
	 *
	 * @param ResponseInterface $response The login's answer.
	 *
	 * @return void
	 *
	 * @throws SessionLoginException When the login was refused.
	 */
	private function guardAccepted(ResponseInterface $response): void {
		if ($response->getStatusCode() < 200 || $response->getStatusCode() >= 300) {
			throw new SessionLoginException(message: 'The session login was refused with HTTP ' . $response->getStatusCode() . '.');
		}
	}//end guardAccepted()

	/**
	 * Refuse the login when the source is read-only for it.
	 *
	 * @param array                $sourceData The source's data.
	 * @param SessionLoginSettings $settings   The source's session description.
	 *
	 * @return void
	 *
	 * @throws SessionLoginException When the read-only guard refuses the login.
	 */
	private function guardReadOnly(array $sourceData, SessionLoginSettings $settings): void {
		$refusal = (new ReadOnlySource(sourceData: $sourceData))->refusal(line: $settings->loginLine(), config: []);
		if ($refusal !== null) {
			throw new SessionLoginException(message: 'The session login was not sent. ' . $refusal);
		}
	}//end guardReadOnly()

	/**
	 * Send the login request and record it; a transfer failure becomes a session failure that names no secret.
	 *
	 * @param CallRequestLine                                                  $line   The login's method and path.
	 * @param array{source: object, url: string, options: array<string,mixed>} $target The source, the login's URL and options.
	 *
	 * @return ResponseInterface
	 *
	 * @throws SessionLoginException When the request could not be completed.
	 *
	 * @spec openspec/changes/eboekhouden-shillinq-package/specs/http-call-engine/spec.md#scenario-the-session-login-is-in-the-call-log-without-its-secrets
	 */
	private function transfer(CallRequestLine $line, array $target): ResponseInterface {
		$sent = ['method' => $line->method, 'path' => $line->path, 'started' => hrtime(true)];
		try {
			$response = $this->client->request($line->method, $target['url'], $target['options']);
		} catch (Throwable $exception) {
			$message = 'The session login failed (' . $exception::class . ').';
			$this->record(target: $target, exchange: $sent + ['statusCode' => 0, 'statusMessage' => $message]);
			throw new SessionLoginException(message: $message);
		}

		$this->record(target: $target, exchange: $sent + ['statusCode' => $response->getStatusCode(), 'statusMessage' => $response->getReasonPhrase()]);

		return $response;
	}//end transfer()

	/**
	 * Hand a login's method, path, status and duration to the recorder, when there is one.
	 *
	 * A recorder that fails does not fail the login: the call log is an audit aid, not a gate.
	 *
	 * @param array $target   The source the login was sent for.
	 * @param array $exchange The method, path, status, status message and start time (hrtime).
	 *
	 * @return void
	 */
	private function record(array $target, array $exchange): void {
		if ($this->recorder === null) {
			return;
		}

		$exchange['durationMs'] = intdiv(hrtime(true) - $exchange['started'], 1000000);
		unset($exchange['started']);
		try {
			$this->recorder->record(source: $target['source'], exchange: $exchange);
		} catch (Throwable) {
			return;
		}
	}//end record()

	/**
	 * The source data with the login body's credential placeholders resolved.
	 *
	 * @param array<string,mixed> $sourceData The source as stored.
	 *
	 * @return array<string,mixed>
	 *
	 * @throws SessionLoginException When the broker cannot resolve them.
	 */
	private function resolved(array $sourceData): array {
		try {
			return $this->broker->hydrateInjectableCredentials(sourceData: $sourceData);
		} catch (BrokeredCallConfigurationException $exception) {
			throw new SessionLoginException(message: 'The session login credential could not be resolved: ' . $exception->getMessage());
		}
	}//end resolved()

	/**
	 * Send a call with the session header in place of any authorisation it carried.
	 *
	 * @param array                $request The call.
	 * @param array<string,string> $header  The session header.
	 *
	 * @return ResponseInterface
	 */
	private function sendWith(array $request, array $header): ResponseInterface {
		$options = $request['options'];
		$options['headers'] = array_merge((array)($options['headers'] ?? []), $header);

		return $this->client->request($request['method'], $request['url'], $options);
	}//end sendWith()

	/**
	 * Forget the source's session, so the next call logs in again.
	 *
	 * @param array $request The call.
	 *
	 * @return void
	 */
	private function forget(array $request): void {
		unset($this->sessions[self::key(request: $request)]);
	}//end forget()

	/**
	 * The key a source's session is held under.
	 *
	 * @param array $request The call.
	 *
	 * @return string
	 */
	private static function key(array $request): string {
		return (string)($request['source']->getUuid() ?? '') . '|' . (string)($request['source']->getId() ?? '');
	}//end key()
}//end class
