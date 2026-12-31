<?php

/**
 * Unit tests for the one opt-out decision function and the change record.
 *
 * Through the real registry, categories, recipient key and token service.
 * Only the tables, config, clock and random source are doubles.
 *
 * @category Test
 * @package  OCA\Integriq\Tests\Unit\Outbound\Identity
 *
 * @author    Conduction Development Team <info@conduction.nl>
 * @copyright 2026 Conduction B.V.
 * @license   EUPL-1.2
 *
 * SPDX-FileCopyrightText: 2026 Conduction B.V. <info@conduction.nl>
 * SPDX-License-Identifier: EUPL-1.2
 *
 * @spec openspec/changes/archive/2026-10-07-opt-out-before-send/specs/outbound-opt-out-authority/spec.md
 */

declare(strict_types=1);

namespace OCA\Integriq\Tests\Unit\Outbound\Identity;

use OCA\Integriq\Db\OptOut;
use OCA\Integriq\Db\OptOutLogEntry;
use OCA\Integriq\Outbound\Identity\OptOutCategories;
use OCA\Integriq\Outbound\Identity\OptOutRegistry;
use OCA\Integriq\Outbound\Identity\UnsubscribeTokenService;
use OCA\Integriq\Tests\Helpers\OptOutFixture;
use OCP\IDBConnection;
use PHPUnit\Framework\TestCase;

/**
 * Tests decideMany(), the exempt floor, consent, replies, record() and erasure.
 */
class OptOutRegistryTest extends TestCase {

	/**
	 * The services over in-memory tables.
	 *
	 * @var OptOutFixture
	 */
	private OptOutFixture $fx;

	/**
	 * Build the fixture.
	 *
	 * @return void
	 */
	protected function setUp(): void {
		parent::setUp();
		$this->fx = new OptOutFixture($this, $this->createMock(IDBConnection::class));

	}//end setUp()

	/**
	 * A batch of five with two opt-outs: two refused, three allowed, one read.
	 *
	 * @return void
	 *
	 * @spec openspec/specs/outbound-opt-out-authority/spec.md#scenario-a-batch-is-answered-per-recipient
	 */
	public function testABatchIsAnsweredPerRecipient(): void {
		$registry = $this->fx->registry();
		$registry->add('b@example.org');
		$registry->add('d@example.org');
		$recipients = array_map(static fn (string $a): array => ['address' => $a], ['a@example.org', 'b@example.org', 'c@example.org', 'D@Example.org', 'e@example.org']);

		$decisions = $registry->decideMany('email', 'service', $recipients, ['sourceApp' => 'openregister', 'correlationId' => 'c-0']);

		$this->assertCount(5, $decisions);
		$codes = array_map(static fn (array $d): string => $d['code'], $decisions);
		$this->assertSame(
			['a@example.org' => 'allowed', 'b@example.org' => 'opted-out', 'c@example.org' => 'allowed', 'D@Example.org' => 'opted-out', 'e@example.org' => 'allowed'],
			$codes
		);
		$this->assertFalse($decisions['b@example.org']['send']);
		$this->assertNotNull($decisions['a@example.org']['unsubscribe']);
		$this->assertNull($decisions['b@example.org']['unsubscribe']);
		$this->assertSame(1, $this->fx->table->batchReads, 'one read for the batch');

	}//end testABatchIsAnsweredPerRecipient()

	/**
	 * Five hundred with one suppression write one suppressed and one count row.
	 *
	 * @return void
	 *
	 * @spec openspec/specs/outbound-opt-out-authority/spec.md#scenario-a-batch-with-one-suppression
	 */
	public function testABatchWithOneSuppressionWritesTwoLogRows(): void {
		$registry = $this->fx->registry();
		$registry->add('r7@example.org');
		$recipients = [];
		for ($i = 0; $i < 500; $i++) {
			$recipients[] = ['address' => 'r' . $i . '@example.org'];
		}

		$started = hrtime(true);
		$registry->decideMany('email', 'service', $recipients, ['sourceApp' => 'openregister', 'correlationId' => 'c-1']);
		$elapsedMs = (hrtime(true) - $started) / 1e6;

		$rows = $this->fx->log->findPage(50, 0, 'c-1');
		$this->assertCount(2, $rows);
		$this->assertCount(1, $this->fx->log->ofKind(OptOutLogEntry::KIND_SUPPRESSED));
		$count = $this->fx->log->ofKind(OptOutLogEntry::KIND_ALLOWED_COUNT)[0];
		$this->assertSame(499, $count->detailArray()['count']);
		$this->assertSame('openregister', $count->getSourceApp());
		$this->assertLessThan(2000, $elapsedMs);

	}//end testABatchWithOneSuppressionWritesTwoLogRows()

