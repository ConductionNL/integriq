<?php

/**
 * Unit tests for StufZdsCaseClient.
 *
 * Real builder, reader, breaker, credential resolver, transport (Guzzle mock
 * handler) and message log; only OpenRegister, the job list and the event
 * dispatcher are doubles. Every row the log writes is validated against the
 * real `stuf_message` schema in integriq_register.json.
 *
 * Ported from dossiq's StufAdapterServiceReferentienummerTest, extended with the
 * StufOutboundTransport classification it delegated to.
 *
 * @category Test
 * @package  OCA\Integriq\Tests\Unit\Service\StufZkn
 *
 * @author    Conduction Development Team <info@conduction.nl>
 * @copyright 2026 Conduction B.V.
 * @license   EUPL-1.2 https://joinup.ec.europa.eu/collection/eupl/eupl-text-eupl-12
 *
 * SPDX-FileCopyrightText: 2026 Conduction B.V. <info@conduction.nl>
 * SPDX-License-Identifier: EUPL-1.2
 *
 * @link https://www.Integriq.nl
 */

declare(strict_types=1);

namespace OCA\Integriq\Tests\Unit\Service\StufZkn;

use GuzzleHttp\Client;
use GuzzleHttp\Exception\ConnectException;
use GuzzleHttp\Handler\MockHandler;
use GuzzleHttp\HandlerStack;
use GuzzleHttp\Middleware;
use GuzzleHttp\Psr7\Request;
use GuzzleHttp\Psr7\Response;
use OCA\Integriq\BackgroundJob\MessageRetryJobScheduler;
use OCA\Integriq\BackgroundJob\StufZdsRetryJob;
use OCA\Integriq\Event\StufZdsCaseConcludedEvent;
use OCA\Integriq\Exception\StufZknProviderException;
use OCA\Integriq\Exception\StufZknTranslationException;
use OCA\Integriq\Service\Mtls\MtlsConfigResolver;
use OCA\Integriq\Service\Mtls\MtlsTransportOptionsBuilder;
use OCA\Integriq\Service\Mtls\MtlsTransportService;
use OCA\Integriq\Service\StufZkn\StufZdsCaseClient;
use OCA\Integriq\Service\StufZkn\StufZdsCircuitBreaker;
use OCA\Integriq\Service\StufZkn\StufZdsCredentialResolver;
use OCA\Integriq\Service\StufZkn\StufZdsMessageBuilder;
use OCA\Integriq\Service\StufZkn\StufZdsMessageLog;
use OCA\Integriq\Service\StufZkn\StufZdsOutbound;
use OCA\Integriq\Service\StufZkn\StufZdsResponseReader;
use OCA\Integriq\Service\StufZkn\StufZknClient;
use OCA\Integriq\Tests\Helpers\ObjectServiceMockBuilder;
use OCA\OpenRegister\Service\ObjectService as ORObjectService;
use OCP\BackgroundJob\IJobList;
use OCP\EventDispatcher\IEventDispatcher;
use OCP\IAppConfig;
use OCP\IL10N;
use OCP\Security\ICrypto;
use Opis\JsonSchema\Errors\ErrorFormatter;
use Opis\JsonSchema\Validator;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\Attributes\UsesClass;
use PHPUnit\Framework\TestCase;
use Psr\Log\LoggerInterface;
use OCA\OpenRegister\Kernel\Contracts\Value\ObjectFindOptions;
use OCA\OpenRegister\Kernel\Contracts\Value\ObjectSaveOptions;

#[CoversClass(\OCA\Integriq\Service\StufZkn\StufZdsCaseClient::class)]
#[CoversClass(\OCA\Integriq\Service\StufZkn\StufZdsMessageLog::class)]
#[CoversClass(\OCA\Integriq\Service\StufZkn\StufZdsOutbound::class)]
#[CoversClass(\OCA\Integriq\Service\StufZkn\StufZdsCredentialResolver::class)]
#[CoversClass(\OCA\Integriq\Service\StufZkn\StufZknClient::class)]
#[CoversClass(\OCA\Integriq\Service\StufZkn\ZdsAttempt::class)]
#[CoversClass(\OCA\Integriq\Service\StufZkn\ZdsConclusion::class)]
#[CoversClass(\OCA\Integriq\Service\StufZkn\ZdsRequest::class)]
#[UsesClass(\OCA\Integriq\Service\StufZkn\StufZdsMessageBuilder::class)]
#[UsesClass(\OCA\Integriq\Service\StufZkn\StufZdsResponseReader::class)]
#[UsesClass(\OCA\Integriq\Service\StufZkn\StufZdsCircuitBreaker::class)]
#[UsesClass(\OCA\Integriq\Event\StufZdsCaseConcludedEvent::class)]
class StufZdsCaseClientTest extends TestCase {

	/**
	 * The stuf_message rows, by uuid.
	 *
	 * @var array<string,array>
	 */
	private array $rows = [];

	/**
	 * The source objects, by id.
	 *
	 * @var array<string,array>
	 */
	private array $sources = [];

	/**
	 * Sent requests.
	 *
	 * @var array
	 */
	private array $history = [];

	/**
	 * Scheduled retries: [class, runAfter, argument].
	 *
	 * @var array
	 */
	private array $scheduled = [];

	/**
	 * Dispatched events.
	 *
	 * @var object[]
	 */
	private array $events = [];

	/**
	 * App config values for the breaker.
	 *
	 * @var array<string,int>
	 */
	private array $config = [];

	/**
	 * The row status whose save after an attempt throws, or null when every save succeeds.
	 *
	 * @var string|null
	 */
	private ?string $failSaveOfStatus = null;

	/**
	 * Whether scheduling the retry job throws.
	 *
	 * @var bool
	 */
	private bool $failSchedule = false;

	/**
	 * Whether the circuit breaker's app-config writes throw.
	 *
	 * @var bool
	 */
	private bool $failBreaker = false;

	/**
	 * Whether the conclusion listener throws.
	 *
	 * @var bool
	 */
	private bool $failListener = false;

	/**
	 * The warnings the logger received.
	 *
	 * @var array<int,array{0:string,1:array}>
	 */
	private array $warnings = [];

	/**
	 * The outbound side of the last built client (it owns retry()).
	 *
	 * @var StufZdsOutbound
	 */
	private StufZdsOutbound $outbound;

	/**
	 * Set up the source and the doubles.
	 *
	 * @return void
	 */
	protected function setUp(): void {
		parent::setUp();
		$this->rows      = [];
		$this->history   = [];
		$this->scheduled = [];
		$this->events    = [];
		$this->config    = [];
		$this->failSaveOfStatus = null;
		$this->failSchedule     = false;
		$this->failBreaker      = false;
		$this->failListener     = false;
		$this->warnings         = [];
		$this->sources   = [
			'zsh' => [
				'type' => 'stuf-zkn',
				'configuration' => [
					'provider' => 'rest',
					'baseUrl' => 'https://zsh.example.nl/stuf',
					'ontvangAsynchroonUrl' => 'https://zsh.example.nl/OntvangAsynchroon',
					'vrijeBerichtenUrl' => 'https://zsh.example.nl/VrijeBerichten',
					'beantwoordVraagUrl' => 'https://zsh.example.nl/BeantwoordVraag',
					'organisatie' => '0363',
					'applicatie' => 'dossiq',
					'ontvangerOrganisatie' => '0363',
					'ontvangerApplicatie' => 'ZSH',
					'authentication' => ['mode' => 'wsse', 'wsse' => ['username' => 'zds', 'encryptedPassword' => 'cipher']],
					'freeMessageTemplates' => [['name' => 'meldBesluit', 'verplichteVelden' => ['besluit']]],
				],
			],
		];
	}//end setUp()

