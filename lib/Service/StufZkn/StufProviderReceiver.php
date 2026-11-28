<?php

/**
 * Integriq StUF Provider Receiver.
 *
 * Answers the StUF-ZKN and StUF-BG provider requests a case system sends
 * (zakLv01, zakLk01, npsLv01, edcLk01) on behalf of the app that owns the
 * cases (decision 199). Integriq owns the wire: WS-Security, the envelope,
 * the stuurgegevens and the faults. The owning app owns the answer, which it
 * gives in the synchronous slot of a typed event. Nobody answering is a
 * StUF055 fault, never an empty La01: an empty answer would tell the case
 * system "no such zaak" when nobody looked.
 *
 * Ported from dossiq's StufSoapRequestDispatcher, StufEnvelopeInspector and
 * StufZknMessageResponder, whose handlers were stubs that always answered empty.
 *
 * @category Service
 * @package  OCA\Integriq\Service\StufZkn
 *
 * @author    Conduction Development Team <info@conduction.nl>
 * @copyright 2026 Conduction B.V.
 * @license   EUPL-1.2 https://joinup.ec.europa.eu/collection/eupl/eupl-text-eupl-12
 *
 * SPDX-FileCopyrightText: 2026 Conduction B.V. <info@conduction.nl>
 * SPDX-License-Identifier: EUPL-1.2
 *
 * @link https://www.Integriq.nl
 *
 * @spec openspec/specs/stuf-provider-receiver/spec.md#requirement-each-query-reaches-the-owning-app-as-a-typed-event
 */

declare(strict_types=1);

namespace OCA\Integriq\Service\StufZkn;

use OCA\Integriq\Event\StufCaseMutationEvent;
use OCA\Integriq\Event\StufCaseQueryEvent;
use OCA\Integriq\Event\StufDocumentMutationEvent;
use OCA\Integriq\Event\StufPersonQueryEvent;
use OCA\Integriq\Event\StufProviderQueryEvent;
use OCA\Integriq\Exception\StufZknProviderException;
use OCA\Integriq\Service\Stuf\StufXmlParser;
use OCA\Integriq\Service\StUFXMLBuilder;
use OCP\EventDispatcher\IEventDispatcher;
use Psr\Log\LoggerInterface;
use SimpleXMLElement;
use Throwable;

/**
 * Receives provider requests and answers them through the owning app.
 *
 * @psalm-type ProviderAnswer = array{statusCode:int,body:string}
 *
 * @SuppressWarnings(PHPMD.CouplingBetweenObjects)
 *
 * @spec openspec/specs/stuf-provider-receiver/spec.md#requirement-each-query-reaches-the-owning-app-as-a-typed-event
 */
class StufProviderReceiver implements StufProviderReceiverInterface {

	/**
	 * The berichttypes each route takes.
	 *
	 * @var array<string, string[]>
	 */
	public const MESSAGES = [
		self::SERVICE_CASES => ['zakLv01', 'zakLk01', 'edcLk01'],
		self::SERVICE_PERSONS => ['npsLv01'],
	];

	/**
	 * Most cases rendered into one zakLa01, however many the owning app hands back.
	 *
	 * @var integer
	 */
	private const MAX_CASES = 100;

	/**
	 * The request came in on integriq's own route.
	 *
	 * @var string
	 */
	private const ORIGIN_ROUTE = 'route';

	/**
	 * A sibling app handed the request over from its own URL.
	 *
	 * @var string
	 */
	private const ORIGIN_FORWARDED = 'forwarded';

	/**
	 * The widest refusal text sent to the external case system, in columns (a wide character counts two).
	 *
	 * @var int
	 */
	private const OUTWARD_REASON_LENGTH = 200;

	/**
	 * The HTTP status each refusal kind goes back with.
	 *
	 * None of them is rewritten on the way out: the routes sit on a plain
	 * Controller, and Nextcloud's OCSMiddleware only turns a 401 or 403 into a
	 * 200 for an OCSController (StufProviderReceiverTest reads each status after it).
	 *
	 * @var array<string, int>
	 */
	private const REFUSAL_STATUS = [
		StufProviderQueryEvent::REFUSAL_REFUSED => 400,
		StufProviderQueryEvent::REFUSAL_FORBIDDEN => 403,
		StufProviderQueryEvent::REFUSAL_NOT_FOUND => 404,
		StufProviderQueryEvent::REFUSAL_CONFLICT => 409,
	];