	/**
	 * A phone opt-out matches the same number written another way.
	 *
	 * @return void
	 */
	public function testAPhoneOptOutMatchesEveryNotation(): void {
		$registry = $this->fx->registry();
		$registry->record(['address' => '+31612345678', 'state' => 'opted-out', 'scope' => 'instance', 'sourceApp' => 'integriq']);

		$decision = $registry->decideMany('sms', 'service', [['address' => '06 1234 5678']], ['sourceApp' => 'integriq'])['06 1234 5678'];

		$this->assertFalse($decision['send']);
		$this->assertSame('opted-out', $decision['code']);
		$this->assertSame('+31612345678', $decision['address']);

	}//end testAPhoneOptOutMatchesEveryNotation()

	/**
	 * An address that does not normalise is refused, not sent.
	 *
	 * @return void
	 */
	public function testAnInvalidAddressIsRefused(): void {
		$decision = $this->fx->registry()->decideMany('sms', 'service', [['address' => 'not a number']], ['sourceApp' => 'integriq'])['not a number'];

		$this->assertFalse($decision['send']);
		$this->assertSame('invalid-address', $decision['code']);

	}//end testAnInvalidAddressIsRefused()

	/**
	 * Config cannot take besluit off the floor.
	 *
	 * @return void
	 *
	 * @spec openspec/specs/outbound-opt-out-authority/spec.md#scenario-config-cannot-remove-besluit
	 */
	public function testConfigCannotRemoveBesluit(): void {
		$this->fx->config[OptOutCategories::CONFIG_PROTECTED] = json_encode(['statutory']);
		$registry = $this->fx->registry();
		$registry->add('jan@example.org');

		$decision = $registry->decideMany('email', 'besluit', [['address' => 'jan@example.org']], ['sourceApp' => 'dossiq', 'correlationId' => 'c-2'])['jan@example.org'];

		$this->assertTrue($decision['send']);
		$this->assertTrue($decision['overridden']);
		$this->assertSame('exempt-override', $decision['code']);
		$this->assertNull($decision['unsubscribe'], 'an exempt message carries no link');
		$this->assertCount(1, $this->fx->log->ofKind(OptOutLogEntry::KIND_OVERRIDE));

	}//end testConfigCannotRemoveBesluit()

	/**
	 * Config cannot make reminders exempt, and says so.
	 *
	 * @return void
	 *
	 * @spec openspec/specs/outbound-opt-out-authority/spec.md#scenario-config-cannot-make-reminders-exempt
	 */
	public function testConfigCannotMakeRemindersExempt(): void {
		$this->fx->config[OptOutCategories::CONFIG_PROTECTED] = json_encode(['reminder']);
		$registry = $this->fx->registry();
		$registry->add('jan@example.org');

		$decision = $registry->decideMany('email', 'reminder', [['address' => 'jan@example.org']], ['sourceApp' => 'pipelinq'])['jan@example.org'];

		$this->assertFalse($decision['send']);
		$this->assertNotEmpty(array_filter($this->fx->warnings, static fn (string $w): bool => str_contains($w, 'ignored a value')));

	}//end testConfigCannotMakeRemindersExempt()

