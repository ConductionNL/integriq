<?php

/**
 * OfficeAddinController: the Word and Excel manifest is a TaskPaneApp for the
 * Document and Workbook hosts pointing at this instance's pane, the pane is
 * framed by the Office hosts only, and a sent document is routed as an
 * `office-document` message by the person who may send it
 * (office-document-intake-pane, REQ-ODI-001).
 *
 * SPDX-FileCopyrightText: 2026 Conduction B.V. <info@conduction.nl>
 * SPDX-License-Identifier: EUPL-1.2
 *
 * @spec openspec/changes/office-document-intake-pane/specs/intake-channels/spec.md#requirement-a-word-or-excel-user-sends-the-open-document-to-intake-from-a-task-pane-req-odi-001
 */

declare(strict_types=1);

namespace OCA\Integriq\Tests\Unit\Controller;

use OCA\Integriq\Controller\OfficeAddinController;
use OCA\Integriq\Controller\OfficeIntakeController;
use OCA\Integriq\Intake\Adapter\OfficeDocumentAdapter;
use OCA\Integriq\Intake\InboundMessage;
use OCA\Integriq\Intake\IntakeRoutingServiceInterface;
use OCA\Integriq\Intake\OfficeDocumentIntake;
use OCA\Integriq\Service\ActionAuthServiceInterface;
use OCA\Integriq\Service\Mail\OutlookAddinManifest;
use OCA\OpenRegister\Db\ObjectEntity;
use OCP\AppFramework\Http;
use OCP\IConfig;
use OCP\IL10N;
use OCP\IRequest;
use OCP\IURLGenerator;
use OCP\IUser;
use OCP\IUserSession;
use PHPUnit\Framework\TestCase;

final class OfficeAddinControllerTest extends TestCase {

	/**
	 * The message the controller handed to routing, if any.
	 *
	 * @var InboundMessage|null
	 */
	private ?InboundMessage $routed = null;

	/**
	 * The temporary upload, removed after each test.
	 *
	 * @var string|null
	 */
	private ?string $tmp = null;

	protected function tearDown(): void {
		if ($this->tmp !== null && is_file($this->tmp) === true) {
			unlink($this->tmp);
		}
	}

	/**
	 * A controller over stand-ins.
	 *
	 * @param array<string,mixed> $options `params`, `upload` (bytes or null), `signedIn`,
	 *                                     `allowed`, `instanceId`, `answer` (the stored message).
	 *
	 * @return OfficeAddinController
	 */
	private function controller(array $options = []): OfficeAddinController {
		return new OfficeAddinController(
			request: $this->createMock(IRequest::class),
			config: $this->config(instanceId: (string)($options['instanceId'] ?? 'oc1abc')),
			urlGenerator: $this->urls(),
			l: $this->l10n(),
		);
	}

	/**
	 * The intake controller over stand-ins.
	 *
	 * @param array<string,mixed> $options `params`, `upload` (bytes or null), `signedIn`,
	 *                                     `allowed`, `answer` (the stored message).
	 *
	 * @return OfficeIntakeController
	 */
	private function intake(array $options = []): OfficeIntakeController {
		$params = ($options['params'] ?? ['title' => 'Aanvraag dakkapel', 'host' => 'word']);
		$request = $this->createMock(IRequest::class);
		$request->method('getParam')->willReturnCallback(
			static fn (string $key, $default = null) => $params[$key] ?? $default
		);
		$upload = null;
		if (array_key_exists('upload', $options) === false || $options['upload'] !== null) {
			$this->tmp = (string)tempnam(sys_get_temp_dir(), 'odi');
			file_put_contents($this->tmp, (string)($options['upload'] ?? 'PK-docx-bytes'));
			$upload = ['name' => 'Aanvraag dakkapel.docx', 'type' => '', 'tmp_name' => $this->tmp, 'size' => 13];
		}
		$request->method('getUploadedFile')->willReturn($upload);

		$user = $this->createMock(IUser::class);
		$user->method('getUID')->willReturn('handler1');
		$user->method('getDisplayName')->willReturn('Hanna Handler');
		$user->method('getEMailAddress')->willReturn('hanna@example.org');
		$session = $this->createMock(IUserSession::class);
		$session->method('getUser')->willReturn(($options['signedIn'] ?? true) === true ? $user : null);

		$auth = $this->createMock(ActionAuthServiceInterface::class);
		$auth->method('can')->willReturnCallback(
			fn (IUser $who, string $action): bool => $action === 'intake.document' && ($options['allowed'] ?? true) === true
		);

		$routing = $this->createMock(IntakeRoutingServiceInterface::class);
		$routing->method('route')->willReturnCallback(
			function (InboundMessage $message) use ($options): ObjectEntity {
				$this->routed = $message;
				$entity = new ObjectEntity();
				$entity->setUuid('msg-1');
				$entity->setObject(($options['answer'] ?? ['status' => 'routed', 'targetSchema' => 'case', 'targetRef' => 'case-9', 'reason' => '']));

				return $entity;
			}
		);

		return new OfficeIntakeController(
			request: $request,
			userSession: $session,
			actionAuth: $auth,
			intake: new OfficeDocumentIntake(adapter: new OfficeDocumentAdapter(), routing: $routing),
			l: $this->l10n(),
		);
	}