	/**
	 * Constructor.
	 *
	 * @param StufZdsMessageLog         $log         Source reads.
	 * @param StufZdsCredentialResolver $credentials Decrypts the source's UsernameToken.
	 * @param StUFXMLBuilder            $xml         Builds the La01, Bv01 and fault answers.
	 * @param IEventDispatcher          $dispatcher  Carries the question to the owning app.
	 * @param LoggerInterface           $logger      The logger.
	 * @param StufWsseInboundVerifier   $wsse        Checks the UsernameToken, with a replay window.
	 * @param StufXmlParser             $xmlParser   The hardened XML parser.
	 * @param StufProviderRequestReader $reader      Reads the question out of the envelope.
	 */
	public function __construct(
		private readonly StufZdsMessageLog $log,
		private readonly StufZdsCredentialResolver $credentials,
		private readonly StUFXMLBuilder $xml,
		private readonly IEventDispatcher $dispatcher,
		private readonly LoggerInterface $logger,
		private readonly StufWsseInboundVerifier $wsse,
		private readonly StufXmlParser $xmlParser = new StufXmlParser(),
		private readonly StufProviderRequestReader $reader = new StufProviderRequestReader(),
	) {

	}//end __construct()

	/**
	 * Receive one provider request.
	 *
	 * 200 with a zakLa01, npsLa01 or Bv03 when the owning app answered; 400 with
	 * a Fo02/Fo03 when the request is malformed, on the wrong route, carries a
	 * mutatiesoort this adapter does not carry out, or is refused by the app
	 * (403, 404 or 409 when the app says it is forbidden, not found or already
	 * there); 401 when the source or its credentials do not match; 413 when the
	 * body is too large; 500 with a StUF055 fault when nobody answered. A fault
	 * never travels as HTTP 200.
	 *
	 * @param string $rawXml   The raw request body.
	 * @param string $sourceId The integriq StUF-ZKN source the request is for.
	 * @param string $service  SERVICE_CASES or SERVICE_PERSONS.
	 *
	 * @return array The answer (ProviderAnswer).
	 *
	 * @spec openspec/specs/stuf-provider-receiver/spec.md#requirement-provider-requests-are-authenticated-against-the-source
	 */
	public function receive(string $rawXml, string $sourceId, string $service): array {
		return $this->process(request: new ProviderRequest(rawXml: $rawXml, sourceId: $sourceId, service: $service, origin: self::ORIGIN_ROUTE));
	}//end receive()

	/**
	 * Receive a provider request a sibling app handed over from its own URL.
	 *
	 * A query is answered as on integriq's route. A write is refused: decision
	 * 206 lets a write in on integriq's own route only.
	 *
	 * @param string $rawXml   The raw request body.
	 * @param string $sourceId The integriq StUF-ZKN source the request is for.
	 * @param string $service  SERVICE_CASES or SERVICE_PERSONS.
	 *
	 * @return array The answer (ProviderAnswer).
	 *
	 * @spec openspec/changes/archive/2026-11-28-stuf-provider-writes/specs/stuf-provider-receiver/spec.md#requirement-writes-arrive-on-integriqs-own-route-only
	 */
	public function receiveForwarded(string $rawXml, string $sourceId, string $service): array {
		return $this->process(request: new ProviderRequest(rawXml: $rawXml, sourceId: $sourceId, service: $service, origin: self::ORIGIN_FORWARDED));
	}//end receiveForwarded()

	/**
	 * Refuse an oversized or unreadable body, then answer the parsed request.
	 *
	 * @param ProviderRequest $request The request.
	 *
	 * @return array The answer (ProviderAnswer).
	 */
	private function process(ProviderRequest $request): array {
		if (strlen($request->rawXml) > StufZknRequestBody::MAX_BYTES) {
			return $this->fault(statusCode: 413, berichtcode: 'Fo02', code: 'StUF001', omschrijving: 'Bericht te groot', stuurgegevens: []);
		}

		$root = $this->parse(rawXml: $request->rawXml);
		if ($root === null) {
			return $this->fault(statusCode: 400, berichtcode: 'Fo02', code: 'StUF001', omschrijving: 'Ongeldig bericht', stuurgegevens: []);
		}

		return $this->processParsed(run: $this->openRun(request: $request, root: $root));
	}//end process()