	/**
	 * Build the client over a queue of answers.
	 *
	 * @param array $answers Guzzle responses or exceptions.
	 *
	 * @return StufZdsCaseClient The client.
	 */
	private function client(array $answers): StufZdsCaseClient {
		$stack = HandlerStack::create(new MockHandler($answers));
		$stack->push(Middleware::history($this->history));

		$crypto = $this->createMock(ICrypto::class);
		$crypto->method('decrypt')->willReturn('plain-password');
		$l10n = $this->createMock(IL10N::class);
		$l10n->method('t')->willReturnArgument(0);
		$logger = $this->createMock(LoggerInterface::class);
		$logger->method('warning')->willReturnCallback(
			function (string $message, array $context=[]): void {
				$this->warnings[] = [$message, $context];
			}
		);

		$objects = $this->getMockBuilder(ORObjectService::class)->disableOriginalConstructor()->getMock();
		$objects->method('find')->willReturnCallback(
			function ($id, ?ObjectFindOptions $options = null) {
				$register = $options?->register;
				$schema = $options?->schema;
				$this->assertSame('integriq', $register);
				if ($schema === 'source') {
					return isset($this->sources[$id]) === true ? ObjectServiceMockBuilder::objectEntity($this, $this->sources[$id], $id) : null;
				}

				return isset($this->rows[$id]) === true ? ObjectServiceMockBuilder::objectEntity($this, $this->rows[$id], $id) : null;
			}
		);
		$objects->method('saveObject')->willReturnCallback(
			function ($object, ObjectSaveOptions $options = new ObjectSaveOptions(), bool $_rbac = true) {
				$register = $options->target->register;
				$schema = $options->target->schema;
				$uuid = $options->uuid;
				$this->assertSame('stuf_message', $schema);
				$this->assertFalse($_rbac);
				$this->assertSame([], self::schemaErrors($object), 'The row is one the stuf_message schema accepts');
				// Only a save after an attempt: open() writes `retrying` with no attempt yet.
				if ($this->failSaveOfStatus !== null && ($object['status'] ?? '') === $this->failSaveOfStatus && (int)($object['attempts'] ?? 0) > 0) {
					throw new \RuntimeException('OpenRegister is down');
				}

				$uuid = $uuid ?? ('msg-' . (count($this->rows) + 1));
				$this->rows[$uuid] = $object;
				return ObjectServiceMockBuilder::objectEntity($this, $object, $uuid);
			}
		);

		$appConfig = $this->createMock(IAppConfig::class);
		$appConfig->method('getValueInt')->willReturnCallback(fn (string $app, string $key, int $default=0): int => ($this->config[$key] ?? $default));
		$appConfig->method('setValueInt')->willReturnCallback(
			function (string $app, string $key, int $value): bool {
				if ($this->failBreaker === true) {
					throw new \RuntimeException('App config is unavailable');
				}

				$this->config[$key] = $value;
				return true;
			}
		);

		$jobs = $this->createMock(IJobList::class);
		$jobs->method('scheduleAfter')->willReturnCallback(
			function (string $job, int $runAfter, $argument): void {
				if ($this->failSchedule === true) {
					throw new \RuntimeException('The job list is unavailable');
				}

				$this->scheduled[] = [$job, $runAfter, $argument];
			}
		);
		$dispatcher = $this->createMock(IEventDispatcher::class);
		$dispatcher->method('dispatchTyped')->willReturnCallback(
			function (object $event): void {
				if ($this->failListener === true) {
					throw new \RuntimeException('Listener exploded');
				}

				$this->events[] = $event;
			}
		);

		$breaker        = new StufZdsCircuitBreaker($appConfig, $logger);
		$log            = new StufZdsMessageLog($objects);
		$this->outbound = new StufZdsOutbound(
			new StufZknClient(new Client(['handler' => $stack]), $crypto, $l10n, $logger, new MtlsConfigResolver($crypto), new MtlsTransportService(new MtlsTransportOptionsBuilder(), $logger, new \OCA\Integriq\Tests\Support\AllowAllEgressGuard())),
			new StufZdsResponseReader(),
			$breaker,
			$log,
			new MessageRetryJobScheduler($jobs),
			$dispatcher,
			$logger,
			new StufZdsMessageBuilder(),
			new StufZdsCredentialResolver($crypto)
		);

		return new StufZdsCaseClient(new StufZdsMessageBuilder(), $this->outbound, new StufZdsResponseReader(), $breaker, new StufZdsCredentialResolver($crypto), $log);
	}//end client()

	/**
	 * Validate a row against the real stuf_message schema.
	 *
	 * @param array $row The row.
	 *
	 * @return array Formatted errors, empty when valid.
	 */
	private static function schemaErrors(array $row): array {
		$descriptor = json_decode((string)file_get_contents(dirname(__DIR__, 4) . '/lib/Settings/integriq_register.json'), true, flags: JSON_THROW_ON_ERROR);
		$schema     = $descriptor['components']['schemas']['stuf_message'];
		$result     = (new Validator())->validate(json_decode(json_encode($row, JSON_THROW_ON_ERROR)), json_encode($schema, JSON_THROW_ON_ERROR));
		if ($result->isValid() === true) {
			return [];
		}

		return (new ErrorFormatter())->format($result->error());
	}//end schemaErrors()

	/**
	 * A Bv03 answer.
	 *
	 * @param string $identificatie An identificatie to include, or ''.
	 *
	 * @return Response The answer.
	 */
	private static function bevestiging(string $identificatie=''): Response {
		$object = '';
		if ($identificatie !== '') {
			$object = '<zkn:zaak><zkn:identificatie>' . $identificatie . '</zkn:identificatie></zkn:zaak>';
		}

		return new Response(200, [], '<soapenv:Envelope xmlns:soapenv="http://schemas.xmlsoap.org/soap/envelope/" xmlns:stuf="http://www.egem.nl/StUF/StUF0301" xmlns:zkn="http://www.egem.nl/StUF/sector/zkn/0310"><soapenv:Body><stuf:Bv03Bericht><stuf:stuurgegevens><stuf:crossRefnummer>X</stuf:crossRefnummer></stuf:stuurgegevens>' . $object . '</stuf:Bv03Bericht></soapenv:Body></soapenv:Envelope>');
	}//end bevestiging()

	/**
	 * A Fo03 answer with a code.
	 *
	 * @param int    $status The HTTP status.
	 * @param string $code   The StUF code.
	 *
	 * @return Response The answer.
	 */
	private static function fout(int $status, string $code): Response {
		return new Response($status, [], '<soapenv:Envelope xmlns:soapenv="http://schemas.xmlsoap.org/soap/envelope/" xmlns:stuf="http://www.egem.nl/StUF/StUF0301"><soapenv:Body><stuf:Fo03Bericht><stuf:body><stuf:code>' . $code . '</stuf:code><stuf:omschrijving>Fout</stuf:omschrijving></stuf:body></stuf:Fo03Bericht></soapenv:Body></soapenv:Envelope>');
	}//end fout()

