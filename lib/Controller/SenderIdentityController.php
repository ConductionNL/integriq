<?php

/**
 * Integriq SenderIdentityController.
 *
 * The identities an organisation sends under, what their domains say about
 * them, the unsubscribe link a recipient follows, and taking a message back
 * before it leaves.
 *
 * @category Controller
 * @package  OCA\Integriq\Controller
 *
 * @author    Conduction Development Team <info@conduction.nl>
 * @copyright 2026 Conduction B.V.
 * @license   EUPL-1.2 https://joinup.ec.europa.eu/collection/eupl/eupl-text-eupl-12
 *
 * SPDX-FileCopyrightText: 2026 Conduction B.V. <info@conduction.nl>
 * SPDX-License-Identifier: EUPL-1.2
 *
 * @link https://www.integriq.nl
 *
 * @spec openspec/changes/archive/2026-11-26-outbound-sender-identity-and-deliverability/specs/outbound-sender-identity/spec.md
 */

declare(strict_types=1);

namespace OCA\Integriq\Controller;

use OCA\Integriq\Outbound\Identity\DomainAlignmentCheckerInterface;
use OCA\Integriq\Outbound\Identity\HeldMessageReleaseInterface;
use OCA\Integriq\Outbound\Identity\HoldQueueInterface;
use OCA\Integriq\Outbound\Identity\OptOutCategoriesInterface;
use OCA\Integriq\Outbound\Identity\OptOutRegistryInterface;
use OCA\Integriq\Outbound\Identity\SenderIdentityServiceInterface;
use OCA\Integriq\Outbound\Identity\UnsubscribeTokenServiceInterface;
use OCA\Integriq\Service\ActionAuthServiceInterface;
use OCP\AppFramework\Controller;
use OCP\AppFramework\Db\DoesNotExistException;
use OCP\AppFramework\Http;
use OCP\AppFramework\Http\Attribute\AnonRateLimit;
use OCP\AppFramework\Http\Attribute\NoAdminRequired;
use OCP\AppFramework\Http\Attribute\NoCSRFRequired;
use OCP\AppFramework\Http\Attribute\PublicPage;
use OCP\AppFramework\Http\JSONResponse;
use OCP\AppFramework\Http\TemplateResponse;
use OCP\IL10N;
use OCP\IRequest;
use OCP\IURLGenerator;
use OCP\IUserSession;
use RuntimeException;

/**
 * Identity, alignment, unsubscribe, withdraw and release endpoints.
 *
 * @SuppressWarnings(PHPMD.CouplingBetweenObjects)
 *
 * @spec openspec/changes/archive/2026-11-26-outbound-sender-identity-and-deliverability/specs/outbound-sender-identity/spec.md
 */
class SenderIdentityController extends Controller {

	/**
	 * The ADR-023 action reading and checking identities is gated by.
	 *
	 * @var string
	 */
	public const ACTION_IDENTITIES = 'outbound.identities';

	/**
	 * The ADR-023 action taking a message back is gated by.
	 *
	 * @var string
	 */
	public const ACTION_WITHDRAW = 'outbound.withdraw';

	/**
	 * The ADR-023 action releasing a message held for review is gated by: the send right.
	 *
	 * @var string
	 */
	public const ACTION_RELEASE = 'outbound.release';