	/**
	 * Read the message element, its berichttype, the fault code and the unauthenticated reply stuurgegevens.
	 *
	 * @param ProviderRequest  $request The request.
	 * @param SimpleXMLElement $root    Its parsed envelope.
	 *
	 * @return ProviderRequestRun The request in progress.
	 */
	private function openRun(ProviderRequest $request, SimpleXMLElement $root): ProviderRequestRun {
		$run = new ProviderRequestRun(request: $request, root: $root);
		$run->message = $this->reader->messageElement(root: $root);
		if ($run->message !== null) {
			$run->berichttype = $run->message->getName();
		}

		$run->faultCode = $this->faultCode(berichttype: $run->berichttype);
		$run->reply = $this->replyStuurgegevens(root: $root, source: []);

		return $run;

	}//end openRun()

	/**
	 * Authenticate, read, ask the owning app, render the answer and write the audit record.
	 *
	 * @param ProviderRequestRun $run The request in progress.
	 *
	 * @return array The answer (ProviderAnswer).
	 */
	private function processParsed(ProviderRequestRun $run): array {
		$refusal = ($this->authenticationRefusal(run: $run) ?? $this->unsupportedMessageRefusal(run: $run));
		if ($refusal !== null) {
			return $refusal;
		}

		$run->event = $this->providerEvent(run: $run);
		$unfit = ($this->unfitQuery(event: $run->event) ?? $this->unfitWrite(event: $run->event, origin: $run->request->origin));
		if ($unfit !== null) {
			return $this->unfitFault(run: $run, unfit: $unfit);
		}

		$this->askOwningApp(run: $run);
		$answer = $this->answer(event: $run->event, run: $run);
		$this->logAccepted(run: $run, statusCode: $answer['statusCode']);

		return $answer;

	}//end processParsed()

	/**
	 * Authenticate the request against its source; on success the reply carries the source.
	 *
	 * @param ProviderRequestRun $run The request in progress.
	 *
	 * @return array|null The 401 fault, or null when authenticated.
	 */
	private function authenticationRefusal(ProviderRequestRun $run): ?array {
		$run->source = $this->authenticatedSource(root: $run->root, sourceId: $run->request->sourceId);
		if ($run->source === null) {
			$this->logger->warning('StUF provider request refused for source {id}: not authenticated', ['id' => $run->request->sourceId]);
			return $this->fault(
				statusCode: 401,
				berichtcode: $run->faultCode,
				code: 'StUF063',
				omschrijving: 'Authenticatie mislukt',
				stuurgegevens: $run->reply
			);
		}

		$run->reply = $this->replyStuurgegevens(root: $run->root, source: $run->source);

		return null;

	}//end authenticationRefusal()

	/**
	 * Refuse a request without a message, or with a message the route does not take.
	 *
	 * @param ProviderRequestRun $run The authenticated request.
	 *
	 * @return array|null The 400 fault, or null when the route takes the message.
	 */
	private function unsupportedMessageRefusal(ProviderRequestRun $run): ?array {
		$service = $run->request->service;
		if ($run->message === null || in_array($run->berichttype, (self::MESSAGES[$service] ?? []), true) === false) {
			$this->logger->warning('StUF provider request {type} not taken on route {service}', ['type' => $run->berichttype, 'service' => $service]);
			return $this->fault(
				statusCode: 400,
				berichtcode: $run->faultCode,
				code: 'StUF001',
				omschrijving: 'Berichttype wordt niet ondersteund',
				stuurgegevens: $run->reply
			);
		}

		return null;

	}//end unsupportedMessageRefusal()

	/**
	 * The event that carries the question, restricted to the source's owning app.
	 *
	 * @param ProviderRequestRun $run The authenticated request with a supported message.
	 *
	 * @return StufProviderQueryEvent The event.
	 */
	private function providerEvent(ProviderRequestRun $run): StufProviderQueryEvent {
		$event = $this->reader->event(
			message: $run->message,
			sourceId: (string)$run->source['id'],
			referentienummer: (string)($run->reply['crossRefnummer'] ?? '')
		);
		$event->restrictToApp(appId: (string)($run->source['configuration']['owningApp'] ?? ''));

		return $event;

	}//end providerEvent()

