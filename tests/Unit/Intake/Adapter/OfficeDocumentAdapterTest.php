<?php

/**
 * OfficeDocumentAdapter: a Word or Excel document sent from the task pane is
 * an intake message whose text and `fields.title` are the document's title and
 * whose one attachment is the document; a payload without an id, a known
 * application or a file is refused (office-document-intake-pane, REQ-ODI-001).
 *
 * SPDX-FileCopyrightText: 2026 Conduction B.V. <info@conduction.nl>
 * SPDX-License-Identifier: EUPL-1.2
 *
 * @spec openspec/changes/office-document-intake-pane/specs/intake-channels/spec.md#requirement-a-word-or-excel-user-sends-the-open-document-to-intake-from-a-task-pane-req-odi-001
 */

declare(strict_types=1);

namespace OCA\Integriq\Tests\Unit\Intake\Adapter;

use OCA\Integriq\Exception\IntakeChannelException;
use OCA\Integriq\Intake\Adapter\OfficeDocumentAdapter;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

final class OfficeDocumentAdapterTest extends TestCase {

	/**
	 * A payload as the controller builds it.
	 *
	 * @param array<string,mixed> $overrides Values to replace.
	 *
	 * @return array<string,mixed>
	 */
	private static function payload(array $overrides = []): array {
		return array_merge(
			[
				'documentId' => 'doc-1',
				'title' => 'Aanvraag dakkapel',
				'host' => 'word',
				'fileName' => 'Aanvraag dakkapel.docx',
				'mime' => '',
				'contentBase64' => base64_encode('PK-docx-bytes'),
				'sender' => ['id' => 'handler1', 'name' => 'Hanna Handler', 'address' => 'hanna@example.org'],
			],
			$overrides
		);
	}

	public function testTheDocumentIsTheMessagesAttachmentAndItsTitleTheText(): void {
		$message = (new OfficeDocumentAdapter())->receive(payload: self::payload());

		$this->assertSame('office-document', $message->getChannelId());
		$this->assertSame('doc-1', $message->getExternalId());
		$this->assertSame('Aanvraag dakkapel', $message->getText());
		$this->assertSame(['title' => 'Aanvraag dakkapel', 'host' => 'word', 'fileName' => 'Aanvraag dakkapel.docx'], $message->getFields());
		$this->assertSame(
			[
				[
					'name' => 'Aanvraag dakkapel.docx',
					'mime' => 'application/vnd.openxmlformats-officedocument.wordprocessingml.document',
					'size' => 13,
					'content' => 'PK-docx-bytes',
				],
			],
			$message->getAttachments()
		);
		$this->assertSame('handler1', $message->getCorrespondent()['id']);
		$this->assertSame('hanna@example.org', $message->getCorrespondent()['address']);
	}

	public function testTheStoredMessageCarriesNoBytes(): void {
		$object = (new OfficeDocumentAdapter())->receive(payload: self::payload())->toObject();

		$this->assertArrayNotHasKey('contentBase64', $object['rawPayload']);
		$this->assertSame([['name' => 'Aanvraag dakkapel.docx', 'mime' => 'application/vnd.openxmlformats-officedocument.wordprocessingml.document', 'size' => 13]], $object['attachments']);
	}

	public function testAnExcelWorkbookWithoutANameIsNamedAfterItsTitle(): void {
		$message = (new OfficeDocumentAdapter())->receive(payload: self::payload(['host' => 'Excel', 'fileName' => '', 'title' => 'Begroting 2027']));

		$file = $message->getAttachments()[0];
		$this->assertSame('Begroting 2027.xlsx', $file['name']);
		$this->assertSame('application/vnd.openxmlformats-officedocument.spreadsheetml.sheet', $file['mime']);
		$this->assertSame('excel', $message->getFields()['host']);
	}

	public function testWithoutATitleTheFileNameIsTheTitleAndAPathIsDropped(): void {
		$message = (new OfficeDocumentAdapter())->receive(payload: self::payload(['title' => ' ', 'fileName' => 'C:\\Users\\h\\Aanvraag kap.docx']));

		$this->assertSame('Aanvraag kap', $message->getText());
		$this->assertSame('Aanvraag kap.docx', $message->getAttachments()[0]['name']);
	}

	/**
	 * Payloads the channel refuses.
	 *
	 * @return array<string,array{0:array<string,mixed>}>
	 */
	public static function refused(): array {
		return [
			'no id' => [['documentId' => '']],
			'another application' => [['host' => 'powerpoint']],
			'no file' => [['contentBase64' => '']],
			'not base64' => [['contentBase64' => '%%%']],
		];
	}

	/**
	 * @param array<string,mixed> $overrides What makes the payload unusable.
	 */
	#[DataProvider('refused')]
	public function testAnUnusablePayloadIsRefused(array $overrides): void {
		$this->expectException(IntakeChannelException::class);

		(new OfficeDocumentAdapter())->receive(payload: self::payload($overrides));
	}

	public function testTheChannelHasNoReplyLeg(): void {
		$adapter = new OfficeDocumentAdapter();
		$result = $adapter->reply(message: $adapter->receive(payload: self::payload()), text: 'Dank');

		$this->assertFalse($adapter->describe()->canReply());
		$this->assertSame('office-document', $adapter->describe()->getChannelId());
		$this->assertSame(['title', 'host', 'fileName'], $adapter->describe()->getFields());
		$this->assertFalse($result->isSent());
	}

	public function testWithoutANameOrTitleTheFileIsCalledDocumentAndASentTypeIsKept(): void {
		$adapter = new OfficeDocumentAdapter();
		$message = $adapter->receive(payload: self::payload(['title' => '', 'fileName' => '', 'mime' => 'application/msword']));

		$this->assertSame('office-document', $adapter->getChannelId());
		$this->assertSame('document.docx', $message->getAttachments()[0]['name']);
		$this->assertSame('application/msword', $message->getAttachments()[0]['mime']);
	}
}