	/**
	 * Constructor.
	 *
	 * @param string $appName The app id.
	 * @param IRequest $request The request.
	 * @param IUserSession $userSession Names the principal.
	 * @param ActionAuthServiceInterface $actionAuth The ADR-023 action gate.
	 * @param SenderIdentityServiceInterface $identities The identities on this instance.
	 * @param DomainAlignmentCheckerInterface $alignment Checks SPF, DKIM and DMARC.
	 * @param UnsubscribeTokenServiceInterface $tokens Mints and verifies unsubscribe tokens.
	 * @param OptOutRegistryInterface $optOuts Holds the opt-outs an unsubscribe adds to.
	 * @param HoldQueueInterface $holdQueue Holds and withdraws a message inside its window.
	 * @param IL10N $l Translations.
	 * @param IURLGenerator $urls Builds the confirmation form's target.
	 * @param HeldMessageReleaseInterface|null $heldRelease Releases a message held for review and sends it;
	 *                                                      without it a release is refused.
	 */
	public function __construct(
		$appName,
		IRequest $request,
		private readonly IUserSession $userSession,
		private readonly ActionAuthServiceInterface $actionAuth,
		private readonly SenderIdentityServiceInterface $identities,
		private readonly DomainAlignmentCheckerInterface $alignment,
		private readonly UnsubscribeTokenServiceInterface $tokens,
		private readonly OptOutRegistryInterface $optOuts,
		private readonly HoldQueueInterface $holdQueue,
		private readonly IL10N $l,
		private readonly IURLGenerator $urls,
		private readonly ?HeldMessageReleaseInterface $heldRelease = null,
	) {
		parent::__construct(appName: $appName, request: $request);

	}//end __construct()

	/**
	 * The identities on this instance, with what their domains say.
	 *
	 * @return JSONResponse The identities.
	 *
	 * @NoAdminRequired
	 * @NoCSRFRequired
	 *
	 * @spec openspec/changes/archive/2026-11-26-outbound-sender-identity-and-deliverability/specs/outbound-sender-identity/spec.md
	 */
	#[NoAdminRequired]
	#[NoCSRFRequired]
	public function index(): JSONResponse {
		$user = $this->userSession->getUser();
		if ($user === null) {
			return new JSONResponse(['error' => $this->l->t('Not authenticated')], Http::STATUS_UNAUTHORIZED);
		}

		$this->actionAuth->requireAction(user: $user, action: self::ACTION_IDENTITIES);

		$identities = [];
		foreach ($this->identities->all() as $entity) {
			$identity = $entity->getObject();
			$identities[] = [
				'id' => (string)$entity->getUuid(),
				'displayName' => (string)($identity['displayName'] ?? ''),
				'address' => (string)($identity['address'] ?? ''),
				'isDefault' => (bool)($identity['isDefault'] ?? false),
				'quotingLevel' => (string)($identity['quotingLevel'] ?? SenderIdentityServiceInterface::QUOTING_LAST),
				'holdWindowSeconds' => (int)($identity['holdWindowSeconds'] ?? 0),
				'alignment' => ($identity['alignment'] ?? null),
				'envelope' => $this->identities->envelopeFor($identity),
			];
		}

		return new JSONResponse(['identities' => $identities]);

	}//end index()

	/**
	 * Check one identity's domain now.
	 *
	 * @param string $id The identity id.
	 *
	 * @return JSONResponse What the domain says, and what to publish where it says nothing.
	 *
	 * @NoAdminRequired
	 *
	 * @spec openspec/changes/archive/2026-11-26-outbound-sender-identity-and-deliverability/specs/outbound-sender-identity/spec.md
	 */
	#[NoAdminRequired]
	public function checkAlignment(string $id): JSONResponse {
		$user = $this->userSession->getUser();
		if ($user === null) {
			return new JSONResponse(['error' => $this->l->t('Not authenticated')], Http::STATUS_UNAUTHORIZED);
		}

		$this->actionAuth->requireAction(user: $user, action: self::ACTION_IDENTITIES);

		try {
			$resolved = $this->identities->resolve($id);
		} catch (RuntimeException $exception) {
			return new JSONResponse(['error' => $exception->getMessage()], Http::STATUS_NOT_FOUND);
		}

		$alignment = $this->alignment->check($resolved['identity']);

		return new JSONResponse(
			['alignment' => $alignment, 'atRisk' => $this->alignment->isAtRisk($alignment)]
		);

	}//end checkAlignment()