	/**
	 * The fault for a question refused before the owning app is asked.
	 *
	 * @param ProviderRequestRun                     $run   The request.
	 * @param array{statusCode: int, reason: string} $unfit Why it is refused.
	 *
	 * @return array The fault (ProviderAnswer).
	 */
	private function unfitFault(ProviderRequestRun $run, array $unfit): array {
		$this->logger->warning('StUF provider {type} refused before it was asked: {reason}', ['type' => $run->berichttype, 'reason' => $unfit['reason']]);

		return $this->fault(
			statusCode: $unfit['statusCode'],
			berichtcode: $run->faultCode,
			code: 'StUF058',
			omschrijving: $unfit['reason'],
			stuurgegevens: $run->reply
		);

	}//end unfitFault()

	/**
	 * Dispatch the event to the owning app; a failing listener is logged and leaves it unanswered.
	 *
	 * @param ProviderRequestRun $run The request with its event.
	 *
	 * @return void
	 */
	private function askOwningApp(ProviderRequestRun $run): void {
		try {
			$this->dispatcher->dispatchTyped($run->event);
		} catch (Throwable $exception) {
			$this->logger->error('StUF provider listener failed for {type}: {error}', ['type' => $run->berichttype, 'error' => $exception->getMessage()]);
		}

	}//end askOwningApp()

	/**
	 * Write the audit record of an authenticated request.
	 *
	 * Which source, what kind of message, and how it ended. No criterion,
	 * burgerservicenummer or answer is logged. It is logged at warning level on
	 * purpose: Nextcloud drops info lines at its default log level (2), and an
	 * audit record must survive it. The fixed `[StUF audit]` prefix is what an
	 * operator filters on.
	 *
	 * @param ProviderRequestRun $run        The answered request.
	 * @param int                $statusCode The answer's HTTP status.
	 *
	 * @return void
	 */
	private function logAccepted(ProviderRequestRun $run, int $statusCode): void {
		$this->logger->warning(
			'[StUF audit] provider request accepted for source {id}: {type} {ref} via {origin}, answered by {app} with HTTP {status}',
			[
				'id' => (string)$run->source['id'],
				'type' => $run->berichttype,
				'ref' => $run->event->getReferentienummer(),
				'origin' => $run->request->origin,
				'app' => (string)$run->event->getAnsweredBy(),
				'status' => $statusCode,
			]
		);

	}//end logAccepted()

	/**
	 * Render the owning app's answer, its refusal, or the silence.
	 *
	 * @param StufProviderQueryEvent $event The answered (or not) event.
	 * @param ProviderRequestRun     $run   The request: its fault code (Fo03 for a kennisgeving, Fo02 for a vraag) and reply.
	 *
	 * @return array The answer (ProviderAnswer).
	 *
	 * @spec openspec/specs/stuf-provider-receiver/spec.md#requirement-an-unanswered-query-is-a-fault-never-an-empty-answer
	 * @spec openspec/changes/archive/2026-11-28-stuf-provider-writes/specs/stuf-provider-receiver/spec.md#requirement-a-refused-write-is-a-stuf-fault-with-a-refusing-status
	 */
	private function answer(StufProviderQueryEvent $event, ProviderRequestRun $run): array {
		if ($event->isAnswered() === false) {
			$this->logger->warning('StUF provider request {ref} was not answered by any app', ['ref' => $event->getReferentienummer()]);
			return $this->fault(
				statusCode: 500,
				berichtcode: $run->faultCode,
				code: 'StUF055',
				omschrijving: 'Het bericht is niet beantwoord',
				stuurgegevens: $run->reply
			);
		}

		if ($event->getRefusal() !== null) {
			return $this->refusalFault(event: $event, run: $run);
		}

		return $this->renderedAnswer(event: $event, reply: $run->reply);

	}//end answer()

