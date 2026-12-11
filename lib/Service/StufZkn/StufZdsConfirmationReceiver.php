<?php

/**
 * Integriq StUF-ZDS Confirmation Receiver.
 *
 * Receives the asynchronous Bv01/Fo01 a case system sends after it processed a
 * ZDS kennisgeving (creeerZaak, updateZaak, actualiseerZaakstatus, vrijBericht), and concludes
 * the outbound stuf_message row it cross-references.
 *
 * Ported from dossiq's StufController::inbound() and StufEnvelopeInspector.
 * The caller authenticates with the WS-Security UsernameToken of the source
 * the outbound message went to; the source is found through the row the
 * crossRefnummer names, so an unknown crossRefnummer and a wrong password
 * answer alike and a referentienummer cannot be probed. A source without
 * WS-Security credentials accepts no confirmation (fail closed).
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
 * @spec openspec/specs/stuf-zds-case-client/spec.md#requirement-asynchronous-confirmations-conclude-the-message
 */

declare(strict_types=1);

namespace OCA\Integriq\Service\StufZkn;

use OCA\Integriq\Event\StufZdsCaseConcludedEvent;
use OCA\Integriq\Exception\StufZknProviderException;
use OCA\Integriq\Service\Stuf\StufXmlParser;
use OCP\EventDispatcher\IEventDispatcher;
use Psr\Log\LoggerInterface;
use SimpleXMLElement;
use Throwable;

/**
 * Concludes outbound ZDS messages from the case system's asynchronous confirmations.
 *
 * @psalm-type ConfirmationAnswer = array{statusCode:int,body:string}
 *
 * @spec openspec/specs/stuf-zds-case-client/spec.md#requirement-asynchronous-confirmations-conclude-the-message
 */
class StufZdsConfirmationReceiver implements StufZdsConfirmationReceiverInterface {

	/**
	 * The berichtcodes this receiver accepts.
	 *
	 * @var string[]
	 */
	public const CONFIRMATION_CODES = ['Bv01', 'Bv03', 'Fo01', 'Fo02', 'Fo03'];

	/**
	 * Body ceiling in bytes, the same as the controller's bounded read.
	 *
	 * @var integer
	 */
	private const MAX_BODY_BYTES = StufZknRequestBody::MAX_BYTES;

	/**
	 * Constructor.
	 *
	 * @param StufZdsMessageLog             $log         Audit rows and source reads.
	 * @param StufZdsCredentialResolver     $credentials Decrypts the source's UsernameToken.
	 * @param StufZknAcknowledgementBuilder $acks        Builds the Bv03/Fo03 answer.
	 * @param IEventDispatcher              $dispatcher  Announces the conclusion.
	 * @param LoggerInterface               $logger      The logger.
	 * @param StufWsseInboundVerifier       $wsse        Checks the UsernameToken, with a replay window.
	 * @param StufZdsResponseReader         $reader      Reads the confirmation.
	 * @param StufXmlParser                 $xmlParser   The hardened XML parser.
	 */
	public function __construct(
		private readonly StufZdsMessageLog $log,
		private readonly StufZdsCredentialResolver $credentials,
		private readonly StufZknAcknowledgementBuilder $acks,
		private readonly IEventDispatcher $dispatcher,
		private readonly LoggerInterface $logger,
		private readonly StufWsseInboundVerifier $wsse,
		private readonly StufZdsResponseReader $reader = new StufZdsResponseReader(),
		private readonly StufXmlParser $xmlParser = new StufXmlParser(),
	) {

	}//end __construct()

	/**
	 * Receive one confirmation envelope.
	 *
	 * 200 with a Bv03 when it was recorded (or had been already), 413 when the
	 * body is over 2 MiB, 400 when the body is not a confirmation, 422 when the
	 * crossRefnummer is unknown or the credentials do not match, 503 when the
	 * source's password cannot be read.
	 *
	 * @param string $rawXml The raw request body.
	 *
	 * @return array The answer (ConfirmationAnswer).
	 *
	 * @spec openspec/specs/stuf-zds-case-client/spec.md#requirement-asynchronous-confirmations-conclude-the-message
	 */
	public function receive(string $rawXml): array {
		$intake = $this->intake(rawXml: $rawXml);
		if ($intake['answer'] !== null) {
			return $intake['answer'];
		}

		$confirmation = new ZdsConfirmation(root: $intake['root'], code: $intake['code'], crossRef: $intake['crossRef'], rawXml: $rawXml);

		$row = $this->log->findOutbound(referentienummer: $confirmation->crossRef);
		if ($row === null) {
			$this->logger->warning('StUF-ZDS confirmation: no outbound message {ref}', ['ref' => $confirmation->crossRef]);
			return $this->refuse(statusCode: 422, reason: 'validation_failed', root: $confirmation->root, organisation: '');
		}

		return $this->answerFor(confirmation: $confirmation, row: $row);
	}//end receive()