	/**
	 * A confirmed creeerZaak: sent row, envelope erased, referentienummer reported and in the envelope, conclusion announced.
	 *
	 * @return void
	 *
	 * @spec openspec/specs/stuf-zds-case-client/spec.md#scenario-a-concluded-row-keeps-no-envelope
	 */
	public function testConfirmedCreeerZaakIsSentAndConcluded(): void {
		$result = $this->client([self::bevestiging('0363-Z-1')])->creeerZaak('zsh', ['omschrijving' => 'Melding'], 'Melding openbare ruimte', ['sourceApp' => 'dossiq', 'correlationId' => 'case-1']);

		$this->assertTrue($result['success']);
		$this->assertFalse($result['retrying']);
		$this->assertSame('0363-Z-1', $result['caseIdentification']);
		$this->assertMatchesRegularExpression('/^[0-9A-Z]{26}$/', $result['referentienummer']);

		$request = $this->history[0]['request'];
		$this->assertSame('https://zsh.example.nl/OntvangAsynchroon', (string)$request->getUri());
		$this->assertSame('"http://www.egem.nl/StUF/sector/zkn/0310/creeerZaak_Lk01"', $request->getHeaderLine('SOAPAction'));
		$this->assertFalse($request->hasHeader('Authorization'), 'wsse mode sends no bearer header');
		$body = (string)$request->getBody();
		$this->assertStringContainsString('<stuf:referentienummer>' . $result['referentienummer'] . '</stuf:referentienummer>', $body);
		$this->assertStringContainsString('<wsse:Password>plain-password</wsse:Password>', $body);

		$row = $this->rows[$result['messageId']];
		$this->assertSame('sent', $row['status']);
		$this->assertSame('zakLk01', $row['berichttype']);
		$this->assertSame('creeerZaak', $row['operation']);
		$this->assertSame('0363-Z-1', $row['caseIdentification']);
		$this->assertArrayNotHasKey('envelope', $row, 'A concluded row keeps no envelope');

		$this->assertCount(1, $this->events);
		$this->assertInstanceOf(StufZdsCaseConcludedEvent::class, $this->events[0]);
		$this->assertSame('case-1', $this->events[0]->getCorrelationId());
		$this->assertTrue($this->events[0]->getResult()['success']);
	}//end testConfirmedCreeerZaakIsSentAndConcluded()

	/**
	 * A conclusion listener that throws is logged; the caller still gets the confirmed result.
	 *
	 * @return void
	 */
	public function testAFailingConclusionListenerIsLoggedAndTheResultStillReturned(): void {
		$this->failListener = true;

		$result = $this->client([self::bevestiging('0363-Z-1')])->creeerZaak('zsh', ['omschrijving' => 'Melding'], 'Melding openbare ruimte', ['sourceApp' => 'dossiq', 'correlationId' => 'case-1']);

		$this->assertTrue($result['success']);
		$this->assertSame('0363-Z-1', $result['caseIdentification']);
		$this->assertSame('sent', $this->rows[$result['messageId']]['status'], 'The row is concluded before the listener runs');
		$this->assertSame([], $this->events);
		$this->assertContains(
			['StUF-ZDS conclusion listener failed: {error}', ['error' => 'Listener exploded']],
			$this->warnings
		);
	}//end testAFailingConclusionListenerIsLoggedAndTheResultStillReturned()

	/**
	 * A 503 is retried: row retrying with the envelope, a retry scheduled after 5 s, nothing announced yet.
	 *
	 * @return void
	 */
	public function testTransientFailureSchedulesARetryAndKeepsTheEnvelope(): void {
		$before = time();
		$result = $this->client([new Response(503, [], '')])->updateZaak('zsh', 'Z-1', ['einddatum' => '20261231'], ['sourceApp' => 'dossiq'], ['einddatum' => '']);

		$this->assertFalse($result['success']);
		$this->assertTrue($result['retrying']);
		$row = $this->rows[$result['messageId']];
		$this->assertSame('retrying', $row['status']);
		$this->assertSame(1, $row['attempts']);
		$this->assertStringContainsString('<zkn:einddatum>20261231</zkn:einddatum>', $row['envelope']);
		$this->assertSame(StufZdsRetryJob::class, $this->scheduled[0][0]);
		$this->assertGreaterThanOrEqual($before + 5, $this->scheduled[0][1]);
		$this->assertSame(['messageId' => $result['messageId']], $this->scheduled[0][2]);
		$this->assertSame([], $this->events);
	}//end testTransientFailureSchedulesARetryAndKeepsTheEnvelope()

	/**
	 * The retry resends the same envelope; its success concludes the row and announces it.
	 *
	 * @return void
	 */
	public function testRetryResendsTheSameEnvelopeAndConcludes(): void {
		$client = $this->client([new ConnectException('Connection timed out', new Request('POST', 'https://zsh.example.nl')), self::bevestiging()]);
		$first  = $client->vrijBericht('zsh', 'meldBesluit', ['besluit' => 'toegekend'], ['sourceApp' => 'dossiq', 'correlationId' => 'c-9']);
		$this->assertTrue($first['retrying']);
		$this->assertSame('TIMEOUT', $first['fout']['code']);

		$this->outbound->retry($first['messageId']);

		$this->assertSame((string)$this->history[0]['request']->getBody(), (string)$this->history[1]['request']->getBody());
		$this->assertSame('"http://www.egem.nl/StUF/sector/zkn/0310/meldBesluit_Du01"', $this->history[1]['request']->getHeaderLine('SOAPAction'));
		$row = $this->rows[$first['messageId']];
		$this->assertSame('sent', $row['status']);
		$this->assertSame(2, $row['attempts']);
		$this->assertArrayNotHasKey('envelope', $row);
		$this->assertSame('c-9', $this->events[0]->getCorrelationId());
		$this->assertSame(2, $this->events[0]->getAttempts());
	}//end testRetryResendsTheSameEnvelopeAndConcludes()

	/**
	 * The envelope kept on the row for a retry holds no credentials, yet every transmission carries the token (iq-f1).
	 *
	 * @return void
	 *
	 * @spec openspec/specs/stuf-zds-case-client/spec.md#requirement-credentials-stay-encrypted
	 */
	public function testThePersistedEnvelopeHoldsNoCredentialsButEveryAttemptSendsThem(): void {
		$client = $this->client([new Response(503, [], ''), self::bevestiging()]);
		$first  = $client->creeerZaak('zsh', ['omschrijving' => 'Melding', 'betrokkenen' => [['bsn' => '999993653']]], 'Melding openbare ruimte');
		$this->assertTrue($first['retrying']);

		$row = $this->rows[$first['messageId']];
		$this->assertStringContainsString('999993653', $row['envelope'], 'The envelope is kept for the retry');
		$this->assertStringNotContainsString('plain-password', $row['envelope']);
		$this->assertStringNotContainsString('UsernameToken', $row['envelope']);
		$this->assertStringNotContainsString('wsse:Password', $row['envelope']);
		$this->assertArrayHasKey('expires', $row, 'A row that keeps an envelope expires, so an abandoned retry is swept');

		$sent = (string)$this->history[0]['request']->getBody();
		$this->assertStringContainsString('<wsse:Username>zds</wsse:Username>', $sent);
		$this->assertStringContainsString('<wsse:Password>plain-password</wsse:Password>', $sent);
		$this->assertLessThan(strpos($sent, '<soapenv:Body>'), strpos($sent, '<wsse:UsernameToken>'), 'The token is in the header');

		// The retry resends the stored envelope and adds the token again.
		$this->outbound->retry($first['messageId']);
		$this->assertCount(2, $this->history);
		$this->assertSame($sent, (string)$this->history[1]['request']->getBody(), 'The retry carries the same token');

		$concluded = $this->rows[$first['messageId']];
		$this->assertSame('sent', $concluded['status']);
		$this->assertArrayNotHasKey('envelope', $concluded);
		$this->assertArrayNotHasKey('expires', $concluded, 'A concluded row is an audit record, not swept');
	}//end testThePersistedEnvelopeHoldsNoCredentialsButEveryAttemptSendsThem()

