<?php
/**
 * Integriq DemoDataService.
 *
 * Imports `lib/Settings/integriq_mock_register.json` — a `type: mock` descriptor generated from this
 * app's own schemas by `hydra-gates/scripts/lib/generate_mock_register.py`, so
 * every value is conformant BY CONSTRUCTION rather than written to look
 * plausible.
 *
 * 🔴 ON DEMAND ONLY, NEVER ON INSTALL. A mock register has no Repair step: demo
 * data is something an operator asks for from the setup wizard, and an install
 * that silently seeds example objects into a production instance is a defect,
 * not a convenience.
 *
 * @category Service
 * @package  OCA\Integriq\Service
 *
 * @author    Conduction Development Team <info@conduction.nl>
 * @copyright 2026 Conduction B.V.
 * @license   EUPL-1.2 https://joinup.ec.europa.eu/collection/eupl/eupl-text-eupl-12
 *
 * @link https://conduction.nl
 *
 * SPDX-FileCopyrightText: 2026 Conduction B.V. <info@conduction.nl>
 * SPDX-License-Identifier: EUPL-1.2
 */

declare(strict_types=1);

namespace OCA\Integriq\Service;

use OCA\Integriq\Kernel\AppIdentity;
use OCP\App\IAppManager;
use Psr\Container\ContainerInterface;
use Psr\Log\LoggerInterface;
use RuntimeException;

/**
 * Imports the shipped demo dataset on request.
 *
 * @spec exclude Demo-data import; ADR-111 rule 1, no per-app behavioural spec.
 */
class DemoDataService implements DemoDataServiceInterface {
	/**
	 * App-relative path to the generated mock descriptor.
	 *
	 * @var string
	 */
	private const DESCRIPTOR = '/lib/Settings/integriq_mock_register.json';

	/**
	 * The demo sources, imported into integriq's own register with the demo data
	 * (connector-templates-not-sources D2). The register import no longer sees them.
	 *
	 * @var string
	 */
	private const DEMO_SOURCES = '/lib/Settings/demo/flow-node-demo-sources.json';

	/**
	 * Configuration identity for the demo import.
	 *
	 * 🔴 ITS OWN NAMESPACE, not the app id. Sharing the app's identity would make
	 * the demo import and the real configuration import share one version gate, so
	 * installing demo data could mask a pending configuration update — or be
	 * masked by one.
	 *
	 * @var string
	 */
	private const CONFIG_APP_ID = AppIdentity::APP_ID . '.demo';

	/**
	 * Constructor.
	 *
	 * @param IAppManager        $appManager Resolves this app's path and version.
	 * @param ContainerInterface $container  Resolves OpenRegister's importer.
	 * @param LoggerInterface    $logger     Records what was imported.
	 *
	 * @return void
	 */
	public function __construct(
		private readonly IAppManager $appManager,
		private readonly ContainerInterface $container,
		private readonly LoggerInterface $logger,
	) {
	}//end __construct()

	/**
	 * Whether this app ships a demo dataset at all.
	 *
	 * @return boolean True when the descriptor is present on disk.
	 *
	 * @spec exclude Demo-data availability probe; ADR-111 rule 1 has no per-app behavioural spec.
	 */
	public function isAvailable(): bool {
		return is_file($this->descriptorPath()) === true;
	}//end isAvailable()

	/**
	 * Every answer the wizard's choice step may offer, declining included.
	 *
	 * 🔴 THE SERVER OWNS THIS LIST, AND THAT IS THE POINT. The step declares
	 * `optionsSource: datasets` and no options of its own, so the label, the
	 * description and the object count come from the descriptor that will
	 * actually be imported. A manifest that restated them could disagree with
	 * what lands, and nothing would notice.
	 *
	 * @return array<int, array{id: string, label: string, description: string, objectCount: integer, icon: string}> The answers.
	 *
	 * @spec exclude Demo-data choice list; ADR-111 rule 1 has no per-app behavioural spec.
	 */
	public function listChoices(): array {
		$choices = [$this->noneChoice()];

		$objects = $this->shippedObjectCount();
		if ($objects !== null) {
			$choices[] = $this->demoChoice(objects: $objects);
		}

		return $choices;

	}//end listChoices()