	/**
	 * Authenticate a confirmation against its outbound message's source, conclude it, and answer.
	 *
	 * @param ZdsConfirmation $confirmation The confirmation.
	 * @param array           $row          The outbound row it concludes.
	 *
	 * @return array The answer (ConfirmationAnswer).
	 */
	private function answerFor(ZdsConfirmation $confirmation, array $row): array {
		try {
			$source = $this->log->source(sourceId: (string)($row['sourceId'] ?? ''));
			$token  = $this->credentials->usernameToken(sourceConfiguration: (array)($source['configuration'] ?? []));
		} catch (StufZknProviderException $exception) {
			$this->logger->error('StUF-ZDS confirmation: source credentials unreadable: {error}', ['error' => $exception->getMessage()]);
			return $this->refuse(statusCode: 503, reason: 'not_configured', root: $confirmation->root, organisation: '');
		}

		$organisation = (string)($source['configuration']['organisatie'] ?? '');
		if ($this->authenticated(root: $confirmation->root, token: $token, source: $source) === false) {
			$this->logger->warning('StUF-ZDS confirmation: credentials do not match source {id}', ['id' => ($source['id'] ?? '')]);
			return $this->refuse(statusCode: 422, reason: 'validation_failed', root: $confirmation->root, organisation: $organisation);
		}

		$this->conclude(confirmation: $confirmation, row: $row);

		return $this->bv03Answer(confirmation: $confirmation, organisation: $organisation);
	}//end answerFor()

	/**
	 * Conclude the outbound message with its first confirmation.
	 *
	 * The first confirmation concludes the message. A repeat is acknowledged
	 * and changes nothing; a later one with another code (a Fo03 after a
	 * Bv03, or the reverse) is logged, so the owning app never receives two
	 * contradicting conclusions for one message.
	 *
	 * @param ZdsConfirmation $confirmation The confirmation.
	 * @param array           $row          The outbound row.
	 *
	 * @return void
	 */
	private function conclude(ZdsConfirmation $confirmation, array $row): void {
		$recorded = (string)($row['confirmation'] ?? '');
		if ($recorded === '') {
			$this->record(row: $row, confirmation: $confirmation);
			return;
		}

		if ($recorded !== $confirmation->code) {
			$this->logger->warning(
				'StUF-ZDS confirmation {code} for {ref} ignored: the message was already concluded by {recorded}',
				['code' => $confirmation->code, 'ref' => $confirmation->crossRef, 'recorded' => $recorded]
			);
		}
	}//end conclude()

	/**
	 * The Bv03 that acknowledges an accepted confirmation.
	 *
	 * @param ZdsConfirmation $confirmation The confirmation.
	 * @param string          $organisation This side's organisatie.
	 *
	 * @return array The answer (ConfirmationAnswer).
	 */
	private function bv03Answer(ZdsConfirmation $confirmation, string $organisation): array {
		return [
			'statusCode' => 200,
			'body' => $this->acks->buildBv03(
				crossRefnummer: $this->text(xml: $confirmation->root, path: '//*[local-name()="stuurgegevens"]/*[local-name()="referentienummer"]'),
				zenderOrganisation: $organisation,
				ontvangerOrg: $this->senderOrganisation(root: $confirmation->root)
			),
		];
	}//end bv03Answer()

	/**
	 * Check the body and read the envelope's berichtcode and crossRefnummer.
	 *
	 * Before any parse or lookup: the route is public, so an oversized body is refused unread.
	 *
	 * @param string $rawXml The raw request body.
	 *
	 * @return array{answer:array|null,root:SimpleXMLElement|null,code:string,crossRef:string} The refusal
	 *         (ConfirmationAnswer) when the body cannot be a confirmation; otherwise null and the parts read.
	 */
	private function intake(string $rawXml): array {
		$none = ['answer' => null, 'root' => null, 'code' => '', 'crossRef' => ''];
		if (strlen($rawXml) > self::MAX_BODY_BYTES) {
			return ['answer' => $this->refuse(statusCode: 413, reason: 'body_too_large', root: null, organisation: '')] + $none;
		}

		$root = $this->parse(rawXml: $rawXml);
		if ($root === null) {
			return ['answer' => $this->refuse(statusCode: 400, reason: 'unrecognised_berichttype', root: null, organisation: '')] + $none;
		}

		$code     = $this->text(xml: $root, path: '//*[local-name()="stuurgegevens"]/*[local-name()="berichtcode"]');
		$crossRef = $this->text(xml: $root, path: '//*[local-name()="stuurgegevens"]/*[local-name()="crossRefnummer"]');
		if (in_array($code, self::CONFIRMATION_CODES, true) === false || $crossRef === '') {
			return ['answer' => $this->refuse(statusCode: 400, reason: 'unrecognised_berichttype', root: $root, organisation: '')] + $none;
		}

		return ['answer' => null, 'root' => $root, 'code' => $code, 'crossRef' => $crossRef];
	}//end intake()