	/**
	 * A permanent StUF fout fails at once: no retry, conclusion announced.
	 *
	 * @return void
	 */
	public function testPermanentFoutFailsAtOnce(): void {
		$result = $this->client([self::fout(500, 'StUF055')])->creeerZaak('zsh', [], 'Melding');
		$this->assertFalse($result['success']);
		$this->assertFalse($result['retrying']);
		$this->assertSame('StUF055', $result['fout']['code']);
		$this->assertSame('failed', $this->rows[$result['messageId']]['status']);
		$this->assertSame('StUF055', $this->rows[$result['messageId']]['faultCode']);
		$this->assertSame([], $this->scheduled, 'A 5xx carrying a permanent fout is not retried');
		$this->assertFalse($this->events[0]->getResult()['success']);
	}//end testPermanentFoutFailsAtOnce()

	/**
	 * After the fourth retry the message fails for good.
	 *
	 * @return void
	 *
	 * @spec openspec/specs/stuf-zds-case-client/spec.md#scenario-retries-stop-after-the-schedule
	 */
	public function testRetriesStopAfterTheSchedule(): void {
		$client = $this->client(array_fill(0, 5, new Response(502, [], '')));
		$first  = $client->creeerZaak('zsh', [], 'Melding');
		for ($i = 0; $i < 3; $i++) {
			$this->outbound->retry($first['messageId']);
		}

		// Four failures opened the circuit: the next retry is not an attempt, it waits out the cooldown.
		$this->outbound->retry($first['messageId']);
		$this->assertCount(4, $this->history);
		$this->assertSame('retrying', $this->rows[$first['messageId']]['status']);

		foreach (array_keys($this->config) as $key) {
			if (str_starts_with($key, 'stuf.zds.o.') === true) {
				$this->config[$key] = (time() - StufZdsCircuitBreaker::COOLDOWN_SECONDS);
			}
		}

		$this->outbound->retry($first['messageId']);

		$this->assertCount(5, $this->history);
		foreach ([5, 30, 120, 600, StufZdsCircuitBreaker::COOLDOWN_SECONDS] as $index => $delay) {
			$this->assertEqualsWithDelta(time() + $delay, $this->scheduled[$index][1], 2);
		}

		$this->assertCount(5, $this->scheduled, 'No retry after the fifth attempt');
		$this->assertSame('failed', $this->rows[$first['messageId']]['status']);
		$this->assertSame(5, $this->rows[$first['messageId']]['attempts']);
		$this->assertCount(1, $this->events);
	}//end testRetriesStopAfterTheSchedule()

	/**
	 * Four failures open the circuit; the next request sends nothing.
	 *
	 * @return void
	 */
	public function testAnOpenCircuitSendsNothing(): void {
		$client = $this->client(array_fill(0, 4, self::fout(400, 'StUF055')));
		for ($i = 0; $i < 4; $i++) {
			$client->creeerZaak('zsh', [], 'Melding');
		}

		$result = $client->creeerZaak('zsh', [], 'Melding');
		$this->assertSame('CIRCUIT_OPEN', $result['fout']['code']);
		$this->assertCount(4, $this->history);
	}//end testAnOpenCircuitSendsNothing()

	/**
	 * With caseIdentificationStrategy vooraf, the identificatie is asked first and used in the Lk01.
	 *
	 * @return void
	 *
	 * @spec openspec/specs/stuf-zds-case-client/spec.md#scenario-vooraf-allocates-the-identificatie-first
	 */
	public function testVoorafAllocatesTheIdentificatieFirst(): void {
		$this->sources['zsh']['configuration']['caseIdentificationStrategy'] = 'vooraf';
		$du02   = new Response(200, [], '<soapenv:Envelope xmlns:soapenv="http://schemas.xmlsoap.org/soap/envelope/" xmlns:zkn="http://www.egem.nl/StUF/sector/zkn/0310"><soapenv:Body><zkn:genereerZaakIdentificatie_Du02><zkn:zaak><zkn:identificatie>PRE-1</zkn:identificatie></zkn:zaak></zkn:genereerZaakIdentificatie_Du02></soapenv:Body></soapenv:Envelope>');
		$result = $this->client([$du02, self::bevestiging()])->creeerZaak('zsh', [], 'Melding');

		$this->assertSame('https://zsh.example.nl/VrijeBerichten', (string)$this->history[0]['request']->getUri());
		$this->assertStringContainsString('<zkn:identificatie>PRE-1</zkn:identificatie>', (string)$this->history[1]['request']->getBody());
		$this->assertSame('PRE-1', $result['caseIdentification']);
	}//end testVoorafAllocatesTheIdentificatieFirst()

	/**
	 * geefZaakdetails reads the zaak from the La01 and concludes its row at once.
	 *
	 * @return void
	 */
	public function testGeefZaakdetailsReturnsTheZaak(): void {
		$la01   = new Response(200, [], '<soapenv:Envelope xmlns:soapenv="http://schemas.xmlsoap.org/soap/envelope/" xmlns:zkn="http://www.egem.nl/StUF/sector/zkn/0310"><soapenv:Body><zkn:zakLa01><zkn:antwoord><zkn:object><zkn:identificatie>Z-5</zkn:identificatie><zkn:omschrijving>Klacht</zkn:omschrijving></zkn:object></zkn:antwoord></zkn:zakLa01></soapenv:Body></soapenv:Envelope>');
		$result = $this->client([$la01])->geefZaakdetails('zsh', 'Z-5', ['omschrijving']);

		$this->assertTrue($result['success']);
		$this->assertSame('Klacht', $result['case']['omschrijving']);
		$this->assertSame('https://zsh.example.nl/BeantwoordVraag', (string)$this->history[0]['request']->getUri());
		$this->assertSame('sent', $this->rows[$result['messageId']]['status']);
		$this->assertArrayNotHasKey('envelope', $this->rows[$result['messageId']]);
		$this->assertSame([], $this->events, 'A question is answered in the request; nothing to announce');
	}//end testGeefZaakdetailsReturnsTheZaak()

	/**
	 * Without old values, updateZaak asks geefZaakdetails first and puts the answer in the old object.
	 *
	 * @return void
	 *
	 * @spec openspec/specs/stuf-zds-case-client/spec.md#requirement-case-operations
	 *
	 * @spec openspec/specs/stuf-zds-case-client/spec.md#scenario-the-old-values-are-asked-first
	 */
	public function testUpdateZaakAsksTheOldValuesFirst(): void {
		$la01   = new Response(200, [], '<soapenv:Envelope xmlns:soapenv="http://schemas.xmlsoap.org/soap/envelope/" xmlns:zkn="http://www.egem.nl/StUF/sector/zkn/0310"><soapenv:Body><zkn:zakLa01><zkn:antwoord><zkn:object><zkn:identificatie>Z-1</zkn:identificatie><zkn:omschrijving>Klacht</zkn:omschrijving><zkn:resultaat><zkn:toelichting>Open</zkn:toelichting></zkn:resultaat></zkn:object></zkn:antwoord></zkn:zakLa01></soapenv:Body></soapenv:Envelope>');
		$result = $this->client([$la01, self::bevestiging()])->updateZaak('zsh', 'Z-1', ['omschrijving' => 'Klacht over geluid', 'resultaattoelichting' => 'Toegekend'], ['sourceApp' => 'dossiq']);

		$this->assertTrue($result['success']);
		$this->assertCount(2, $this->history);
		$this->assertSame('https://zsh.example.nl/BeantwoordVraag', (string)$this->history[0]['request']->getUri());
		$update = $this->history[1]['request'];
		$this->assertSame('"http://www.egem.nl/StUF/sector/zkn/0310/updateZaak_Lk01"', $update->getHeaderLine('SOAPAction'));
		$body = (string)$update->getBody();
		$this->assertStringContainsString('<zkn:omschrijving>Klacht</zkn:omschrijving><zkn:resultaat><zkn:toelichting>Open</zkn:toelichting></zkn:resultaat></zkn:object>', $body);
		$this->assertStringContainsString('<zkn:omschrijving>Klacht over geluid</zkn:omschrijving><zkn:resultaat><zkn:toelichting>Toegekend</zkn:toelichting></zkn:resultaat></zkn:object>', $body);
		$this->assertSame('zakLk01', $this->rows[$result['messageId']]['berichttype']);
		$this->assertSame('updateZaak', $this->rows[$result['messageId']]['operation']);
	}//end testUpdateZaakAsksTheOldValuesFirst()