	/**
	 * The aliases stay, and an unknown category reads as service with a warning.
	 *
	 * @return void
	 */
	public function testAliasesStayAndUnknownReadsAsService(): void {
		$categories = $this->fx->categories();

		$this->assertTrue($categories->isExempt('ontvangstbevestiging'));
		$this->assertTrue($categories->isExempt('invordering'));
		$this->assertTrue($categories->isExempt('account'));
		$this->assertTrue($categories->isExempt('security'));
		$this->assertFalse($categories->isExempt('case-update'));
		$this->assertSame('service', $categories->canonical('nieuwsbrief-ish', null, 'dossiq'));
		$this->assertNotEmpty(array_filter($this->fx->warnings, static fn (string $w): bool => str_contains($w, 'unknown message category')));

	}//end testAliasesStayAndUnknownReadsAsService()

	/**
	 * A list consent does not open the channel.
	 *
	 * @return void
	 *
	 * @spec openspec/specs/outbound-opt-out-authority/spec.md#scenario-a-list-consent-does-not-open-the-channel
	 */
	public function testAListConsentDoesNotOpenTheChannel(): void {
		$registry = $this->fx->registry();
		$registry->record(['address' => 'jan@example.nl', 'state' => 'opted-in', 'scope' => 'list', 'ref' => 'nieuws', 'channel' => 'email', 'lawfulBasis' => 'consent']);

		$noList = $registry->decideMany('email', 'marketing', [['address' => 'jan@example.nl']], ['requiresConsent' => true, 'sourceApp' => 'pipelinq'])['jan@example.nl'];
		$list = $registry->decideMany('email', 'marketing', [['address' => 'jan@example.nl', 'listRef' => 'nieuws']], ['requiresConsent' => true, 'sourceApp' => 'pipelinq'])['jan@example.nl'];

		$this->assertSame('no-consent', $noList['code']);
		$this->assertFalse($noList['send']);
		$this->assertTrue($list['send']);

	}//end testAListConsentDoesNotOpenTheChannel()

	/**
	 * A channel consent does not open a list.
	 *
	 * @return void
	 */
	public function testAChannelConsentDoesNotOpenAList(): void {
		$registry = $this->fx->registry();
		$registry->record(['address' => 'jan@example.nl', 'state' => 'opted-in', 'scope' => 'channel', 'channel' => 'email', 'lawfulBasis' => 'consent']);

		$this->assertTrue($registry->decideMany('email', 'marketing', [['address' => 'jan@example.nl']], ['requiresConsent' => true, 'sourceApp' => 'pipelinq'])['jan@example.nl']['send']);
		$this->assertFalse($registry->decideMany('email', 'marketing', [['address' => 'jan@example.nl', 'listRef' => 'nieuws']], ['requiresConsent' => true, 'sourceApp' => 'pipelinq'])['jan@example.nl']['send']);

	}//end testAChannelConsentDoesNotOpenAList()

	/**
	 * An imported consent never permits; a soft opt-in needs the objection.
	 *
	 * @return void
	 *
	 * @spec openspec/specs/outbound-opt-out-authority/spec.md#scenario-an-imported-consent-does-not-permit-a-send
	 */
	public function testTheLawfulBasisMustPermitTheSend(): void {
		$registry = $this->fx->registry();
		$registry->record(['address' => 'imp@example.nl', 'state' => 'opted-in', 'scope' => 'channel', 'channel' => 'email', 'lawfulBasis' => 'imported']);
		$registry->record(['address' => 'soft@example.nl', 'state' => 'opted-in', 'scope' => 'channel', 'channel' => 'email', 'lawfulBasis' => 'soft-opt-in']);
		$registry->record(['address' => 'ok@example.nl', 'state' => 'opted-in', 'scope' => 'channel', 'channel' => 'email', 'lawfulBasis' => 'soft-opt-in', 'evidence' => ['objectionOffered' => true]]);

		$decisions = $registry->decideMany('email', 'marketing', [['address' => 'imp@example.nl'], ['address' => 'soft@example.nl'], ['address' => 'ok@example.nl']], ['requiresConsent' => true, 'sourceApp' => 'pipelinq']);

		$this->assertSame('no-consent', $decisions['imp@example.nl']['code']);
		$this->assertSame('no-consent', $decisions['soft@example.nl']['code']);
		$this->assertSame('allowed', $decisions['ok@example.nl']['code']);

	}//end testTheLawfulBasisMustPermitTheSend()

