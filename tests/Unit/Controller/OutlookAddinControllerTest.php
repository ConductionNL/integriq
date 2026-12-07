<?php

/**
 * OutlookAddinController: the manifest names this instance, the pane is framed
 * by Outlook only and loads Office.js from Microsoft only, and the mailbox
 * source setting round-trips (messaging-intake-routing-rules task 6).
 *
 * SPDX-FileCopyrightText: 2026 Conduction B.V. <info@conduction.nl>
 * SPDX-License-Identifier: EUPL-1.2
 *
 * @spec openspec/changes/messaging-intake-routing-rules/specs/intake-channels/spec.md#requirement-an-outlook-user-sends-the-open-message-to-intake-from-a-task-pane-req-ire-004
 */

declare(strict_types=1);

namespace OCA\Integriq\Tests\Unit\Controller;

use OCA\Integriq\Controller\OutlookAddinController;
use OCA\Integriq\Service\Mail\OutlookAddinManifest;
use OCP\AppFramework\Http;
use OCP\AppFramework\Http\Attribute\AnonRateLimit;
use OCP\AppFramework\Http\TemplateResponse;
use OCP\IAppConfig;
use OCP\IConfig;
use OCP\IL10N;
use OCP\IRequest;
use OCP\IURLGenerator;
use PHPUnit\Framework\TestCase;

final class OutlookAddinControllerTest extends TestCase {

	private ?string $stored = null;

	/**
	 * A controller over stand-ins.
	 *
	 * @param array<string, string> $params The request parameters.
	 * @param string $instanceId The instance id.
	 *
	 * @return OutlookAddinController
	 */
	private function controller(array $params = [], string $instanceId = 'oc1abc'): OutlookAddinController {
		$request = $this->createMock(IRequest::class);
		$request->method('getParam')->willReturnCallback(
			static fn (string $key, $default = null) => $params[$key] ?? $default
		);

		$appConfig = $this->createMock(IAppConfig::class);
		$appConfig->method('getValueString')->willReturnCallback(
			fn (string $app, string $key, string $default = ''): string => $this->stored ?? $default
		);
		$appConfig->method('setValueString')->willReturnCallback(
			function (string $app, string $key, string $value): bool {
				$this->assertSame('integriq', $app);
				$this->assertSame(OutlookAddinController::SOURCE_KEY, $key);
				$this->stored = $value;
				return true;
			}
		);
		$appConfig->method('deleteKey')->willReturnCallback(
			function (string $app, string $key): void {
				$this->assertSame(OutlookAddinController::SOURCE_KEY, $key);
				$this->stored = null;
			}
		);

		$config = $this->createMock(IConfig::class);
		$config->method('getSystemValueString')->willReturnCallback(
			static fn (string $key, string $default = ''): string => $key === 'instanceid' ? $instanceId : $default
		);

		$urls = $this->createMock(IURLGenerator::class);
		$urls->method('linkToRouteAbsolute')->willReturnCallback(
			static fn (string $route): string => $route === 'integriq.outlookAddin.pane'
				? 'https://cloud.example.org/index.php/apps/integriq/outlook/pane'
				: 'https://cloud.example.org/unexpected'
		);
		$urls->method('getAbsoluteURL')->willReturnCallback(
			static fn (string $path): string => 'https://cloud.example.org' . $path
		);
		$urls->method('imagePath')->willReturnCallback(
			static fn (string $app, string $image): string => '/custom_apps/' . $app . '/img/' . $image
		);

		$l = $this->createMock(IL10N::class);
		$l->method('t')->willReturnCallback(
			static fn (string $text, array $parameters = []): string => vsprintf($text, $parameters)
		);

		return new OutlookAddinController(
			request: $request,
			appConfig: $appConfig,
			manifest: new OutlookAddinManifest(config: $config, urlGenerator: $urls, l: $l),
			l: $l,
		);
	}

	/**
	 * The manifest XML, parsed.
	 *
	 * @param OutlookAddinController $controller The controller.
	 *
	 * @return \SimpleXMLElement
	 */
	private function manifest(OutlookAddinController $controller): \SimpleXMLElement {
		$response = $controller->manifest();

		$xml = simplexml_load_string($response->render());
		$this->assertNotFalse($xml);
		$xml->registerXPathNamespace('o', OutlookAddinManifest::MANIFEST_NS);

		return $xml;
	}

	public function testTheManifestTaskPaneUrlIsThisInstancesPaneRoute(): void {
		$xml = $this->manifest($this->controller());

		$source = $xml->xpath('//o:FormSettings/o:Form/o:DesktopSettings/o:SourceLocation');
		$this->assertCount(1, $source);
		$this->assertSame(
			'https://cloud.example.org/index.php/apps/integriq/outlook/pane',
			(string)$source[0]['DefaultValue']
		);

		$domains = $xml->xpath('//o:AppDomains/o:AppDomain');
		$this->assertSame('https://cloud.example.org', (string)$domains[0]);
	}