	/**
	 * Whether the envelope's UsernameToken is the source's, and fresh.
	 *
	 * @param SimpleXMLElement                            $root   The envelope.
	 * @param array{username:string,password:string}|null $token  The source's token, null when it has none.
	 * @param array                                       $source The source row.
	 *
	 * @return bool True when the token is valid.
	 */
	private function authenticated(SimpleXMLElement $root, ?array $token, array $source): bool {
		if ($token === null) {
			return false;
		}

		return $this->wsse->verify(
			root: $root,
			token: $token,
			configuration: (array)($source['configuration'] ?? []),
			sourceId: (string)($source['id'] ?? '')
		);
	}//end authenticated()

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
	 * Store the confirmation on the row and announce the conclusion.
	 *
	 * @param array           $row          The outbound row.
	 * @param ZdsConfirmation $confirmation The confirmation.
	 *
	 * @return void
	 */
	private function record(array $row, ZdsConfirmation $confirmation): void {
		$fout = null;
		if (str_starts_with($confirmation->code, 'Fo') === true) {
			$fout = $this->reader->fault(xml: $confirmation->rawXml);
		}

		$caseId = null;
		if ($fout === null) {
			$caseId = $this->reader->confirmation(xml: $confirmation->rawXml)['caseIdentification'];
		}

		$row   = $this->log->confirm(row: $row, berichtcode: $confirmation->code, fout: $fout, caseIdentification: $caseId);
		$known = (string)($row['caseIdentification'] ?? '');
		if ($known === '') {
			$known = null;
		}

		$this->announce(
			row: $row,
			result: [
				'success' => ($fout === null),
				'retrying' => false,
				'referentienummer' => (string)($row['referentienummer'] ?? ''),
				'messageId' => (string)($row['id'] ?? ''),
				'caseIdentification' => $known,
				'fout' => $fout,
				'confirmation' => $confirmation->code,
			]
		);
	}//end record()

	/**
	 * Tell the owning app how its message concluded; a failing listener is logged.
	 *
	 * @param array $row    The confirmed outbound row.
	 * @param array $result The conclusion.
	 *
	 * @return void
	 */
	private function announce(array $row, array $result): void {
		try {
			$this->dispatcher->dispatchTyped(
				new StufZdsCaseConcludedEvent(
					sourceApp: (string)($row['sourceApp'] ?? ''),
					correlationId: (string)($row['correlationId'] ?? ''),
					operation: (string)($row['operation'] ?? ''),
					attempts: (int)($row['attempts'] ?? 0),
					result: $result
				)
			);
		} catch (Throwable $exception) {
			$this->logger->warning('StUF-ZDS conclusion listener failed: {error}', ['error' => $exception->getMessage()]);
		}
	}//end announce()

	/**
	 * A refusal: the HTTP status and a Fo03 that leaks nothing.
	 *
	 * @param int                   $statusCode   The HTTP status.
	 * @param string                $reason       A key into the acknowledgement builder's fault catalogue.
	 * @param SimpleXMLElement|null $root         The envelope, when it parsed.
	 * @param string                $organisation This side's organisatie, when known.
	 *
	 * @return array The answer (ConfirmationAnswer).
	 */
	private function refuse(int $statusCode, string $reason, ?SimpleXMLElement $root, string $organisation): array {
		$crossRef = '';
		$sender   = '';
		if ($root !== null) {
			$crossRef = $this->text(xml: $root, path: '//*[local-name()="stuurgegevens"]/*[local-name()="referentienummer"]');
			$sender   = $this->senderOrganisation(root: $root);
		}

		return [
			'statusCode' => $statusCode,
			'body' => $this->acks->buildFo03(reason: $reason, crossRefnummer: $crossRef, zenderOrganisation: $organisation, ontvangerOrg: $sender),
		];
	}//end refuse()

	/**
	 * The organisatie of the envelope's zender.
	 *
	 * @param SimpleXMLElement $root The envelope.
	 *
	 * @return string The organisatie, '' when absent.
	 */
	private function senderOrganisation(SimpleXMLElement $root): string {
		return $this->text(xml: $root, path: '//*[local-name()="stuurgegevens"]/*[local-name()="zender"]/*[local-name()="organisatie"]');
	}//end senderOrganisation()

	/**
	 * The trimmed text of the first node an xpath finds.
	 *
	 * @param SimpleXMLElement $xml  The root.
	 * @param string           $path The xpath.
	 *
	 * @return string The text, '' when none.
	 */
	private function text(SimpleXMLElement $xml, string $path): string {
		$found = $xml->xpath($path);
		if (is_array($found) === false || $found === []) {
			return '';
		}

		return trim((string)$found[0]);
	}//end text()
}//end class