	/**
	 * An opt-out wins over an opt-in.
	 *
	 * @return void
	 */
	public function testAnOptOutWinsOverAConsent(): void {
		$registry = $this->fx->registry();
		$registry->record(['address' => 'jan@example.nl', 'state' => 'opted-in', 'scope' => 'list', 'ref' => 'nieuws', 'channel' => 'email', 'lawfulBasis' => 'consent']);
		$registry->add('jan@example.nl');

		$decision = $registry->decideMany('email', 'marketing', [['address' => 'jan@example.nl', 'listRef' => 'nieuws']], ['requiresConsent' => true, 'sourceApp' => 'pipelinq'])['jan@example.nl'];

		$this->assertSame('opted-out', $decision['code']);

	}//end testAnOptOutWinsOverAConsent()

	/**
	 * A reply to the citizen's own message passes an opt-out, with no link.
	 *
	 * @return void
	 */
	public function testAReplyWithInReplyToPassesAnOptOut(): void {
		$registry = $this->fx->registry();
		$registry->add('+31612345678');

		$decision = $registry->decideMany('messaging', 'reply', [['address' => '0612345678']], ['sourceApp' => 'integriq', 'inReplyTo' => 'intake-1'])['0612345678'];

		$this->assertTrue($decision['send']);
		$this->assertSame('reply', $decision['category']);
		$this->assertNull($decision['unsubscribe']);

	}//end testAReplyWithInReplyToPassesAnOptOut()

	/**
	 * A reply without a reference reads as service, so the opt-out stops it.
	 *
	 * @return void
	 *
	 * @spec openspec/specs/outbound-opt-out-authority/spec.md#scenario-a-reply-without-a-reference-is-treated-as-an-update
	 */
	public function testAReplyWithoutAReferenceIsAnUpdate(): void {
		$registry = $this->fx->registry();
		$registry->add('jan@example.org');

		$decision = $registry->decideMany('email', 'reply', [['address' => 'jan@example.org']], ['sourceApp' => 'dossiq'])['jan@example.org'];

		$this->assertFalse($decision['send']);
		$this->assertSame('opted-out', $decision['code']);

	}//end testAReplyWithoutAReferenceIsAnUpdate()

	/**
	 * A case opt-out stops a case update on that case only; a contact match counts.
	 *
	 * @return void
	 */
	public function testCaseAndContactMatches(): void {
		$registry = $this->fx->registry();
		$registry->record(['address' => 'old@example.nl', 'state' => 'opted-out', 'scope' => 'case', 'ref' => 'Z-2026-001', 'contactRef' => 'c-9']);

		$decisions = $registry->decideMany('email', 'case-update', [
				['address' => 'old@example.nl', 'caseRef' => 'Z-2026-001'],
				['address' => 'old@example.nl', 'caseRef' => 'Z-2026-002'],
			], ['sourceApp' => 'dossiq']);
		$this->assertCount(1, $decisions, 'keyed by address: the second overwrites the first');
		$this->assertTrue($decisions['old@example.nl']['send']);

		$moved = $registry->decideMany('email', 'case-update', [['address' => 'new@example.nl', 'caseRef' => 'Z-2026-001', 'contactRef' => 'c-9']], ['sourceApp' => 'dossiq']);
		$this->assertFalse($moved['new@example.nl']['send'], 'the contact still matches after the address changed');

	}//end testCaseAndContactMatches()

	/**
	 * STOP then START: one row reading opted-in, two change entries.
	 *
	 * @return void
	 *
	 * @spec openspec/specs/outbound-opt-out-authority/spec.md#scenario-a-start-keyword-lifts-the-channel-opt-out
	 */
	public function testStopThenStartLeavesOneOptedInRow(): void {
		$registry = $this->fx->registry();
		$stop = ['address' => '+31612345678', 'state' => 'opted-out', 'scope' => 'channel', 'channel' => 'sms', 'source' => 'keyword-stop', 'sourceApp' => 'pipelinq'];

		$first = $registry->record($stop);
		$second = $registry->record(array_merge($stop, ['state' => 'opted-in', 'source' => 'keyword-start', 'lawfulBasis' => 'consent']));

		$this->assertSame($first, $second);
		$this->assertSame(1, $this->fx->table->countAll());
		$row = array_values($this->fx->table->rows)[0];
		$this->assertSame(OptOut::STATE_OPTED_IN, $row->getState());
		$changes = $this->fx->log->ofKind(OptOutLogEntry::KIND_CHANGE);
		$this->assertCount(2, $changes);
		$this->assertSame('opted-out', $changes[0]->detailArray()['state']);
		$this->assertSame('pipelinq', $changes[0]->getSourceApp());

	}//end testStopThenStartLeavesOneOptedInRow()

