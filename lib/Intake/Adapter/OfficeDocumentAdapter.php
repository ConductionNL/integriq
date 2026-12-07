<?php

/**
 * Integriq OfficeDocumentAdapter.
 *
 * A Word or Excel document a person sends from the Integriq task pane in the
 * Office application. It becomes an intake message like any other channel's:
 * the routing rules decide which case type it opens, by its title or by the
 * application it came from, and a document no rule matches is held in the
 * intake queue with its file. The document itself is the message's one
 * attachment, so the case it opens carries it.
 *
 * @category Intake
 * @package  OCA\Integriq\Intake\Adapter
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
 * @spec openspec/changes/office-document-intake-pane/specs/intake-channels/spec.md
 */

declare(strict_types=1);

namespace OCA\Integriq\Intake\Adapter;

use OCA\Integriq\Exception\IntakeChannelException;
use OCA\Integriq\Intake\ChannelCapabilities;
use OCA\Integriq\Intake\InboundMessage;
use OCA\Integriq\Intake\IntakeChannelAdapterInterface;
use OCA\Integriq\Intake\ReplyResult;
use OCP\IUser;

/**
 * Receives Word and Excel documents sent from the Office task pane.
 *
 * @SuppressWarnings(PHPMD.StaticAccess) IntakePayloadReader and ReplyResult are the
 * stateless readers and named constructors every channel adapter shares.
 *
 * @spec openspec/changes/office-document-intake-pane/specs/intake-channels/spec.md#requirement-a-word-or-excel-user-sends-the-open-document-to-intake-from-a-task-pane-req-odi-001
 */
class OfficeDocumentAdapter implements IntakeChannelAdapterInterface {

	/**
	 * The channel id.
	 *
	 * @var string
	 */
	public const CHANNEL_ID = 'office-document';

	/**
	 * The Office applications the pane runs in, as the payload names them.
	 *
	 * @var array<int,string>
	 */
	public const HOSTS = ['word', 'excel'];

	/**
	 * The channel id this adapter answers to.
	 *
	 * @return string The channel id.
	 *
	 * @spec openspec/changes/office-document-intake-pane/specs/intake-channels/spec.md#requirement-a-word-or-excel-user-sends-the-open-document-to-intake-from-a-task-pane-req-odi-001
	 */
	public function getChannelId(): string {
		return self::CHANNEL_ID;

	}//end getChannelId()

	/**
	 * What this channel can do.
	 *
	 * A rule reads `fields.title` (the document's title, also the message
	 * text), `fields.host` (`word` or `excel`) and `fields.fileName`.
	 *
	 * @return ChannelCapabilities The capabilities.
	 *
	 * @spec openspec/changes/office-document-intake-pane/specs/intake-channels/spec.md#requirement-a-word-or-excel-user-sends-the-open-document-to-intake-from-a-task-pane-req-odi-001
	 */
	public function describe(): ChannelCapabilities {
		return new ChannelCapabilities(
			channelId: self::CHANNEL_ID,
			label: 'Word or Excel document',
			canReply: false,
			supportsLocation: false,
			supportsMedia: false,
			fields: ['title', 'host', 'fileName']);

	}//end describe()

	/**
	 * Normalise one sent document.
	 *
	 * @param array<string,mixed> $payload `documentId`, `title`, `host`, `fileName`, `mime`,
	 *                                     `contentBase64` and the `sender` (`id`, `name`, `address`).
	 *
	 * @return InboundMessage The normalised message, the document as its one attachment.
	 *
	 * @throws IntakeChannelException When the payload names no id, no known application or carries no file.
	 *
	 * @spec openspec/changes/office-document-intake-pane/specs/intake-channels/spec.md#requirement-a-word-or-excel-user-sends-the-open-document-to-intake-from-a-task-pane-req-odi-001
	 */
	public function receive(array $payload): InboundMessage {
		$documentId = trim((string)($payload['documentId'] ?? ''));
		$host = strtolower(trim((string)($payload['host'] ?? '')));
		$content = (string)base64_decode((string)($payload['contentBase64'] ?? ''), true);
		if ($documentId === '' || in_array($host, self::HOSTS, true) === false || $content === '') {
			throw new IntakeChannelException(
				message: 'An "' . self::CHANNEL_ID . '" payload must carry a documentId, a host (word or excel) and the file.'
			);
		}

		$fileName = self::fileName(payload: $payload, host: $host);
		$title = trim((string)($payload['title'] ?? ''));
		if ($title === '') {
			$title = (string)pathinfo($fileName, PATHINFO_FILENAME);
		}

		$sender = IntakePayloadReader::mapOrEmpty(value: ($payload['sender'] ?? []));

		return new InboundMessage(
			channelId: self::CHANNEL_ID,
			externalId: $documentId,
			correspondent: [
				'id' => (string)($sender['id'] ?? ''),
				'name' => (string)($sender['name'] ?? ''),
				'address' => (string)($sender['address'] ?? ''),
				'phone' => '',
			],
			text: $title,
			attachments: [
				[
					'name' => $fileName,
					'mime' => self::mime(payload: $payload, host: $host),
					'size' => strlen($content),
					'content' => $content,
				],
			],
			location: null,
			media: [],
			rawPayload: [
				'documentId' => $documentId,
				'title' => $title,
				'host' => $host,
				'fileName' => $fileName,
			],
			receivedAt: IntakePayloadReader::optionalString(value: ($payload['sentAt'] ?? null)),
			fields: [
				'title' => $title,
				'host' => $host,
				'fileName' => $fileName,
			]);

	}//end receive()