	/**
	 * When the question for the old values fails, no update is sent.
	 *
	 * @return void
	 *
	 * @spec openspec/specs/stuf-zds-case-client/spec.md#requirement-case-operations
	 *
	 * @spec openspec/specs/stuf-zds-case-client/spec.md#scenario-a-failed-question-sends-no-update
	 */
	public function testUpdateZaakSendsNothingWhenTheOldValuesCannotBeRead(): void {
		$result = $this->client([self::fout(500, 'StUF064')])->updateZaak('zsh', 'Z-1', ['omschrijving' => 'Nieuw'], ['sourceApp' => 'dossiq']);

		$this->assertFalse($result['success']);
		$this->assertSame('StUF064', $result['fout']['code']);
		$this->assertArrayNotHasKey('case', $result);
		$this->assertCount(1, $this->history, 'only the question went out');
	}//end testUpdateZaakSendsNothingWhenTheOldValuesCannotBeRead()

	/**
	 * The deprecated actualiseerZaak sends an updateZaak, never a zakLk02.
	 *
	 * @return void
	 *
	 * @spec openspec/specs/stuf-zds-case-client/spec.md#scenario-the-deprecated-name-sends-an-updatezaak
	 */
	public function testActualiseerZaakSendsAnUpdateZaak(): void {
		$la01   = new Response(200, [], '<soapenv:Envelope xmlns:soapenv="http://schemas.xmlsoap.org/soap/envelope/" xmlns:zkn="http://www.egem.nl/StUF/sector/zkn/0310"><soapenv:Body><zkn:zakLa01><zkn:antwoord><zkn:object><zkn:identificatie>Z-1</zkn:identificatie></zkn:object></zkn:antwoord></zkn:zakLa01></soapenv:Body></soapenv:Envelope>');
		$result = $this->client([$la01, self::bevestiging()])->actualiseerZaak('zsh', 'Z-1', ['einddatum' => '20261231']);

		$this->assertTrue($result['success']);
		$this->assertStringNotContainsString('zakLk02', (string)$this->history[1]['request']->getBody());
		$this->assertSame('"http://www.egem.nl/StUF/sector/zkn/0310/updateZaak_Lk01"', $this->history[1]['request']->getHeaderLine('SOAPAction'));
	}//end testActualiseerZaakSendsAnUpdateZaak()

	/**
	 * actualiseerZaakstatus sends an actualiseerZaakstatus_ZakLk01 to the asynchronous service.
	 *
	 * @return void
	 *
	 * @spec openspec/specs/stuf-zds-case-client/spec.md#requirement-case-operations
	 */
	public function testActualiseerZaakstatusSendsAZakLk01(): void {
		$result = $this->client([self::bevestiging()])->actualiseerZaakstatus('zsh', 'Z-1', ['volgnummer' => '2', 'datumStatusGezet' => '20261231120000'], ['sourceApp' => 'dossiq']);

		$this->assertTrue($result['success']);
		$request = $this->history[0]['request'];
		$this->assertSame('"http://www.egem.nl/StUF/sector/zkn/0310/actualiseerZaakstatus_Lk01"', $request->getHeaderLine('SOAPAction'));
		$this->assertStringContainsString('<zkn:heeft stuf:entiteittype="ZAKSTT" stuf:verwerkingssoort="T">', (string)$request->getBody());
		$this->assertSame('actualiseerZaakstatus', $this->rows[$result['messageId']]['operation']);
	}//end testActualiseerZaakstatusSendsAZakLk01()

	/**
	 * A Du02 without identificatie is a failure, not an empty success.
	 *
	 * @return void
	 */
	public function testGenereerZaakIdentificatieWithoutAnIdentificatieFails(): void {
		$result = $this->client([self::bevestiging()])->genereerZaakIdentificatie('zsh');
		$this->assertFalse($result['success']);
		$this->assertSame('NO_IDENTIFICATION', $result['fout']['code']);
	}//end testGenereerZaakIdentificatieWithoutAnIdentificatieFails()

	/**
	 * A source in log mode is refused before anything is built or sent.
	 *
	 * @return void
	 */
	public function testALogModeSourceIsRefused(): void {
		$this->sources['zsh']['configuration']['provider'] = 'log';
		try {
			$this->client([])->creeerZaak('zsh', [], 'Melding');
			$this->fail('A log-mode source must be refused');
		} catch (StufZknProviderException $exception) {
			$this->assertSame([], $this->rows);
		}
	}//end testALogModeSourceIsRefused()

	/**
	 * A source that names its app in `configuration.owningApp` sends no case command from another app.
	 *
	 * @return void
	 *
	 * @spec openspec/specs/stuf-zds-case-client/spec.md#requirement-case-messages-are-a-cross-app-command
	 *
	 * @spec openspec/specs/stuf-zds-case-client/spec.md#scenario-a-command-for-another-apps-source-is-refused
	 */
	public function testACommandFromAnotherAppIsRefusedWhenTheSourceNamesItsOwner(): void {
		$this->sources['zsh']['configuration']['owningApp'] = 'pipelinq';
		try {
			$this->client([self::bevestiging('0363-Z-1')])->creeerZaak('zsh', ['omschrijving' => 'Melding'], 'Melding', ['sourceApp' => 'dossiq']);
			$this->fail('A command from another app than the owning app must be refused');
		} catch (StufZknProviderException $exception) {
			$this->assertStringContainsString('pipelinq', $exception->getMessage());
			$this->assertSame([], $this->rows);
			$this->assertSame([], $this->history, 'nothing is sent');
		}
	}//end testACommandFromAnotherAppIsRefusedWhenTheSourceNamesItsOwner()

	/**
	 * The owning app's own command is sent as before.
	 *
	 * @return void
	 *
	 * @spec openspec/specs/stuf-zds-case-client/spec.md#requirement-case-messages-are-a-cross-app-command
	 */
	public function testTheOwningAppsCommandIsSent(): void {
		$this->sources['zsh']['configuration']['owningApp'] = 'dossiq';
		$result = $this->client([self::bevestiging('0363-Z-1')])->creeerZaak('zsh', ['omschrijving' => 'Melding'], 'Melding', ['sourceApp' => 'dossiq']);

		$this->assertTrue($result['success']);
	}//end testTheOwningAppsCommandIsSent()

	/**
	 * An unregistered vrij bericht is refused.
	 *
	 * @return void
	 */
	public function testAnUnregisteredVrijBerichtIsRefused(): void {
		$this->expectException(StufZknTranslationException::class);
		$this->client([])->vrijBericht('zsh', 'onbekend', []);
	}//end testAnUnregisteredVrijBerichtIsRefused()