	/**
	 * A migrated record is written once and returns its id the second time.
	 *
	 * @return void
	 */
	public function testALegacyRefIsWrittenOnce(): void {
		$registry = $this->fx->registry();
		$request = ['address' => 'jan@example.nl', 'state' => 'opted-out', 'scope' => 'instance', 'legacyRef' => 'pq-123', 'sourceApp' => 'pipelinq'];

		$first = $registry->record($request);
		$second = $registry->record(array_merge($request, ['state' => 'opted-in']));

		$this->assertSame($first, $second);
		$this->assertSame(1, $this->fx->table->countAll());
		$this->assertSame(OptOut::STATE_OPTED_OUT, array_values($this->fx->table->rows)[0]->getState());
		$this->assertCount(1, $this->fx->log->ofKind(OptOutLogEntry::KIND_CHANGE));

	}//end testALegacyRefIsWrittenOnce()

	/**
	 * An erased contact stays opted out; its link and evidence go.
	 *
	 * @return void
	 *
	 * @spec openspec/specs/outbound-opt-out-authority/spec.md#scenario-an-erased-contact-stays-opted-out
	 */
	public function testAnErasedContactStaysOptedOut(): void {
		$registry = $this->fx->registry();
		$registry->record(['address' => 'jan@example.nl', 'state' => 'opted-out', 'scope' => 'instance', 'contactRef' => 'c-1', 'evidence' => ['form' => 'preference-centre']]);

		$cleared = $registry->record(['state' => 'erase-contact', 'contactRef' => 'c-1', 'sourceApp' => 'pipelinq']);

		$this->assertSame(1, $cleared);
		$row = array_values($this->fx->table->rows)[0];
		$this->assertSame(OptOut::STATE_OPTED_OUT, $row->getState());
		$this->assertSame('jan@example.nl', $row->getAddress());
		$this->assertSame('', $row->getContactRef());
		$this->assertNull($row->getEvidence());
		$entry = $this->fx->log->ofKind(OptOutLogEntry::KIND_CHANGE)[1];
		$this->assertSame('erase-contact', $entry->detailArray()['state']);
		$this->assertArrayNotHasKey('evidence', $entry->detailArray());
		$this->assertFalse($registry->decideMany('email', 'service', [['address' => 'jan@example.nl']], ['sourceApp' => 'x'])['jan@example.nl']['send']);

	}//end testAnErasedContactStaysOptedOut()