	/**
	 * Take a message back before its hold window closes.
	 *
	 * @param string $id The outbound message uuid.
	 *
	 * @return JSONResponse What happened.
	 *
	 * @NoAdminRequired
	 *
	 * @spec openspec/changes/archive/2026-11-26-outbound-sender-identity-and-deliverability/specs/outbound-sender-identity/spec.md
	 */
	#[NoAdminRequired]
	public function withdraw(string $id): JSONResponse {
		$user = $this->userSession->getUser();
		if ($user === null) {
			return new JSONResponse(['error' => $this->l->t('Not authenticated')], Http::STATUS_UNAUTHORIZED);
		}

		$this->actionAuth->requireAction(user: $user, action: self::ACTION_WITHDRAW);

		try {
			$record = $this->holdQueue->withdraw($id, $user->getUID());
		} catch (RuntimeException $exception) {
			// The window has closed. Saying so is the honest answer: nothing
			// can be recalled once a message has left.
			return new JSONResponse(['error' => $exception->getMessage()], Http::STATUS_CONFLICT);
		}

		return new JSONResponse(['id' => (string)$record->getUuid(), 'status' => 'withdrawn']);

	}//end withdraw()

	/**
	 * Release a message a send check held for review, and send it.
	 *
	 * @param string $id The outbound message uuid.
	 *
	 * @return JSONResponse The release and the send's outcome; 409 when the message is not held for review.
	 *
	 * @NoAdminRequired
	 *
	 * @spec openspec/changes/archive/2026-11-26-outbound-sender-identity-and-deliverability/specs/outbound-sender-identity/spec.md#requirement-req-osi-010-a-message-that-fails-a-send-check-is-held-for-review
	 */
	#[NoAdminRequired]
	public function release(string $id): JSONResponse {
		$user = $this->userSession->getUser();
		if ($user === null) {
			return new JSONResponse(['error' => $this->l->t('Not authenticated')], Http::STATUS_UNAUTHORIZED);
		}

		$this->actionAuth->requireAction(user: $user, action: self::ACTION_RELEASE);

		if ($this->heldRelease === null) {
			return new JSONResponse(['error' => $this->l->t('Releasing a held message is not available.')], Http::STATUS_SERVICE_UNAVAILABLE);
		}

		try {
			$result = $this->heldRelease->release($id, $user->getUID());
		} catch (DoesNotExistException) {
			return new JSONResponse(['error' => $this->l->t('No such message.')], Http::STATUS_NOT_FOUND);
		} catch (RuntimeException $exception) {
			return new JSONResponse(['error' => $exception->getMessage()], Http::STATUS_CONFLICT);
		}

		return new JSONResponse($result);

	}//end release()

	/**
	 * Show what the link in a message stops, and ask to confirm.
	 *
	 * GET changes nothing (RFC 8058): mail scanners fetch links before a
	 * person does, so a GET that wrote would unsubscribe people who never
	 * clicked. No login, no account: the person following this link usually
	 * has neither.
	 *
	 * @param string $token The signed token from the link.
	 *
	 * @return TemplateResponse The confirmation page: 200 to confirm, 410 when the
	 *         link expired, 400 when it does not verify.
	 *
	 * @PublicPage
	 * @NoCSRFRequired
	 *
	 * @spec openspec/changes/archive/2026-10-07-opt-out-before-send/specs/outbound-opt-out-authority/spec.md#requirement-the-unsubscribe-link-fits-the-channel-and-changes-nothing-on-get-req-ooa-006
	 */
	#[PublicPage]
	#[NoCSRFRequired]
	#[AnonRateLimit(limit: 60, period: 60)]
	public function unsubscribe(string $token): TemplateResponse {
		$claim = $this->tokens->inspect($token);
		$refusal = $this->refusalFor(claim: $claim);
		if ($refusal !== null) {
			return $refusal;
		}

		return $this->confirmPage(token: $token, claim: $claim);

	}//end unsubscribe()