	/**
	 * A plain-HTTP address is refused by the transport: a permanent failure, nothing sent.
	 *
	 * @return void
	 *
	 * @spec openspec/specs/stuf-zds-case-client/spec.md#scenario-a-plain-http-address-is-never-sent-to
	 */
	public function testAPlainHttpAddressIsNeverSentTo(): void {
		$this->sources['zsh']['configuration']['ontvangAsynchroonUrl'] = 'http://zsh.example.nl/OntvangAsynchroon';
		$result = $this->client([])->creeerZaak('zsh', [], 'Melding');
		$this->assertSame('TRANSPORT_NON_HTTPS', $result['fout']['code']);
		$this->assertFalse($result['retrying']);
		$this->assertSame([], $this->history);
	}//end testAPlainHttpAddressIsNeverSentTo()

	/**
	 * A 5xx whose body is an HTML page, not StUF, is retried like an empty 5xx.
	 *
	 * @return void
	 *
	 * @spec openspec/specs/stuf-zds-case-client/spec.md#requirement-circuit-breaker-and-retry
	 */
	public function testA5xxWithAnHtmlPageIsRetried(): void {
		$page   = '<!DOCTYPE HTML PUBLIC "-//IETF//DTD HTML 2.0//EN"><html><head><title>503 Service Unavailable</title></head><body>down</body></html>';
		$result = $this->client([new Response(503, ['Content-Type' => 'text/html'], $page)])->creeerZaak('zsh', ['omschrijving' => 'Melding'], 'Melding openbare ruimte');

		$this->assertTrue($result['retrying'], 'An unreachable case system is retried');
		$this->assertSame('retrying', $this->rows[$result['messageId']]['status']);
		$this->assertCount(1, $this->scheduled);
		$this->assertSame([], $this->events);
	}//end testA5xxWithAnHtmlPageIsRetried()

	/**
	 * A plain-text 502 is retried too.
	 *
	 * @return void
	 *
	 * @spec openspec/specs/stuf-zds-case-client/spec.md#requirement-circuit-breaker-and-retry
	 */
	public function testAPlainText502IsRetried(): void {
		$result = $this->client([new Response(502, ['Content-Type' => 'text/plain'], 'Bad Gateway')])->updateZaak('zsh', 'Z-1', ['einddatum' => '20261231'], ['sourceApp' => 'dossiq'], ['einddatum' => '']);

		$this->assertTrue($result['retrying']);
	}//end testAPlainText502IsRetried()

	/**
	 * A zaak the case system confirmed stays a success when its row cannot be saved.
	 *
	 * @return void
	 *
	 * @spec openspec/specs/stuf-zds-case-client/spec.md#requirement-circuit-breaker-and-retry
	 */
	public function testAConfirmedZaakIsASuccessWhenItsRowCannotBeSaved(): void {
		$this->failSaveOfStatus = 'sent';

		$result = $this->client([self::bevestiging('0363-Z-1')])->creeerZaak('zsh', ['omschrijving' => 'Melding'], 'Melding openbare ruimte', ['sourceApp' => 'dossiq', 'correlationId' => 'case-1']);

		$this->assertTrue($result['success'], 'The zaak exists; a refusal would make the caller create a second one');
		$this->assertSame('0363-Z-1', $result['caseIdentification']);
		$this->assertCount(1, $this->events);
		$this->assertTrue($this->events[0]->getResult()['success']);
	}//end testAConfirmedZaakIsASuccessWhenItsRowCannotBeSaved()

	/**
	 * A retry that cannot be scheduled concludes the message as failed, and says so.
	 *
	 * @return void
	 *
	 * @spec openspec/specs/stuf-zds-case-client/spec.md#requirement-circuit-breaker-and-retry
	 */
	public function testARetryThatCannotBeScheduledConcludesTheMessageAsFailed(): void {
		$this->failSchedule = true;

		$result = $this->client([new Response(503, [], '')])->updateZaak('zsh', 'Z-1', ['einddatum' => '20261231'], ['sourceApp' => 'dossiq', 'correlationId' => 'c-2'], ['einddatum' => '']);

		$this->assertFalse($result['success']);
		$this->assertFalse($result['retrying']);
		$this->assertSame('RETRY_NOT_SCHEDULED', $result['fout']['code']);
		$this->assertSame('failed', $this->rows[$result['messageId']]['status']);
		$this->assertNotSame('', $result['fout']['details'], 'The last attempt\'s fout code is kept');
		$this->assertCount(1, $this->events, 'The owning app hears the conclusion');
		$this->assertFalse($this->events[0]->getResult()['success']);
	}//end testARetryThatCannotBeScheduledConcludesTheMessageAsFailed()

	/**
	 * A row that cannot be marked for a retry concludes the message as failed.
	 *
	 * @return void
	 *
	 * @spec openspec/specs/stuf-zds-case-client/spec.md#requirement-circuit-breaker-and-retry
	 */
	public function testARowThatCannotBeMarkedForARetryConcludesAsFailed(): void {
		$client = $this->client([new Response(503, [], '')]);
		$this->failSaveOfStatus = 'retrying';

		$result = $client->updateZaak('zsh', 'Z-1', ['einddatum' => '20261231'], ['sourceApp' => 'dossiq', 'correlationId' => 'c-3'], ['einddatum' => '']);

		$this->assertFalse($result['retrying']);
		$this->assertSame([], $this->scheduled, 'No job is scheduled for a row nobody can find in the retrying state');
		$this->assertCount(1, $this->events);
		$this->assertFalse($this->events[0]->getResult()['success']);
	}//end testARowThatCannotBeMarkedForARetryConcludesAsFailed()

	/**
	 * A zaak the case system confirmed stays a success when the circuit breaker cannot record it.
	 *
	 * @return void
	 *
	 * @spec openspec/specs/stuf-zds-case-client/spec.md#requirement-circuit-breaker-and-retry
	 */
	public function testAConfirmedZaakIsASuccessWhenTheBreakerCannotRecordIt(): void {
		$this->failBreaker = true;

		$result = $this->client([self::bevestiging('0363-Z-1')])->creeerZaak('zsh', ['omschrijving' => 'Melding'], 'Melding openbare ruimte', ['sourceApp' => 'dossiq', 'correlationId' => 'case-1']);

		$this->assertTrue($result['success']);
		$this->assertSame('sent', $this->rows[$result['messageId']]['status']);
	}//end testAConfirmedZaakIsASuccessWhenTheBreakerCannotRecordIt()

	/**
	 * A failed attempt still gets its retry when the circuit breaker cannot record the failure.
	 *
	 * @return void
	 *
	 * @spec openspec/specs/stuf-zds-case-client/spec.md#requirement-circuit-breaker-and-retry
	 */
	public function testAFailedAttemptIsRetriedWhenTheBreakerCannotRecordIt(): void {
		$this->failBreaker = true;

		$result = $this->client([new Response(503, [], '')])->updateZaak('zsh', 'Z-1', ['einddatum' => '20261231'], ['sourceApp' => 'dossiq'], ['einddatum' => '']);

		$this->assertTrue($result['retrying']);
		$this->assertCount(1, $this->scheduled);
	}//end testAFailedAttemptIsRetriedWhenTheBreakerCannotRecordIt()

	/**
	 * An answered question stays answered when its row cannot be saved.
	 *
	 * @return void
	 *
	 * @spec openspec/specs/stuf-zds-case-client/spec.md#requirement-case-operations
	 */
	public function testAnAnsweredQuestionStaysAnsweredWhenItsRowCannotBeSaved(): void {
		$this->failSaveOfStatus = 'sent';
		$la01 = new Response(200, [], '<soapenv:Envelope xmlns:soapenv="http://schemas.xmlsoap.org/soap/envelope/" xmlns:zkn="http://www.egem.nl/StUF/sector/zkn/0310"><soapenv:Body><zkn:zakLa01><zkn:antwoord><zkn:object><zkn:identificatie>Z-5</zkn:identificatie><zkn:omschrijving>Klacht</zkn:omschrijving></zkn:object></zkn:antwoord></zkn:zakLa01></soapenv:Body></soapenv:Envelope>');

		$result = $this->client([$la01])->geefZaakdetails('zsh', 'Z-5', ['omschrijving']);

		$this->assertTrue($result['success']);
		$this->assertSame('Klacht', $result['case']['omschrijving']);
	}//end testAnAnsweredQuestionStaysAnsweredWhenItsRowCannotBeSaved()