	/**
	 * The message for one document a signed-in person sent from the pane.
	 *
	 * The same person sending the same bytes again is the same message
	 * (design D2), so the case app answers the case the first send opened.
	 *
	 * @param IUser                $user     The sender.
	 * @param array<string,string> $document `raw` (the bytes), `title`, `host`, `fileName` and `mime`.
	 *
	 * @return InboundMessage The normalised message.
	 *
	 * @throws IntakeChannelException When the document names no known application or carries no bytes.
	 *
	 * @spec openspec/changes/office-document-intake-pane/specs/intake-channels/spec.md#requirement-a-word-or-excel-user-sends-the-open-document-to-intake-from-a-task-pane-req-odi-001
	 */
	public function fromDocument(IUser $user, array $document): InboundMessage {
		$raw = (string)($document['raw'] ?? '');

		return $this->receive(
			payload: [
				'documentId' => hash('sha256', $user->getUID() . "\n" . $raw),
				'title' => trim((string)($document['title'] ?? '')),
				'host' => (string)($document['host'] ?? ''),
				'fileName' => (string)($document['fileName'] ?? ''),
				'mime' => (string)($document['mime'] ?? ''),
				'contentBase64' => base64_encode($raw),
				'sender' => [
					'id' => $user->getUID(),
					'name' => $user->getDisplayName(),
					'address' => (string)$user->getEMailAddress(),
				],
			]
		);

	}//end fromDocument()

	/**
	 * A document sent from Office carries no reply leg.
	 *
	 * @param InboundMessage $message The message being replied to.
	 * @param string         $text    The reply text.
	 *
	 * @return ReplyResult Always unsupported.
	 *
	 * @spec openspec/changes/office-document-intake-pane/specs/intake-channels/spec.md#requirement-a-word-or-excel-user-sends-the-open-document-to-intake-from-a-task-pane-req-odi-001
	 */
	public function reply(InboundMessage $message, string $text): ReplyResult {
		return ReplyResult::unsupported(
			self::CHANNEL_ID,
			'A document sent from Word or Excel is one way; answer the person on the case.'
		);

	}//end reply()

	/**
	 * The file's name: the one sent, stripped of any path, else the title with the host's extension.
	 *
	 * @param array<string,mixed> $payload The payload.
	 * @param string              $host    `word` or `excel`.
	 *
	 * @return string The file name.
	 */
	private static function fileName(array $payload, string $host): string {
		$name = basename(str_replace('\\', '/', trim((string)($payload['fileName'] ?? ''))));
		if ($name !== '' && $name !== '.' && $name !== '..') {
			return $name;
		}

		$title = trim((string)($payload['title'] ?? ''));
		if ($title === '') {
			$title = 'document';
		}

		$extension = 'docx';
		if ($host === 'excel') {
			$extension = 'xlsx';
		}

		return $title . '.' . $extension;

	}//end fileName()

	/**
	 * The file's media type: the one sent, else the Open XML type of the host.
	 *
	 * @param array<string,mixed> $payload The payload.
	 * @param string              $host    `word` or `excel`.
	 *
	 * @return string The media type.
	 */
	private static function mime(array $payload, string $host): string {
		$mime = trim((string)($payload['mime'] ?? ''));
		if ($mime !== '') {
			return $mime;
		}

		if ($host === 'excel') {
			return 'application/vnd.openxmlformats-officedocument.spreadsheetml.sheet';
		}

		return 'application/vnd.openxmlformats-officedocument.wordprocessingml.document';

	}//end mime()
}//end class