	public function testTheManifestIsAMailAppThatReadsTheOpenMessage(): void {
		$xml = $this->manifest($this->controller());

		$this->assertSame('ReadItem', (string)$xml->xpath('//o:Permissions')[0]);
		$rule = $xml->xpath('//o:Rule')[0];
		$this->assertSame('Message', (string)$rule['ItemType']);
		$this->assertSame('Read', (string)$rule['FormType']);
		$this->assertSame('Mailbox', (string)$xml->xpath('//o:Hosts/o:Host')[0]['Name']);
		$this->assertStringEndsWith('outlook-addin-64.png', (string)$xml->xpath('//o:IconUrl')[0]['DefaultValue']);
	}

	public function testTheAddinIdIsAStableGuidPerInstance(): void {
		$first = (string)$this->manifest($this->controller(instanceId: 'oc1abc'))->xpath('//o:Id')[0];
		$again = (string)$this->manifest($this->controller(instanceId: 'oc1abc'))->xpath('//o:Id')[0];
		$other = (string)$this->manifest($this->controller(instanceId: 'oc2xyz'))->xpath('//o:Id')[0];

		$this->assertMatchesRegularExpression('/^[0-9a-f]{8}-[0-9a-f]{4}-4[0-9a-f]{3}-[89ab][0-9a-f]{3}-[0-9a-f]{12}$/', $first);
		$this->assertSame($first, $again);
		$this->assertNotSame($first, $other);
	}

	public function testThePaneCarriesTheSourceAndItsStrings(): void {
		$this->stored = 'mailbox-7';
		$response = $this->controller()->pane();

		$this->assertInstanceOf(TemplateResponse::class, $response);
		$this->assertSame('outlook-pane', $response->getTemplateName());
		$params = $response->getParams();
		$this->assertSame('mailbox-7', $params['sourceId']);
		$this->assertSame(OutlookAddinManifest::OFFICE_JS_URL, $params['officeJs']);
		$this->assertSame(
			'You may not import mail yet. An administrator must grant you mail import in Integriq.',
			$params['strings']['notAllowed']
		);
	}

	public function testThePanePolicyLetsOutlookFrameItAndLoadsOfficeJsFromMicrosoftOnly(): void {
		$policy = $this->controller()->pane()->getContentSecurityPolicy()->buildPolicy();

		$this->assertMatchesRegularExpression('#frame-ancestors [^;]*https://outlook\.office\.com#', $policy);
		$this->assertMatchesRegularExpression('#frame-ancestors [^;]*https://outlook\.office365\.com#', $policy);
		$this->assertMatchesRegularExpression('#frame-ancestors [^;]*https://outlook\.live\.com#', $policy);
		$this->assertMatchesRegularExpression('#script-src [^;]*https://appsforoffice\.microsoft\.com#', $policy);
		$this->assertDoesNotMatchRegularExpression('#frame-ancestors [^;]*\*#', $policy);
		$this->assertDoesNotMatchRegularExpression('#script-src [^;]*\*#', $policy);
	}

	public function testTheSourceSettingRoundTripsAndClears(): void {
		$this->assertSame(['sourceId' => ''], $this->controller()->getSource()->getData());

		$set = $this->controller(params: ['sourceId' => ' mailbox-7 '])->setSource();
		$this->assertSame(['sourceId' => 'mailbox-7'], $set->getData());
		$this->assertSame(['sourceId' => 'mailbox-7'], $this->controller()->getSource()->getData());

		$this->controller(params: ['sourceId' => ''])->setSource();
		$this->assertNull($this->stored);
	}

	public function testASourceIdThatCannotBeAnIdIsRefused(): void {
		$response = $this->controller(params: ['sourceId' => '<script>'])->setSource();

		$this->assertSame(Http::STATUS_BAD_REQUEST, $response->getStatus());
		$this->assertNull($this->stored);
	}

	/**
	 * The public pane is rate-limited for anonymous callers (ADR-082).
	 *
	 * @return void
	 *
	 * @spec openspec/changes/messaging-intake-routing-rules/specs/intake-channels/spec.md#requirement-an-outlook-user-sends-the-open-message-to-intake-from-a-task-pane-req-ire-004
	 */
	public function testThePublicPaneIsRateLimitedForAnonymousCallers(): void {
		$attributes = (new \ReflectionMethod(OutlookAddinController::class, 'pane'))->getAttributes(AnonRateLimit::class);
		$this->assertCount(expectedCount: 1, haystack: $attributes);
		$this->assertSame(expected: ['limit' => 60, 'period' => 60], actual: $attributes[0]->getArguments());
	}
}