	/**
	 * Resolve a short SMS link to its token and show the same confirmation.
	 *
	 * @param string $shortToken The ten-character id from the SMS. It is the capability: random,
	 *                           and it resolves only to a token whose signature is checked next.
	 *
	 * @return TemplateResponse The confirmation page, or 400 when the id is unknown or expired.
	 *
	 * @PublicPage
	 * @NoCSRFRequired
	 *
	 * @spec openspec/changes/archive/2026-10-07-opt-out-before-send/specs/outbound-opt-out-authority/spec.md#requirement-the-unsubscribe-link-fits-the-channel-and-changes-nothing-on-get-req-ooa-006
	 */
	#[PublicPage]
	#[NoCSRFRequired]
	#[AnonRateLimit(limit: 60, period: 60)]
	public function shortLink(string $shortToken): TemplateResponse {
		$token = $this->tokens->resolveShort($shortToken);
		if ($token === null) {
			return $this->unsubscribePage(
				state: 'invalid',
				message: $this->l->t('This link is not valid. Nothing was changed.'),
				status: Http::STATUS_BAD_REQUEST
			);
		}

		return $this->unsubscribe(token: $token);

	}//end shortLink()

	/**
	 * Write the opt-out the link stands for. The page's button and a mail
	 * provider's one-click POST (`List-Unsubscribe=One-Click`) both land here.
	 *
	 * The opt-out goes into integriq's own table after the signature is
	 * verified; OpenRegister is not touched (ADR-099 section 9 keeps
	 * runAsSystem() off request paths). Answers 200 with no redirect, as RFC
	 * 8058 asks. `choice=all` stops everything that is not statutory.
	 *
	 * @param string $token The signed token from the link.
	 * @param string $choice `this` (what the link names) or `all`.
	 *
	 * @return TemplateResponse 200 when stopped, 410 when the link expired, 400 when it does not verify.
	 *
	 * @PublicPage
	 * @NoCSRFRequired
	 *
	 * @spec openspec/changes/archive/2026-10-07-opt-out-before-send/specs/outbound-opt-out-authority/spec.md#requirement-the-unsubscribe-link-fits-the-channel-and-changes-nothing-on-get-req-ooa-006
	 */
	#[PublicPage]
	#[NoCSRFRequired]
	#[AnonRateLimit(limit: 60, period: 60)]
	public function unsubscribeConfirm(string $token, string $choice = 'this'): TemplateResponse {
		$claim = $this->tokens->inspect($token);
		$refusal = $this->refusalFor(claim: $claim);
		if ($refusal !== null) {
			return $refusal;
		}

		$source = $this->unsubscribeSource(claim: $claim);
		if ($choice === 'all') {
			return $this->stopEverything(claim: $claim, source: $source);
		}

		$this->stopWhatTheLinkNames(claim: $claim, source: $source);

		return $this->unsubscribePage(
			state: 'stopped',
			message: $this->describe(claim: $claim) . ' ' . $this->l->t('Statutory notices, such as a besluit, are still sent.'),
			status: Http::STATUS_OK
		);

	}//end unsubscribeConfirm()

	/**
	 * Where an unsubscribe came from: a one-click POST, an old-format link, or a link.
	 *
	 * @param array<string,mixed> $claim The verified token claim.
	 *
	 * @return string The opt-out's source.
	 *
	 * @spec openspec/changes/archive/2026-10-07-opt-out-before-send/specs/outbound-opt-out-authority/spec.md#requirement-the-unsubscribe-link-fits-the-channel-and-changes-nothing-on-get-req-ooa-006
	 */
	private function unsubscribeSource(array $claim): string {
		if ((string)$this->request->getParam('List-Unsubscribe', '') === 'One-Click') {
			return 'one-click';
		}

		if ($claim['format'] === 'v1') {
			return 'unsubscribe-link-v1';
		}

		return 'unsubscribe-link';

	}//end unsubscribeSource()