	/**
	 * The fault for a question the owning app refused, with the status its refusal kind maps to.
	 *
	 * @param StufProviderQueryEvent $event The refused event.
	 * @param ProviderRequestRun     $run   The request.
	 *
	 * @return array The fault (ProviderAnswer).
	 */
	private function refusalFault(StufProviderQueryEvent $event, ProviderRequestRun $run): array {
		$refusal = (string)$event->getRefusal();
		$status = (self::REFUSAL_STATUS[$event->getRefusalKind()] ?? 400);
		$this->logger->warning(
			'StUF provider request {ref} refused by {app} ({kind}): {reason}',
			[
				'ref' => $event->getReferentienummer(),
				'app' => (string)$event->getAnsweredBy(),
				'kind' => $event->getRefusalKind(),
				'reason' => self::outwardReason(reason: $refusal),
			]
		);

		return $this->fault(
			statusCode: $status,
			berichtcode: $run->faultCode,
			code: 'StUF058',
			omschrijving: self::outwardReason(reason: $refusal),
			stuurgegevens: $run->reply
		);

	}//end refusalFault()

	/**
	 * Render an answered question: a zakLa01, an npsLa01, or the Bv03 that answers every kennisgeving.
	 *
	 * @param StufProviderQueryEvent $event The answered event.
	 * @param array                  $reply The reply stuurgegevens.
	 *
	 * @return array The answer (ProviderAnswer).
	 */
	private function renderedAnswer(StufProviderQueryEvent $event, array $reply): array {
		$payload = $event->getAnswer();
		if ($event instanceof StufCaseQueryEvent) {
			$cases = $this->cappedCases(event: $event, payload: $payload);
			return ['statusCode' => 200, 'body' => $this->xml->buildZakLa01(cases: $cases, stuurgegevens: $reply)];
		}

		if ($event instanceof StufPersonQueryEvent) {
			return ['statusCode' => 200, 'body' => $this->xml->buildNpsLa01(persons: (array)($payload['persons'] ?? []), stuurgegevens: $reply)];
		}

		// StUF-ZDS 1.2 answers every kennisgeving with a Bv03 (or a Fo03).
		return ['statusCode' => 200, 'body' => $this->xml->buildBv03(caseIdentification: '', stuurgegevens: $reply)];

	}//end renderedAnswer()

	/**
	 * The answered cases, capped at MAX_CASES with a warning when there are more.
	 *
	 * @param StufProviderQueryEvent $event   The answered case query.
	 * @param array                  $payload The answer.
	 *
	 * @return array The cases to render.
	 */
	private function cappedCases(StufProviderQueryEvent $event, array $payload): array {
		$cases = (array)($payload['cases'] ?? []);
		if (count($cases) > self::MAX_CASES) {
			$this->logger->warning(
				'StUF provider answer {ref} holds {count} cases, rendering the first {max}',
				['ref' => $event->getReferentienummer(), 'count' => count($cases), 'max' => self::MAX_CASES]
			);
			$cases = array_slice($cases, 0, self::MAX_CASES);
		}

		return $cases;

	}//end cappedCases()

	/**
	 * Why a query is not put to the owning app at all, or null when it is.
	 *
	 * A zakLv01 with no criterion would ask for every case, and an npsLv01 without a
	 * 9-digit burgerservicenummer for a person nobody named: the owning app is not
	 * asked, whatever it would have answered.
	 *
	 * @param StufProviderQueryEvent $event The event the message became.
	 *
	 * @return array{statusCode:int,reason:string}|null The refusal, its reason safe to return; null for anything but an unfit query.
	 *
	 * @spec openspec/specs/stuf-provider-receiver/spec.md#requirement-each-query-reaches-the-owning-app-as-a-typed-event
	 */
	private function unfitQuery(StufProviderQueryEvent $event): ?array {
		if ($event instanceof StufCaseQueryEvent) {
			$criteria = array_filter($event->getCriteria(), static fn(string $value): bool => trim($value) !== '');
			if ($criteria === []) {
				return ['statusCode' => 400, 'reason' => 'Een zaakvraag zonder selectiecriterium wordt niet beantwoord'];
			}
		}

		if ($event instanceof StufPersonQueryEvent && preg_match('/^\d{9}$/', $event->getBsn()) !== 1) {
			return ['statusCode' => 400, 'reason' => 'Een persoonsvraag vraagt om een burgerservicenummer van negen cijfers'];
		}

		return null;
	}//end unfitQuery()