	/**
	 * The card for starting empty, always offered.
	 *
	 * @return array{id: string, label: string, description: string, objectCount: integer, icon: string}
	 */
	private function noneChoice(): array {
		return [
			'id'          => self::NONE_DATASET,
			'label'       => 'None, I will set this up myself',
			'description' => 'Nothing is imported. You start with an empty app and add your own data.',
			'objectCount' => 0,
			'icon'        => 'CloseCircleOutline',
		];
	}//end noneChoice()

	/**
	 * The card for the shipped example dataset.
	 *
	 * @param integer $objects The number of objects it carries.
	 *
	 * @return array{id: string, label: string, description: string, objectCount: integer, icon: string}
	 */
	private function demoChoice(int $objects): array {
		return [
			'id'    => self::DEMO_DATASET,
			'label' => 'Example data',
			// 🔴 NO NUMBER IN THIS SENTENCE. The wizard runs a card's
			// description through the app's translation function, which is a
			// literal lookup, so an interpolated count would make the string
			// untranslatable and leave a Dutch operator reading English. The
			// count travels as `objectCount` and the card renders it as a
			// stat, with a label the library translates.
			'description' => (
				'Sample values for every schema this app supplies, generated from the schemas '
				. 'themselves. It shows the lists, detail pages and dashboards working rather '
				. 'than telling a story. Safe to run more than once, and you can delete it '
				. 'afterwards.'
			),
			'objectCount' => $objects,
			'icon'        => 'DatabaseOutline',
		];
	}//end demoChoice()

	/**
	 * How many objects the shipped descriptor carries, or null when it ships none.
	 *
	 * Counted from the FILE, so the card promises the number that will actually
	 * be imported. A missing or malformed descriptor returns null and the app
	 * then offers only "None" — honest, rather than an import that cannot run.
	 *
	 * @return integer|null The object count, or null when there is no usable descriptor.
	 */
	private function shippedObjectCount(): ?int {
		try {
			return $this->objectCount(data: $this->descriptorData());
		} catch (RuntimeException) {
			return null;
		}

	}//end shippedObjectCount()

	/**
	 * Import the demo dataset.
	 *
	 * 🔴 THROWS RATHER THAN RETURNING A QUIET FAILURE. The caller reports the
	 * outcome to an operator who just asked for this, so "nothing happened" must
	 * not be presentable as success.
	 *
	 * Counted from the FILE, not the importer's reply, so the number reported is the number
	 * ASKED FOR. An object whose schema does not resolve is SKIPPED rather than errored, so a
	 * discrepancy here is a real condition an operator should be able to see.
	 *
	 * @return array{objects: integer, registers: integer, schemas: integer} What was imported.
	 *
	 * @throws RuntimeException When the descriptor is missing, unreadable, or OpenRegister is absent.
	 *
	 * @spec exclude Demo-data import; ADR-111 rule 1 has no per-app behavioural spec.
	 */
	public function install(): array {
		$data = $this->descriptorData();
		$objects = $this->objectCount(data: $data);

		$result = $this->importDescriptor(data: $data);
		$this->importDemoSources();

		$imported = [
			'objects'   => $objects,
			'registers' => count((array)($result['registers'] ?? [])),
			'schemas'   => count((array)($result['schemas'] ?? [])),
		];
		$this->logImported(imported: $imported);

		return $imported;
	}//end install()

	/**
	 * Hand the dataset to OpenRegister's importer under the demo namespace, forced.
	 *
	 * @param array $data The descriptor's data.
	 *
	 * @return array The importer's reply.
	 */
	private function importDescriptor(array $data): array {
		// The objects only: the descriptor's schemas and register are integriq's
		// own, already installed. Imported under the demo namespace they become a
		// second set (application integriq.demo, same slugs), the objects land in
		// those copies, and integriq's own register never sees them.
		unset($data['components']['schemas'], $data['components']['registers']);

		$importVersion = $this->appManager->getAppVersion(AppIdentity::APP_ID);
		return (new OpenRegisterAppImport())->run(
			importer: $this->configurationService(),
			import: ['appId' => self::CONFIG_APP_ID, 'data' => $data, 'version' => $importVersion, 'force' => true]
		);
	}//end importDescriptor()