	/**
	 * A retry that waits out an open circuit and cannot be rescheduled concludes the message as failed,
	 * naming the last attempt's fout, without sending anything.
	 *
	 * @return void
	 *
	 * @spec openspec/specs/stuf-zds-case-client/spec.md#requirement-circuit-breaker-and-retry
	 */
	public function testACooldownThatCannotBeRescheduledConcludesTheMessageAsFailed(): void {
		$client = $this->client([new Response(503, [], '')]);
		$first  = $client->updateZaak('zsh', 'Z-1', ['einddatum' => '20261231'], ['sourceApp' => 'dossiq', 'correlationId' => 'c-4'], ['einddatum' => '']);
		$this->assertTrue($first['retrying']);

		$this->config['stuf.zds.o.' . substr(sha1('zsh'), 0, 32)] = time();
		$this->failSchedule = true;
		$this->outbound->retry($first['messageId']);

		$this->assertCount(1, $this->history, 'Nothing is sent while the circuit is open');
		$row = $this->rows[$first['messageId']];
		$this->assertSame('failed', $row['status']);
		$this->assertSame(1, $row['attempts'], 'Waiting out a cooldown is no attempt');
		$this->assertCount(1, $this->events);
		$fout = $this->events[0]->getResult()['fout'];
		$this->assertSame('RETRY_NOT_SCHEDULED', $fout['code']);
		$this->assertNotSame('', $fout['details'], 'The last attempt\'s fout code is kept');
		$this->assertNotSame('RETRY_NOT_SCHEDULED', $fout['details']);
	}//end testACooldownThatCannotBeRescheduledConcludesTheMessageAsFailed()

	/**
	 * A retry whose circuit breaker cannot be read is sent anyway, not stranded with its job consumed.
	 *
	 * @return void
	 *
	 * @spec openspec/specs/stuf-zds-case-client/spec.md#requirement-circuit-breaker-and-retry
	 */
	public function testARetryWhoseBreakerCannotBeReadIsSentAnyway(): void {
		$client = $this->client([new Response(503, [], ''), self::bevestiging()]);
		$first  = $client->updateZaak('zsh', 'Z-1', ['einddatum' => '20261231'], ['sourceApp' => 'dossiq', 'correlationId' => 'c-5'], ['einddatum' => '']);
		$this->assertTrue($first['retrying']);

		// An open circuit whose cooldown has passed: allows() resets it, and that write throws.
		$this->config['stuf.zds.o.' . substr(sha1('zsh'), 0, 32)] = (time() - 86400);
		$this->failBreaker = true;
		$this->outbound->retry($first['messageId']);

		$this->assertCount(2, $this->history, 'The retry is sent');
		$this->assertSame('sent', $this->rows[$first['messageId']]['status']);
		$this->assertCount(1, $this->events);
	}//end testARetryWhoseBreakerCannotBeReadIsSentAnyway()
	/**
	 * Golden transcript: the result, the stored row, the conclusion events and the scheduled
	 * retries of each outcome path, with generated references and times masked, against a fixture.
	 *
	 * @return void
	 */
	public function testGoldenTranscriptOfOutcomes(): void {
		$scenarios = [
			'confirmed' => fn () => $this->client([self::bevestiging('0363-Z-1')])->creeerZaak('zsh', ['omschrijving' => 'M'], 'M', ['sourceApp' => 'dossiq', 'correlationId' => 'c-1']),
			'transient then retry ok' => function () {
				$first = $this->client([new Response(503, [], ''), self::bevestiging('0363-Z-2')])->updateZaak('zsh', 'Z-1', ['einddatum' => '20261231'], ['sourceApp' => 'dossiq', 'correlationId' => 'c-2'], ['einddatum' => '']);
				$this->outbound->retry($first['messageId']);
				return $first;
			},
			'permanent fout' => fn () => $this->client([self::fout(500, 'StUF055')])->creeerZaak('zsh', [], 'M'),
			'retries exhausted' => function () {
				$first = $this->client(array_fill(0, 5, new Response(502, [], '')))->creeerZaak('zsh', [], 'M', ['correlationId' => 'c-3']);
				for ($i = 0; $i < 4; $i++) {
					$this->outbound->retry($first['messageId']);
				}

				return $first;
			},
			'question answered' => fn () => $this->client([self::bevestiging('0363-Z-9')])->genereerZaakIdentificatie('zsh', ['sourceApp' => 'dossiq']),
			'question failed' => fn () => $this->client([new Response(500, [], 'oops')])->genereerZaakIdentificatie('zsh', []),
			'retry not scheduled' => function () {
				$this->failSchedule = true;
				return $this->client([new Response(503, [], '')])->creeerZaak('zsh', [], 'M');
			},
			'row not saved' => function () {
				$this->failSaveOfStatus = 'sent';
				return $this->client([self::bevestiging('0363-Z-5')])->creeerZaak('zsh', [], 'M', ['caseIdentification' => 'Z-known']);
			},
		];

		$mask = function ($value) use (&$mask) {
			if (is_array($value) === true) {
				$masked = array_map($mask, $value);
				if (array_key_exists('durationMs', $masked) === true) {
					$masked['durationMs'] = 'MS';
				}

				return $masked;
			}

			if (is_string($value) === true && preg_match('/^\d{4}-\d\d-\d\dT\d\d:\d\d:\d\d/', $value) === 1) {
				return 'TIME';
			}

			if (is_string($value) === true && preg_match('/^[0-9A-Z]{26}$/', $value) === 1) {
				return 'REF';
			}

			return $value;
		};
		$transcript = [];
		foreach ($scenarios as $name => $scenario) {
			$this->setUp();
			try {
				$result = $scenario();
			} catch (\Throwable $exception) {
				$result = ['threw' => $exception::class, 'message' => $exception->getMessage()];
			}

			$rows = $this->rows;
			foreach ($rows as $id => $row) {
				unset($rows[$id]['envelope']);
			}

			$transcript[$name] = $mask(
				[
					'result' => $result,
					'rows' => array_values($rows),
					'events' => array_map(static fn ($event): array => [$event->getSourceApp(), $event->getCorrelationId(), $event->getOperation(), $event->getAttempts(), $event->getResult()], $this->events),
					'scheduled' => array_map(static fn (array $job): array => [$job[0], $job[2]], $this->scheduled),
				]
			);
		}

		$this->assertSame(
			(string)file_get_contents(__DIR__ . '/../../../fixtures/stuf-zds/outbound-transcript.json'),
			json_encode($transcript, (JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE)) . "\n"
		);

	}//end testGoldenTranscriptOfOutcomes()

	/**
	 * A retry of a message that is not waiting for one sends nothing and concludes nothing.
	 *
	 * @return void
	 */
	public function testARetryOfAMessageNotWaitingForOneDoesNothing(): void {
		$sent = $this->client([self::bevestiging('0363-Z-1')])->creeerZaak('zsh', [], 'M');
		$this->outbound->retry($sent['messageId']);
		$this->outbound->retry('msg-unknown');

		$this->assertCount(1, $this->history);
		$this->assertCount(1, $this->events);
		$this->assertSame('sent', $this->rows[$sent['messageId']]['status']);
	}//end testARetryOfAMessageNotWaitingForOneDoesNothing()