	/**
	 * Stop everything that is not statutory for the link's address.
	 *
	 * @param array<string,mixed> $claim  The verified token claim.
	 * @param string              $source Where the unsubscribe came from.
	 *
	 * @return TemplateResponse The confirmation page.
	 *
	 * @spec openspec/changes/archive/2026-10-07-opt-out-before-send/specs/outbound-opt-out-authority/spec.md#requirement-the-unsubscribe-link-fits-the-channel-and-changes-nothing-on-get-req-ooa-006
	 */
	private function stopEverything(array $claim, string $source): TemplateResponse {
		$this->optOuts->record(
			[
				'address' => $claim['address'],
				'state' => 'opted-out',
				'scope' => OptOutRegistryInterface::SCOPE_INSTANCE,
				'purpose' => OptOutCategoriesInterface::PURPOSE_ALL,
				'source' => $source,
				'sourceApp' => 'integriq',
			]
		);

		return $this->unsubscribePage(
			state: 'stopped',
			message: $this->l->t('Done. You will no longer receive messages from us, except statutory notices such as a besluit.'),
			status: Http::STATUS_OK
		);

	}//end stopEverything()

	/**
	 * Stop what the link names: its case for an older link, its scope, channel,
	 * reference and purpose for a v3 link.
	 *
	 * @param array<string,mixed> $claim  The verified token claim.
	 * @param string              $source Where the unsubscribe came from.
	 *
	 * @return void
	 *
	 * @spec openspec/changes/archive/2026-10-07-opt-out-before-send/specs/outbound-opt-out-authority/spec.md#requirement-the-unsubscribe-link-fits-the-channel-and-changes-nothing-on-get-req-ooa-006
	 */
	private function stopWhatTheLinkNames(array $claim, string $source): void {
		if ($claim['format'] !== UnsubscribeTokenServiceInterface::PREFIX_V3) {
			$this->optOuts->add($claim['address'], OptOutRegistryInterface::SCOPE_CASE, $claim['caseRef'], $source);
			return;
		}

		$this->optOuts->record(
			[
				'address' => $claim['address'],
				'state' => 'opted-out',
				'scope' => $claim['scope'],
				'channel' => $claim['channel'],
				'ref' => $claim['ref'],
				'purpose' => $claim['purpose'],
				'source' => $source,
				'sourceApp' => 'integriq',
			]
		);

	}//end stopWhatTheLinkNames()

	/**
	 * The decision log: suppressions, overrides, changes and allowed counts.
	 *
	 * Administrators only: no NoAdminRequired, so Nextcloud refuses everyone
	 * else before this runs.
	 *
	 * @param int    $limit         At most this many rows (1 to 500).
	 * @param int    $offset        Skip this many.
	 * @param string $correlationId Only this correlation id, when given.
	 *
	 * @return JSONResponse `{results}`.
	 *
	 * @NoCSRFRequired
	 *
	 * @spec openspec/changes/archive/2026-10-07-opt-out-before-send/specs/outbound-opt-out-authority/spec.md#requirement-suppressions-and-overrides-are-logged-req-ooa-007
	 */
	#[NoCSRFRequired]
	public function optOutLog(int $limit = 50, int $offset = 0, string $correlationId = ''): JSONResponse {
		return new JSONResponse($this->optOuts->logPage(limit: $limit, offset: $offset, correlationId: $correlationId));

	}//end optOutLog()

	/**
	 * The page for a link that is expired or does not verify, or null.
	 *
	 * @param array<string,string> $claim What the token says.
	 *
	 * @return TemplateResponse|null The page, or null when the link is usable.
	 */
	private function refusalFor(array $claim): ?TemplateResponse {
		if ($claim['status'] === UnsubscribeTokenServiceInterface::STATUS_EXPIRED) {
			return $this->unsubscribePage(
				state: 'expired',
				message: $this->l->t('This link has expired. Nothing was changed. Use the link in a more recent message.'),
				status: Http::STATUS_GONE
			);
		}

		if ($claim['status'] !== UnsubscribeTokenServiceInterface::STATUS_VALID || $claim['address'] === '') {
			return $this->unsubscribePage(
				state: 'invalid',
				message: $this->l->t('This link is not valid. Nothing was changed.'),
				status: Http::STATUS_BAD_REQUEST
			);
		}

		return null;

	}//end refusalFor()