	/**
	 * An erasure redacts the person's earlier log entries: hashed key, kind, decision and date stay.
	 *
	 * @spec openspec/changes/archive/2026-10-07-digital-post-service-account-and-log-redaction/specs/outbound-opt-out-authority/spec.md#scenario-the-earlier-entries-no-longer-show-the-address
	 * @spec openspec/specs/outbound-opt-out-authority/spec.md#scenario-the-earlier-entries-no-longer-show-the-address
	 *
	 * @return void
	 */
	public function testAnErasureRedactsTheEarlierLogEntries(): void {
		$registry = $this->fx->registry();
		$registry->record(
			[
				'address' => 'jan@example.nl',
				'state' => 'opted-out',
				'scope' => 'instance',
				'contactRef' => 'c-1',
				'source' => 'voorkeuren-formulier',
				'lawfulBasis' => 'consent',
				'evidence' => ['form' => 'voorkeuren'],
				'sourceApp' => 'pipelinq',
				'correlationId' => 'corr-jan-1',
			]
		);
		$registry->decideMany('email', 'case-update', [['address' => 'jan@example.nl']], ['sourceApp' => 'dossiq', 'correlationId' => 'corr-jan-2']);
		$before = [];
		foreach ($this->fx->log->rows as $entry) {
			$before[(int)$entry->getId()] = ['at' => $entry->getAt(), 'kind' => $entry->getKind()];
		}

		$this->fx->now += 60;
		$registry->record(['state' => 'erase-contact', 'contactRef' => 'c-1', 'sourceApp' => 'pipelinq', 'correlationId' => 'corr-erase']);

		$keys = [];
		foreach ($this->fx->log->rows as $entry) {
			$json = json_encode($entry->jsonSerialize());
			$this->assertStringNotContainsString('jan@example.nl', $json);
			$this->assertStringNotContainsString('voorkeuren', $json);
			$this->assertStringNotContainsString('corr-jan', $json);
			$this->assertStringNotContainsString('consent', $json);
			$keys[] = $entry->getAddress();
		}

		$this->assertCount(3, $this->fx->log->rows, 'the erasure appends one entry and deletes none');
		$this->assertCount(1, array_unique($keys), 'every entry of the person carries the same hashed key');
		$this->assertStringStartsWith('h:', $keys[0]);
		foreach ($before as $id => $kept) {
			$entry = $this->fx->log->rows[$id - 1];
			$this->assertSame($kept['at'], $entry->getAt(), 'the date stays');
			$this->assertSame($kept['kind'], $entry->getKind(), 'the kind stays');
			$this->assertTrue($entry->detailArray()['redacted']);
		}

		$this->assertSame('opted-out', $this->fx->log->rows[0]->detailArray()['state'], 'the decision stays');
		$this->assertArrayNotHasKey('evidence', $this->fx->log->rows[0]->detailArray());
		$this->assertArrayNotHasKey('source', $this->fx->log->rows[0]->detailArray());
		$this->assertSame('opted-out', $this->fx->log->rows[1]->detailArray()['code'], 'the suppression keeps its code');
		$this->assertSame('', $this->fx->log->rows[0]->getCorrelationId());
		$erasure = $this->fx->log->rows[2];
		$this->assertSame('erase-contact', $erasure->detailArray()['state']);
		$this->assertSame($keys[0], $erasure->getAddress(), 'the erasure entry names the hashed key, not the address');

	}//end testAnErasureRedactsTheEarlierLogEntries()

	/**
	 * Another person's entries are untouched, and a later send is logged as before.
	 *
	 * @spec openspec/changes/archive/2026-10-07-digital-post-service-account-and-log-redaction/specs/outbound-opt-out-authority/spec.md#scenario-another-persons-entries-are-untouched
	 * @spec openspec/specs/outbound-opt-out-authority/spec.md#scenario-a-send-after-the-erasure-is-logged-as-before
	 * @spec openspec/specs/outbound-opt-out-authority/spec.md#scenario-another-persons-entries-are-untouched
	 *
	 * @return void
	 */
	public function testAnErasureLeavesOthersAndLaterEntriesAlone(): void {
		$registry = $this->fx->registry();
		$registry->record(['address' => 'jan@example.nl', 'state' => 'opted-out', 'scope' => 'instance', 'contactRef' => 'c-1', 'evidence' => ['form' => 'voorkeuren']]);
		$registry->record(['address' => 'kees@example.nl', 'state' => 'opted-out', 'scope' => 'instance', 'contactRef' => 'c-2', 'evidence' => ['form' => 'balie']]);
		$kees = json_encode($this->fx->log->rows[1]->jsonSerialize());

		$registry->record(['state' => 'erase-contact', 'contactRef' => 'c-1', 'sourceApp' => 'pipelinq']);
		$registry->decideMany('email', 'case-update', [['address' => 'jan@example.nl']], ['sourceApp' => 'dossiq', 'correlationId' => 'corr-after']);

		$this->assertSame($kees, json_encode($this->fx->log->rows[1]->jsonSerialize()), 'kees is untouched');
		$after = $this->fx->log->rows[3];
		$this->assertSame(OptOutLogEntry::KIND_SUPPRESSED, $after->getKind());
		$this->assertSame('jan@example.nl', $after->getAddress(), 'a send after the erasure is logged as before');
		$this->assertSame('corr-after', $after->getCorrelationId());

	}//end testAnErasureLeavesOthersAndLaterEntriesAlone()