	/**
	 * Why a write message is not put to the owning app at all, or null when it is.
	 *
	 * @param StufProviderQueryEvent $event  The event the message became.
	 * @param string                 $origin ORIGIN_ROUTE or ORIGIN_FORWARDED.
	 *
	 * @return array{statusCode:int,reason:string}|null The refusal, its reason safe to return; null for a query or a write this adapter carries out.
	 *
	 * @spec openspec/changes/archive/2026-11-28-stuf-provider-writes/specs/stuf-provider-receiver/spec.md#requirement-only-create-update-and-document-add-are-carried-out
	 * @spec openspec/changes/archive/2026-11-28-stuf-provider-writes/specs/stuf-provider-receiver/spec.md#requirement-writes-arrive-on-integriqs-own-route-only
	 */
	private function unfitWrite(StufProviderQueryEvent $event, string $origin): ?array {
		if (($event instanceof StufCaseMutationEvent) === false && ($event instanceof StufDocumentMutationEvent) === false) {
			return null;
		}

		if ($origin !== self::ORIGIN_ROUTE) {
			// Decision 206: a write comes in on integriq's own route, never through a sibling app's URL.
			return ['statusCode' => 403, 'reason' => 'Schrijven kan alleen op het StUF-adres van integriq'];
		}

		return $this->unfitOperation(operation: $event->getOperation());
	}//end unfitWrite()

	/**
	 * Why a write operation is refused before the owning app is asked, or null.
	 *
	 * @param array $operation The generic operation the write maps to.
	 *
	 * @return array{statusCode: int, reason: string}|null The refusal.
	 */
	private function unfitOperation(array $operation): ?array {
		if (($operation['action'] ?? StufProviderOperationMapper::ACTION_UNSUPPORTED) === StufProviderOperationMapper::ACTION_UNSUPPORTED) {
			return ['statusCode' => 400, 'reason' => 'Mutatiesoort wordt niet ondersteund'];
		}

		if (isset($operation['contentError']) === true) {
			return ['statusCode' => 400, 'reason' => 'De inhoud van het document is geen geldige base64'];
		}

		// A clear cannot reach the owning app yet; answering Bv03 would tell the
		// sender a value was cleared that the case still holds.
		if (($operation['clears'] ?? []) !== []) {
			return ['statusCode' => 400, 'reason' => 'Een veld leegmaken met een W-kennisgeving wordt niet ondersteund'];
		}

		return null;

	}//end unfitOperation()

	/**
	 * The source, when it accepts provider requests and the envelope's UsernameToken matches it.
	 *
	 * Unknown source, a source that did not opt in, a source without a token and
	 * a wrong password all answer null alike, so the route is not an oracle.
	 *
	 * @param SimpleXMLElement $root     The envelope.
	 * @param string           $sourceId The source id from the route.
	 *
	 * @return array|null The source, `id` set; null when refused.
	 *
	 * @spec openspec/specs/stuf-provider-receiver/spec.md#requirement-provider-requests-are-authenticated-against-the-source
	 */
	private function authenticatedSource(SimpleXMLElement $root, string $sourceId): ?array {
		$credentials = $this->sourceCredentials(sourceId: $sourceId);
		if ($credentials === null) {
			return null;
		}

		[$source, $token] = $credentials;
		if ($this->acceptsTokenRequests(source: $source, token: $token) === false) {
			return null;
		}

		$configuration = (array)($source['configuration'] ?? []);
		if ($this->wsse->verify(root: $root, token: $token, configuration: $configuration, sourceId: $sourceId) === false) {
			return null;
		}

		return $source;
	}//end authenticatedSource()

	/**
	 * The source and its decrypted UsernameToken.
	 *
	 * @param string $sourceId The source id.
	 *
	 * @return array{0: array, 1: array|null}|null The source and token, or null when either cannot be read.
	 */
	private function sourceCredentials(string $sourceId): ?array {
		try {
			$source = $this->log->source(sourceId: $sourceId);
			$token  = $this->credentials->usernameToken(sourceConfiguration: (array)($source['configuration'] ?? []));
		} catch (StufZknProviderException $exception) {
			return null;
		}

		return [$source, $token];

	}//end sourceCredentials()

	/**
	 * Whether the source takes provider requests and holds a complete UsernameToken.
	 *
	 * @param array      $source The source.
	 * @param array|null $token  Its UsernameToken.
	 *
	 * @return bool True when both hold.
	 */
	private function acceptsTokenRequests(array $source, ?array $token): bool {
		if (($source['configuration']['acceptsProviderRequests'] ?? false) !== true) {
			return false;
		}

		return ($token !== null && $token['username'] !== '' && $token['password'] !== '');

	}//end acceptsTokenRequests()