	/**
	 * The system config of an instance.
	 *
	 * @param string $instanceId The instance id.
	 *
	 * @return IConfig
	 */
	private function config(string $instanceId): IConfig {
		$config = $this->createMock(IConfig::class);
		$config->method('getSystemValueString')->willReturnCallback(
			static fn (string $key, string $default = ''): string => $key === 'instanceid' ? $instanceId : $default
		);

		return $config;
	}

	/**
	 * A URL generator for https://cloud.example.org.
	 *
	 * @return IURLGenerator
	 */
	private function urls(): IURLGenerator {
		$urls = $this->createMock(IURLGenerator::class);
		$urls->method('linkToRouteAbsolute')->willReturnCallback(
			static fn (string $route): string => $route === 'integriq.officeAddin.pane'
				? 'https://cloud.example.org/index.php/apps/integriq/office/pane'
				: 'https://cloud.example.org/unexpected'
		);
		$urls->method('getAbsoluteURL')->willReturnCallback(
			static fn (string $path): string => 'https://cloud.example.org' . $path
		);
		$urls->method('imagePath')->willReturnCallback(
			static fn (string $app, string $image): string => '/custom_apps/' . $app . '/img/' . $image
		);

		return $urls;
	}

	/**
	 * Translations that return the source text.
	 *
	 * @return IL10N
	 */
	private function l10n(): IL10N {
		$l = $this->createMock(IL10N::class);
		$l->method('t')->willReturnCallback(
			static fn (string $text, array $parameters = []): string => vsprintf($text, $parameters)
		);

		return $l;
	}

	/**
	 * The manifest XML, parsed.
	 *
	 * @param OfficeAddinController $controller The controller.
	 *
	 * @return \SimpleXMLElement
	 */
	private function manifest(OfficeAddinController $controller): \SimpleXMLElement {
		$xml = simplexml_load_string($controller->manifest()->render());
		$this->assertNotFalse($xml);
		$xml->registerXPathNamespace('o', OutlookAddinManifest::MANIFEST_NS);
		$xml->registerXPathNamespace('xsi', 'http://www.w3.org/2001/XMLSchema-instance');

		return $xml;
	}

	public function testTheManifestIsATaskPaneForWordAndExcelOnThisInstance(): void {
		$xml = $this->manifest($this->controller());

		$this->assertSame('TaskPaneApp', (string)$xml->attributes('http://www.w3.org/2001/XMLSchema-instance')['type']);
		$hosts = array_map(static fn ($host): string => (string)$host['Name'], $xml->xpath('//o:Hosts/o:Host'));
		$this->assertSame(['Document', 'Workbook'], $hosts);
		$this->assertSame(
			'https://cloud.example.org/index.php/apps/integriq/office/pane',
			(string)$xml->xpath('//o:DefaultSettings/o:SourceLocation')[0]['DefaultValue']
		);
		$this->assertSame('https://cloud.example.org', (string)$xml->xpath('//o:AppDomains/o:AppDomain')[0]);
		$this->assertSame('ReadDocument', (string)$xml->xpath('//o:Permissions')[0]);
		$this->assertSame('File', (string)$xml->xpath('//o:Requirements/o:Sets/o:Set')[0]['Name']);
	}

	public function testTheElementsComeInTheOrderTheSchemaRequires(): void {
		$xml = $this->manifest($this->controller());

		$names = [];
		foreach ($xml->children(OutlookAddinManifest::MANIFEST_NS) as $child) {
			$names[] = $child->getName();
		}

		$this->assertSame(
			['Id', 'Version', 'ProviderName', 'DefaultLocale', 'DisplayName', 'Description', 'IconUrl', 'HighResolutionIconUrl', 'SupportUrl', 'AppDomains', 'Hosts', 'Requirements', 'DefaultSettings', 'Permissions'],
			$names
		);
	}

