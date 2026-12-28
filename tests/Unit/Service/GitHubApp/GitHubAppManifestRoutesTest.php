<?php

/**
 * The manifest step asks only for routes that exist, and takes its webhook from the github-webhook flow.
 *
 * SPDX-FileCopyrightText: 2026 Conduction B.V. <info@conduction.nl>
 * SPDX-License-Identifier: EUPL-1.2
 */

declare(strict_types=1);

namespace OCA\Integriq\Tests\Unit\Service\GitHubApp;

use InvalidArgumentException;
use OCA\Integriq\Service\AppRegistration\OwnerCheck;
use OCA\Integriq\Service\GitHubApp\GitHubAppConnection;
use OCA\Integriq\Service\GitHubApp\GitHubAppManifestNonce;
use OCA\Integriq\Service\GitHubApp\GitHubAppManifestSteps;
use OCA\Integriq\Service\SourceWebhook\WebhookFlows;
use OCP\IConfig;
use OCP\IURLGenerator;
use PHPUnit\Framework\TestCase;
use Psr\Container\ContainerInterface;

/**
 * @covers \OCA\Integriq\Service\GitHubApp\GitHubAppManifestSteps
 */
final class GitHubAppManifestRoutesTest extends TestCase {

	/**
	 * A URL generator that knows only the route names appinfo/routes.php declares, and throws
	 * for any other name, as Nextcloud's does.
	 *
	 * @return IURLGenerator
	 */
	private function routesOnly(): IURLGenerator {
		$routes = (require __DIR__.'/../../../../appinfo/routes.php');
		$names  = [];
		foreach (array_merge(($routes['routes'] ?? []), ($routes['ocs'] ?? [])) as $route) {
			$names['integriq.'.str_replace('#', '.', (string) $route['name'])] = true;
		}

		$urls = $this->createMock(IURLGenerator::class);
		$urls->method('getAbsoluteURL')->willReturnCallback(static fn (string $url): string => 'https://cloud.example.org'.$url);
		$urls->method('linkToRouteAbsolute')->willReturnCallback(
			static function (string $name) use ($names): string {
				if (isset($names[$name]) === false) {
					throw new InvalidArgumentException('Unknown route '.$name);
				}

				return 'https://cloud.example.org/apps/'.str_replace('.', '/', $name);
			}
		);

		return $urls;
	}//end routesOnly()

	/**
	 * The steps over the routes-only generator and the given flows.
	 *
	 * @param WebhookFlows|null $flows The flow lookup.
	 *
	 * @return GitHubAppManifestSteps
	 */
	private function steps(?WebhookFlows $flows): GitHubAppManifestSteps {
		return new GitHubAppManifestSteps(
			urls: $this->routesOnly(),
			config: $this->createMock(IConfig::class),
			container: $this->createMock(ContainerInterface::class),
			nonces: new GitHubAppManifestNonce(config: $this->createMock(IConfig::class)),
			connection: (new \ReflectionClass(GitHubAppConnection::class))->newInstanceWithoutConstructor(),
			owners: $this->createMock(OwnerCheck::class),
			flows: $flows
		);
	}//end steps()

	public function testTheManifestTakesItsWebhookFromTheGithubWebhookFlow(): void {
		$flows = $this->createMock(WebhookFlows::class);
		$flows->expects(self::atLeastOnce())->method('find')->with('github-webhook')
			->willReturn(['enabled' => true, 'hookUrl' => 'https://hooks.example.org/flows/github-webhook']);
		$steps = $this->steps(flows: $flows);

		$urls = $steps->manifestUrls();

		self::assertSame('https://hooks.example.org/flows/github-webhook', $urls->webhook);
		self::assertSame('https://cloud.example.org/apps/integriq/gitHubAppManifest/callback', $urls->redirect);
		self::assertSame('https://cloud.example.org/apps/integriq/gitHubAppManifest/installed', $urls->setup);
		self::assertTrue($steps->webhookPublic());
	}//end testTheManifestTakesItsWebhookFromTheGithubWebhookFlow()

	public function testWithoutTheFlowTheManifestAsksForNoWebhook(): void {
		$steps = $this->steps(flows: null);

		self::assertSame('', $steps->manifestUrls()->webhook);
		self::assertFalse($steps->webhookPublic());
	}//end testWithoutTheFlowTheManifestAsksForNoWebhook()
}//end class