	/**
	 * Import the demo sources into integriq's own register, where Bronnen reads
	 * them. Only their `source` objects go, under integriq's own app id and the
	 * installed version, so the version it records is the one already recorded.
	 *
	 * @return void
	 *
	 * @spec openspec/changes/connector-templates-not-sources/specs/connector-templates-not-sources/spec.md#requirement-demo-sources-come-only-with-demo-data-req-cts-002
	 */
	private function importDemoSources(): void {
		$sources = $this->demoSources();
		if ($sources === []) {
			return;
		}

		(new OpenRegisterAppImport())->run(
			importer: $this->configurationService(),
			import: [
				'appId'   => AppIdentity::APP_ID,
				'data'    => ['components' => ['objects' => $sources]],
				'version' => $this->appManager->getAppVersion(AppIdentity::APP_ID),
				'force'   => true,
			]
		);
	}//end importDemoSources()

	/**
	 * The `source` objects of the shipped demo sources file; none when it is missing.
	 *
	 * @return list<array<string,mixed>>
	 */
	private function demoSources(): array {
		$path = $this->appManager->getAppPath(AppIdentity::APP_ID) . self::DEMO_SOURCES;
		if (is_file($path) === false) {
			return [];
		}

		$decoded = json_decode((string)file_get_contents($path), true);

		return array_values(
			array_filter(
				(array)($decoded['components']['objects'] ?? []),
				static fn (mixed $object): bool => is_array($object) === true && (($object['@self']['schema'] ?? '') === 'source')
			)
		);
	}//end demoSources()

	/**
	 * The shipped demo dataset, decoded.
	 *
	 * @return array The descriptor's data.
	 *
	 * @throws RuntimeException When the descriptor is missing, unreadable or not valid JSON.
	 */
	private function descriptorData(): array {
		$path = $this->descriptorPath();
		if (is_file($path) === false) {
			throw new RuntimeException('No demo dataset ships with this app (' . self::DESCRIPTOR . ' not found).');
		}

		$raw = file_get_contents($path);
		if ($raw === false) {
			throw new RuntimeException('The demo dataset could not be read: ' . $path);
		}

		$data = json_decode($raw, true);
		if (is_array($data) === false) {
			throw new RuntimeException('The demo dataset is not valid JSON: ' . $path);
		}

		return $data;
	}//end descriptorData()

	/**
	 * The number of objects the dataset carries.
	 *
	 * @param array $data The descriptor's data.
	 *
	 * @return integer The objects in its components, or 0 without an objects list.
	 */
	private function objectCount(array $data): int {
		$components = ($data['components'] ?? []);
		if (is_array($components) === false || is_array(($components['objects'] ?? null)) === false) {
			return 0;
		}

		return count($components['objects']);
	}//end objectCount()

	/**
	 * Log what the import brought in.
	 *
	 * @param array{objects: integer, registers: integer, schemas: integer} $imported The counts.
	 *
	 * @return void
	 */
	private function logImported(array $imported): void {
		$this->logger->info(
			'[DemoDataService] imported demo data: '
			. $imported['objects'] . ' object(s), '
			. $imported['registers'] . ' register(s), '
			. $imported['schemas'] . ' schema(s).',
			['app' => AppIdentity::APP_ID]
		);
	}//end logImported()

	/**
	 * Absolute path to the shipped descriptor.
	 *
	 * @return string The path.
	 */
	private function descriptorPath(): string {
		return $this->appManager->getAppPath(AppIdentity::APP_ID) . self::DESCRIPTOR;
	}//end descriptorPath()

	/**
	 * OpenRegister's configuration importer.
	 *
	 * 🔴 A CROSS-APP CLASS IS A RUNTIME LOOKUP. OpenRegister may not be installed,
	 * and asking the container for a class from a missing app raises something the
	 * caller cannot act on. Check first and say which app is missing.
	 *
	 * 🔴 THE RETURN TYPE IS `object`, NOT THE CLASS, AND THAT IS THE POINT. Naming
	 * a class from an OPTIONAL app in a native return type makes PHP resolve it
	 * whenever this method returns, so on an instance without OpenRegister the
	 * failure is a TypeError about a class nobody mentioned instead of the
	 * RuntimeException above that names the missing app.
	 *
	 * @return object The importer — an OCA\OpenRegister\Service\ConfigurationService.
	 *
	 * @psalm-return \OCA\OpenRegister\Service\ConfigurationService
	 *
	 * @throws RuntimeException When OpenRegister is not installed.
	 */
	private function configurationService(): object {
		if (in_array('openregister', $this->appManager->getInstalledApps(), true) === false) {
			throw new RuntimeException('Demo data needs OpenRegister, which is not installed.');
		}

		return $this->container->get('OCA\OpenRegister\Service\ConfigurationService');
	}//end configurationService()
}//end class