	/**
	 * A retry whose source is gone, or left rest mode, concludes the message as failed without sending.
	 *
	 * @return void
	 */
	public function testARetryWhoseSourceIsGoneOrNotRestConcludesAsFailed(): void {
		$outcomes = [];
		foreach (['gone', 'log'] as $change) {
			$this->setUp();
			$first = $this->client([new Response(503, [], '')])->creeerZaak('zsh', [], 'M');
			if ($change === 'gone') {
				unset($this->sources['zsh']);
			} else {
				$this->sources['zsh']['configuration']['provider'] = 'log';
			}

			$this->outbound->retry($first['messageId']);
			$this->assertCount(1, $this->history, 'Nothing is sent for a source that cannot take the retry');
			$result = $this->events[0]->getResult();
			$outcomes[$change] = [$this->events[0]->getAttempts(), $result['success'], $result['retrying'], $result['fout']['code'], $result['fout']['kind'], $this->rows[$first['messageId']]['status']];
		}

		$this->assertSame([2, false, false, 'SOURCE_GONE', 'permanent', 'failed'], $outcomes['gone']);
		$this->assertSame([2, false, false, 'SOURCE_NOT_REST', 'permanent', 'failed'], $outcomes['log']);
	}//end testARetryWhoseSourceIsGoneOrNotRestConcludesAsFailed()

	/**
	 * A retry whose WS-Security password is gone is refused before sending and concluded as a permanent failure.
	 *
	 * @return void
	 */
	public function testARetryWithoutUsableCredentialsIsRefusedBeforeSending(): void {
		$first = $this->client([new Response(503, [], ''), self::bevestiging('0363-Z-1')])->creeerZaak('zsh', [], 'M');
		unset($this->sources['zsh']['configuration']['authentication']['wsse']['encryptedPassword']);

		$this->outbound->retry($first['messageId']);

		$this->assertCount(1, $this->history, 'Nothing is sent without the token');
		$result = $this->events[0]->getResult();
		$this->assertFalse($result['success']);
		$this->assertFalse($result['retrying']);
		$this->assertSame('CREDENTIALS', $result['fout']['code']);
		$this->assertStringContainsString('encryptedPassword', $result['fout']['omschrijving']);
		$this->assertSame('failed', $this->rows[$first['messageId']]['status']);
	}//end testARetryWithoutUsableCredentialsIsRefusedBeforeSending()
	/**
	 * Open the source's circuit with four refused creeerZaak calls.
	 *
	 * @param StufZdsCaseClient $client The client, answering four Fo03 refusals.
	 *
	 * @return void
	 */
	private function openTheCircuit(StufZdsCaseClient $client): void {
		for ($i = 0; $i < 4; $i++) {
			$client->creeerZaak('zsh', [], 'Melding');
		}
	}//end openTheCircuit()

	public function testAnOpenCircuitHoldsEveryOtherOperationBeforeAnythingIsSent(): void {
		$client = $this->client(array_fill(0, 4, self::fout(400, 'StUF055')));
		$this->openTheCircuit(client: $client);
		$rowsBefore = count($this->rows);

		$results = [
			'actualiseerZaak' => $client->actualiseerZaak('zsh', 'Z-1', ['omschrijving' => 'Nieuw']),
			'vrijBericht' => $client->vrijBericht('zsh', 'meldBesluit', ['besluit' => 'B-1']),
			'geefZaakdetails' => $client->geefZaakdetails('zsh', 'Z-1'),
			'genereerZaakIdentificatie' => $client->genereerZaakIdentificatie('zsh'),
		];

		foreach ($results as $operation => $result) {
			$this->assertFalse($result['success'], $operation);
			$this->assertSame('CIRCUIT_OPEN', $result['fout']['code'], $operation);
			$this->assertSame('', $result['messageId'], $operation);
		}

		$this->assertArrayHasKey('case', $results['geefZaakdetails']);
		$this->assertNull($results['geefZaakdetails']['case']);
		$this->assertCount(4, $this->history, 'nothing more is sent once the circuit is open');
		$this->assertCount($rowsBefore, $this->rows, 'no message row is opened for a held call');
	}//end testAnOpenCircuitHoldsEveryOtherOperationBeforeAnythingIsSent()

	public function testActualiseerZaakWithoutAnIdentificatieIsRefusedBeforeTheSourceIsRead(): void {
		unset($this->sources['zsh']);

		try {
			$this->client([])->actualiseerZaak('zsh', '  ', ['omschrijving' => 'Nieuw']);
			$this->fail('An empty zaak identificatie must be refused');
		} catch (StufZknTranslationException $exception) {
			$this->assertStringContainsString('zaak identificatie', $exception->getMessage());
			$this->assertSame([], $this->history);
		}
	}//end testActualiseerZaakWithoutAnIdentificatieIsRefusedBeforeTheSourceIsRead()

	public function testVoorafReturnsTheFailedAllocationAndCreatesNoZaak(): void {
		$this->sources['zsh']['configuration']['caseIdentificationStrategy'] = 'vooraf';

		$result = $this->client([self::fout(400, 'StUF058')])->creeerZaak('zsh', [], 'Melding');

		$this->assertFalse($result['success']);
		$this->assertSame('StUF058', $result['fout']['code']);
		$this->assertCount(1, $this->history, 'only the identificatie was asked for');
		$this->assertSame('https://zsh.example.nl/VrijeBerichten', (string)$this->history[0]['request']->getUri());
	}//end testVoorafReturnsTheFailedAllocationAndCreatesNoZaak()

	public function testASourceWithoutAnOrganisatieIsRefusedBeforeAnyRowIsOpened(): void {
		$this->sources['zsh']['configuration']['ontvangerOrganisatie'] = '';

		try {
			$this->client([self::bevestiging('0363-Z-1')])->creeerZaak('zsh', [], 'Melding');
			$this->fail('A source without an ontvangerOrganisatie must be refused');
		} catch (StufZknProviderException $exception) {
			$this->assertStringContainsString('ontvangerOrganisatie', $exception->getMessage());
			$this->assertSame([], $this->rows);
			$this->assertSame([], $this->history);
		}
	}//end testASourceWithoutAnOrganisatieIsRefusedBeforeAnyRowIsOpened()
	/**
	 * A status update without a zaak identificatie is refused before anything is sent.
	 *
	 * @return void
	 */
	public function testAStatusUpdateWithoutAZaakIdentificatieIsRefused(): void {
		try {
			$this->client([])->actualiseerZaakstatus('zsh', '  ', ['volgnummer' => '2']);
			$this->fail('a status update without a zaak identificatie must be refused');
		} catch (StufZknTranslationException $expected) {
			$this->assertStringContainsString('zaak identificatie', $expected->getMessage());
		}

		$this->assertSame([], $this->history);
	}//end testAStatusUpdateWithoutAZaakIdentificatieIsRefused()

	/**
	 * An open circuit sends no status update either.
	 *
	 * @return void
	 */
	public function testAnOpenCircuitSendsNoStatusUpdate(): void {
		$client = $this->client(array_fill(0, 4, self::fout(400, 'StUF055')));
		for ($i = 0; $i < 4; $i++) {
			$client->creeerZaak('zsh', [], 'Melding');
		}

		$result = $client->actualiseerZaakstatus('zsh', 'Z-1', ['volgnummer' => '2']);
		$this->assertSame('CIRCUIT_OPEN', $result['fout']['code']);
		$this->assertFalse($result['success']);
		$this->assertCount(4, $this->history);
	}//end testAnOpenCircuitSendsNoStatusUpdate()
}//end class