	/**
	 * A digital post BSN is stored, logged and minted as a hash only.
	 *
	 * @return void
	 *
	 * @spec openspec/specs/outbound-opt-out-authority/spec.md#scenario-a-berichtenbox-opt-out-holds-no-bsn
	 */
	public function testADigitalPostOptOutHoldsNoBsn(): void {
		$registry = $this->fx->registry();
		$decision = $registry->decideMany('digital-post', 'case-update', [['address' => '999993653', 'caseRef' => 'Z-1']], ['sourceApp' => 'dossiq', 'correlationId' => 'c-3'])['999993653'];

		$this->assertStringStartsWith('bsn:', $decision['address']);
		$this->assertStringNotContainsString('999993653', $decision['address']);
		$token = basename((string)$decision['unsubscribe']['url']);
		$claim = $this->fx->tokens()->inspect($token);
		$this->assertSame($decision['address'], $claim['address']);
		$this->assertStringNotContainsString('999993653', (string)base64_decode(strtr(explode('.', $token)[1], '-_', '+/')));

		$registry->record(['address' => $claim['address'], 'state' => 'opted-out', 'scope' => $claim['scope'], 'channel' => $claim['channel'], 'ref' => $claim['ref']]);
		$row = array_values($this->fx->table->rows)[0];
		$this->assertStringStartsWith('bsn:', $row->getAddress());
		$this->assertStringNotContainsString('999993653', $row->getAddress());
		foreach ($this->fx->log->rows as $entry) {
			$this->assertStringNotContainsString('999993653', json_encode($entry->jsonSerialize()));
		}

		$again = $registry->decideMany('digital-post', 'case-update', [['address' => '999993653', 'caseRef' => 'Z-1']], ['sourceApp' => 'dossiq'])['999993653'];
		$this->assertSame('opted-out', $again['code']);

	}//end testADigitalPostOptOutHoldsNoBsn()

	/**
	 * The SMS text is at most 50 characters and resolves to the token.
	 *
	 * @return void
	 *
	 * @spec openspec/specs/outbound-opt-out-authority/spec.md#scenario-the-sms-text-is-short
	 */
	public function testTheSmsTextIsShort(): void {
		$this->fx->baseUrl = 'https://gemeente.nl';
		$decision = $this->fx->registry()->decideMany('sms', 'service', [['address' => '0612345678']], ['sourceApp' => 'integriq'])['0612345678'];

		$text = (string)$decision['unsubscribe']['smsText'];
		$this->assertLessThanOrEqual(UnsubscribeTokenService::SMS_TEXT_MAX, mb_strlen($text));
		$this->assertMatchesRegularExpression('#^Stop: gemeente\.nl/apps/integriq/u/[A-Za-z0-9]{10}$#', $text);
		$shortId = substr($text, -10);
		$token = $this->fx->tokens()->resolveShort($shortId);
		$this->assertNotNull($token);
		$this->assertSame('+31612345678', $this->fx->tokens()->inspect($token)['address']);
		$this->assertSame('channel', $this->fx->tokens()->inspect($token)['scope']);

	}//end testTheSmsTextIsShort()

	/**
	 * A host too long for 50 characters gets no SMS text and a warning, never a long one.
	 *
	 * @return void
	 */
	public function testALongHostGetsNoSmsTextRatherThanALongOne(): void {
		$this->fx->baseUrl = 'https://a-very-long-municipality-hostname.example.nl';
		$decision = $this->fx->registry()->decideMany('sms', 'service', [['address' => '0612345678']], ['sourceApp' => 'integriq'])['0612345678'];
		$this->assertNull($decision['unsubscribe']['smsText']);

		$this->fx->config[UnsubscribeTokenService::CONFIG_SHORT_BASE] = 'stop.gem.nl';
		$decision = $this->fx->registry()->decideMany('sms', 'service', [['address' => '0612345678']], ['sourceApp' => 'integriq'])['0612345678'];
		$this->assertMatchesRegularExpression('#^Stop: stop\.gem\.nl/u/[A-Za-z0-9]{10}$#', (string)$decision['unsubscribe']['smsText']);

	}//end testALongHostGetsNoSmsTextRatherThanALongOne()