	public function testTheAddinIdIsStablePerInstanceAndNotTheOutlookOne(): void {
		$first = (string)$this->manifest($this->controller(['instanceId' => 'oc1abc']))->xpath('//o:Id')[0];
		$again = (string)$this->manifest($this->controller(['instanceId' => 'oc1abc']))->xpath('//o:Id')[0];
		$other = (string)$this->manifest($this->controller(['instanceId' => 'oc2xyz']))->xpath('//o:Id')[0];

		$this->assertMatchesRegularExpression('/^[0-9a-f]{8}-[0-9a-f]{4}-4[0-9a-f]{3}-[89ab][0-9a-f]{3}-[0-9a-f]{12}$/', $first);
		$this->assertSame($first, $again);
		$this->assertNotSame($first, $other);

		$config = $this->createMock(IConfig::class);
		$config->method('getSystemValueString')->willReturn('oc1abc');
		$outlook = new OutlookAddinManifest(config: $config, urlGenerator: $this->createMock(IURLGenerator::class), l: $this->createMock(IL10N::class));
		$this->assertStringNotContainsString($first, $outlook->xml());
	}

	public function testThePaneIsFramedByTheOfficeHostsOnlyAndLoadsOfficeJsFromMicrosoft(): void {
		$response = $this->controller()->pane();
		$policy = $response->getContentSecurityPolicy()->buildPolicy();

		$this->assertSame('office-pane', $response->getTemplateName());
		$this->assertSame('Send to intake', $response->getParams()['strings']['send']);
		$this->assertMatchesRegularExpression('#frame-ancestors [^;]*https://\*\.officeapps\.live\.com#', $policy);
		$this->assertMatchesRegularExpression('#script-src [^;]*https://appsforoffice\.microsoft\.com#', $policy);
		$this->assertDoesNotMatchRegularExpression('#frame-ancestors [^;]* \*( |;|$)#', $policy);
		$this->assertDoesNotMatchRegularExpression('#script-src [^;]*\*#', $policy);
	}

	/**
	 * A Word document becomes a case.
	 *
	 * @spec openspec/changes/office-document-intake-pane/specs/intake-channels/spec.md#scenario-a-word-document-becomes-a-case
	 *
	 * @return void
	 */
	public function testASentDocumentIsRoutedAsAnOfficeDocumentMessage(): void {
		$response = $this->intake()->send();

		$this->assertSame(Http::STATUS_CREATED, $response->getStatus());
		$this->assertSame(
			['id' => 'msg-1', 'status' => 'routed', 'targetSchema' => 'case', 'targetRef' => 'case-9', 'reason' => ''],
			$response->getData()
		);
		$this->assertNotNull($this->routed);
		$this->assertSame('office-document', $this->routed->getChannelId());
		$this->assertSame('Aanvraag dakkapel', $this->routed->getFields()['title']);
		$this->assertSame('PK-docx-bytes', $this->routed->getAttachments()[0]['content']);
		$this->assertSame('handler1', $this->routed->getCorrespondent()['id']);
		$this->assertSame(hash('sha256', "handler1\nPK-docx-bytes"), $this->routed->getExternalId());
	}

	/**
	 * A document no rule matches waits in the inbox.
	 *
	 * @spec openspec/changes/office-document-intake-pane/specs/intake-channels/spec.md#scenario-a-document-no-rule-matches-waits-in-the-inbox
	 *
	 * @return void
	 */
	public function testADocumentNoRuleMatchesSaysItIsHeld(): void {
		$response = $this->intake(['answer' => ['status' => 'held', 'reason' => 'No routing rule matched channel "office-document".']])->send();

		$this->assertSame(Http::STATUS_CREATED, $response->getStatus());
		$this->assertSame('held', $response->getData()['status']);
		$this->assertSame('', $response->getData()['targetRef']);
	}

	public function testNobodySignedInIsRefused(): void {
		$response = $this->intake(['signedIn' => false])->send();

		$this->assertSame(Http::STATUS_UNAUTHORIZED, $response->getStatus());
		$this->assertNull($this->routed);
	}

	/**
	 * Someone without the action is told why.
	 *
	 * @spec openspec/changes/office-document-intake-pane/specs/intake-channels/spec.md#scenario-someone-without-the-action-is-told-why
	 *
	 * @return void
	 */
	public function testSomeoneWithoutTheActionIsRefusedAndNothingIsRouted(): void {
		$response = $this->intake(['allowed' => false])->send();

		$this->assertSame(Http::STATUS_FORBIDDEN, $response->getStatus());
		$this->assertNull($this->routed);
	}

	public function testASendWithoutAFileOrAKnownApplicationIsABadRequest(): void {
		$this->assertSame(Http::STATUS_BAD_REQUEST, $this->intake(['upload' => null])->send()->getStatus());
		$this->assertSame(Http::STATUS_BAD_REQUEST, $this->intake(['upload' => ''])->send()->getStatus());
		$this->assertSame(
			Http::STATUS_BAD_REQUEST,
			$this->intake(['params' => ['title' => 'x', 'host' => 'powerpoint']])->send()->getStatus()
		);
		$this->assertNull($this->routed);
	}
}