	/**
	 * What a link stops, in the reader's language.
	 *
	 * @param array<string,string> $claim What the token says.
	 *
	 * @return string The sentence.
	 */
	private function describe(array $claim): string {
		if ($claim['purpose'] === OptOutCategoriesInterface::PURPOSE_MARKETING) {
			if ($claim['scope'] === OptOutRegistryInterface::SCOPE_CHANNEL) {
				return $this->l->t(
					'You will no longer receive newsletters and campaigns by %s. Other messages, such as appointment reminders, still arrive.',
					[$claim['channel']]
				);
			}

			return $this->l->t('You will no longer receive newsletters and campaigns from us. Other messages, such as appointment reminders, still arrive.');
		}

		return match ($claim['scope']) {
			OptOutRegistryInterface::SCOPE_CHANNEL => $this->l->t('You will no longer receive these messages by %s.', [$claim['channel']]),
			OptOutRegistryInterface::SCOPE_LIST => $this->l->t('You will no longer receive messages from this list.'),
			OptOutRegistryInterface::SCOPE_INSTANCE => $this->l->t('You will no longer receive messages from us.'),
			default => $this->l->t('You will no longer receive updates about this case.'),
		};

	}//end describe()

	/**
	 * The confirmation page: what stops, a button, and nothing written yet.
	 *
	 * @param string $token The token.
	 * @param array<string,string> $claim What the token says.
	 *
	 * @return TemplateResponse The page.
	 */
	private function confirmPage(string $token, array $claim): TemplateResponse {
		$response = $this->unsubscribePage(
			state: 'confirm',
			message: $this->describe(claim: $claim) . ' ' . $this->l->t('Statutory notices, such as a besluit, are still sent. Nothing has changed yet.'),
			status: Http::STATUS_OK
		);
		$params = $response->getParams();
		$params['action'] = $this->urls->linkToRoute('integriq.senderIdentity.unsubscribeConfirm', ['token' => $token]);
		// Offer to stop everything unless this link already does.
		$params['offerAll'] = ($claim['scope'] !== OptOutRegistryInterface::SCOPE_INSTANCE || $claim['purpose'] !== OptOutCategoriesInterface::PURPOSE_ALL);
		$response->setParams($params);

		return $response;

	}//end confirmPage()

	/**
	 * The opt-outs on this instance, newest first, from integriq's table.
	 *
	 * Administrators only: no NoAdminRequired, so Nextcloud refuses everyone
	 * else before this runs.
	 *
	 * @param int $limit  At most this many rows (1 to 500).
	 * @param int $offset Skip this many.
	 *
	 * @return JSONResponse `{results, total}`.
	 *
	 * @NoCSRFRequired
	 *
	 * @spec openspec/specs/outbound-sender-identity/spec.md
	 */
	#[NoCSRFRequired]
	public function optOuts(int $limit = 50, int $offset = 0): JSONResponse {
		return new JSONResponse($this->optOuts->page(limit: $limit, offset: $offset));

	}//end optOuts()

	/**
	 * The guest page after following a link.
	 *
	 * @param string $state   `confirm`, `stopped`, `expired` or `invalid`.
	 * @param string $message What happened, in the reader's language.
	 * @param int    $status  The HTTP status.
	 *
	 * @return TemplateResponse The page.
	 */
	private function unsubscribePage(string $state, string $message, int $status): TemplateResponse {
		$response = new TemplateResponse(
			$this->appName,
			'unsubscribe',
			[
				'state' => $state,
				'stopped' => ($state === 'stopped'),
				'message' => $message,
				'l10n' => $this->l,
			],
			TemplateResponse::RENDER_AS_GUEST
		);
		$response->setStatus($status);

		return $response;

	}//end unsubscribePage()

}//end class