	/**
	 * The reply's stuurgegevens: this side is the zender, the request's zender the ontvanger.
	 *
	 * @param SimpleXMLElement $root   The envelope.
	 * @param array            $source The authenticated source, [] before authentication.
	 *
	 * @return array The stuurgegevens for StUFXMLBuilder.
	 */
	private function replyStuurgegevens(SimpleXMLElement $root, array $source): array {
		$zender = '//*[local-name()="stuurgegevens"]/*[local-name()="zender"]/*[local-name()="';
		$reply  = [
			'zenderOrganisatie' => (string)($source['configuration']['organisatie'] ?? ''),
			'ontvangerOrganisatie' => $this->reader->text(xml: $root, path: $zender . 'organisatie"]'),
			'ontvangerApplicatie' => $this->reader->text(xml: $root, path: $zender . 'applicatie"]'),
			'crossRefnummer' => $this->reader->text(xml: $root, path: '//*[local-name()="stuurgegevens"]/*[local-name()="referentienummer"]'),
		];
		$applicatie = (string)($source['configuration']['applicatie'] ?? '');
		if ($applicatie !== '') {
			$reply['zenderApplicatie'] = $applicatie;
		}

		return $reply;
	}//end replyStuurgegevens()

	/**
	 * A fault answer.
	 *
	 * @param int    $statusCode    The HTTP status.
	 * @param string $berichtcode   Fo02 or Fo03.
	 * @param string $code          The StUF fault code.
	 * @param string $omschrijving  The description, safe to return.
	 * @param array  $stuurgegevens The reply stuurgegevens.
	 *
	 * @return array The answer (ProviderAnswer).
	 */
	private function fault(int $statusCode, string $berichtcode, string $code, string $omschrijving, array $stuurgegevens): array {
		$plek = 'client';
		if ($statusCode >= 500) {
			$plek = 'server';
		}

		$body = $this->xml->buildFo02(code: $code, omschrijving: $omschrijving, stuurgegevens: $stuurgegevens, plek: $plek);
		if ($berichtcode === 'Fo03') {
			$body = $this->xml->buildFo03(code: $code, omschrijving: $omschrijving, stuurgegevens: $stuurgegevens);
		}

		return ['statusCode' => $statusCode, 'body' => $body];
	}//end fault()

	/**
	 * Fo03 answers a kennisgeving (Lk01, as StUF-ZDS 1.2 pairs it), Fo02 a vraag (Lv01) and anything unknown.
	 *
	 * @param string $berichttype The message's local name.
	 *
	 * @return string Fo02 or Fo03.
	 */
	private function faultCode(string $berichttype): string {
		if (str_ends_with($berichttype, 'Lk01') === true) {
			return 'Fo03';
		}

		return 'Fo02';
	}//end faultCode()

	/**
	 * Parse the envelope, or null when it is empty, carries a DOCTYPE, or is unreadable.
	 *
	 * @param string $rawXml The raw request body.
	 *
	 * @return SimpleXMLElement|null The root.
	 */
	private function parse(string $rawXml): ?SimpleXMLElement {
		if (trim($rawXml) === '' || stripos($rawXml, '<!DOCTYPE') !== false) {
			return null;
		}

		return $this->xmlParser->parse(xml: $rawXml);
	}//end parse()

	/**
	 * The owning app's refusal as it may leave for the external case system.
	 *
	 * The refuse() method asks for a short reason safe to return, but nothing enforces it:
	 * an app that passes an exception message would send internal errors, with
	 * their line breaks and ids, to the remote party. One line of valid UTF-8,
	 * at most OUTWARD_REASON_LENGTH columns wide (a wide character counts two),
	 * goes out, and the log carries the same line, so the log holds no more of
	 * the free text than the case system receives.
	 *
	 * @param string $reason The reason the owning app gave.
	 *
	 * @return string The reason for the fault's omschrijving.
	 */
	private static function outwardReason(string $reason): string {
		$line = trim((string)preg_replace('/[\x00-\x1F\x7F]+/u', ' ', mb_scrub($reason, 'UTF-8')));
		if ($line === '') {
			return 'Het bericht is geweigerd';
		}

		return mb_strimwidth($line, 0, self::OUTWARD_REASON_LENGTH, '…', 'UTF-8');
	}//end outwardReason()
}//end class