	/**
	 * A broken table refuses a case update and still sends a besluit.
	 *
	 * @return void
	 */
	public function testOwnSendersFailClosed(): void {
		$this->fx->table->failReads = true;
		$registry = $this->fx->registry();

		$update = $registry->decideForSend('email', 'case-update', [['address' => 'jan@example.org']]);
		$besluit = $registry->decideForSend('email', 'besluit', [['address' => 'jan@example.org']]);

		$this->assertSame('authority-unavailable', $update['jan@example.org']['code']);
		$this->assertFalse($update['jan@example.org']['send']);
		$this->assertTrue($besluit['jan@example.org']['send']);

	}//end testOwnSendersFailClosed()

	/**
	 * The rollback flag turns the check off in integriq's own senders.
	 *
	 * @return void
	 */
	public function testTheRollbackFlagTurnsTheCheckOff(): void {
		$registry = $this->fx->registry();
		$registry->add('jan@example.org');
		$this->fx->config[OptOutRegistry::CONFIG_AUTHORITY] = 'false';

		$this->assertFalse($registry->isAuthorityEnabled());
		$this->assertTrue($registry->decideForSend('email', 'service', [['address' => 'jan@example.org']])['jan@example.org']['send']);

	}//end testTheRollbackFlagTurnsTheCheckOff()

	/**
	 * A STOP keyword becomes one opted-out channel row and one change entry from pipelinq.
	 *
	 * @spec openspec/specs/outbound-opt-out-authority/spec.md#scenario-a-stop-keyword-becomes-a-channel-opt-out
	 *
	 * @return void
	 */
	public function testAStopKeywordBecomesAChannelOptOut(): void {
		$registry = $this->fx->registry();

		$registry->record(['address' => '+31612345678', 'state' => 'opted-out', 'scope' => 'channel', 'channel' => 'sms', 'source' => 'keyword-stop', 'sourceApp' => 'pipelinq']);

		$this->assertSame(1, $this->fx->table->countAll());
		$row = array_values($this->fx->table->rows)[0];
		$this->assertSame(OptOut::STATE_OPTED_OUT, $row->getState());
		$this->assertSame('sms', $row->getChannel());
		$changes = $this->fx->log->ofKind(OptOutLogEntry::KIND_CHANGE);
		$this->assertCount(1, $changes);
		$this->assertSame('pipelinq', $changes[0]->getSourceApp());
		$this->assertSame('opted-out', $changes[0]->detailArray()['state']);
		$sms = $registry->decideMany('sms', 'service', [['address' => '0612345678']], ['sourceApp' => 'pipelinq'])['0612345678'];
		$this->assertFalse($sms['send'], 'the row stops the number on sms');

	}//end testAStopKeywordBecomesAChannelOptOut()

	/**
	 * A probe on an allowed number answers send without minting a link or writing a log row.
	 *
	 * @spec openspec/specs/outbound-opt-out-authority/spec.md#scenario-a-probe-on-an-allowed-address-mints-nothing
	 *
	 * @return void
	 */
	public function testAProbeOnAnAllowedAddressMintsNothing(): void {
		$registry = $this->fx->registry();

		$decision = $registry->decideMany('sms', 'service', [['address' => '+31687654321']], ['sourceApp' => 'pipelinq', 'correlationId' => 'c-probe', 'baseUrl' => 'https://gem.nl/', 'probe' => true])['+31687654321'];

		$this->assertTrue($decision['send']);
		$this->assertNull($decision['unsubscribe']);
		$this->assertSame([], $this->fx->shortLinks->rows, 'no short link is minted');
		$this->assertSame([], $this->fx->log->rows, 'no log row is written');

	}//end testAProbeOnAnAllowedAddressMintsNothing()

}//end class
