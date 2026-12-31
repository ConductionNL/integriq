<?php

/**
 * PHPUnit bootstrap for Integriq unit tests.
 *
 * @category Test
 * @package  OCA\Integriq\Tests
 *
 * @author    Conduction Development Team <info@conduction.nl>
 * @copyright 2024 Conduction B.V.
 * @license   EUPL-1.2 https://joinup.ec.europa.eu/collection/eupl/eupl-text-eupl-12
 *
 * @link https://openconnector.app
 *
 * SPDX-FileCopyrightText: 2026 Conduction B.V. <info@conduction.nl>
 * SPDX-License-Identifier: EUPL-1.2
 */

declare(strict_types=1);

// Define that we're running PHPUnit.
define('PHPUNIT_RUN', 1);

// Include Composer's autoloader. Use `require` (not `require_once`) so the
// ClassLoader instance is returned even when PHPUnit has already pulled it in.
$autoloader = require __DIR__ . '/../vendor/autoload.php';

// Namespaced pass-through shadows (tests/Support/function-shadows/) let a test
// force the failure branch of a filesystem/class_exists/OpenSSL call. They must
// be declared before any lib class runs: PHP caches where an unqualified call
// resolves the first time it runs.
require_once __DIR__ . '/Support/FunctionShadow.php';
\OCA\Integriq\Tests\Support\FunctionShadow::loadShadows();

// Whether a real Nextcloud will be bootstrapped at the foot of this file.
//
// Decided HERE rather than relied on through class_exists() below, because the
// class_exists() guards cannot answer this question: they run before base.php
// is required, so core's autoloader is not registered yet and every core class
// reports "absent" even when core is about to define it. Under CI, where the
// app is checked out inside a server, the stubs therefore always won — and a
// stub that shadows a real class is worse than a missing one:
//
//   - OC\Hooks\Emitter shadowed core's interface, whose OC\Files\Node\LazyFolder
//     then failed to load against it. A parse-time fatal, exit 255, before a
//     single test ran.
//   - Doctrine\DBAL\Query\Expression\ExpressionBuilder shadowed the real
//     Doctrine class that core's own ExpressionBuilder extends, so loading the
//     app config died on an undefined eq().
//
// Both were reported as four failing PHPUnit legs that had in fact executed
// nothing at all, on development as well as on branches.
//
// The stubs that stand in for CORE and its VENDOR are therefore registered only
// in the bare, no-server mode they were written for. The stubs for peer APPS
// (OCA\OpenRegister, OCA\Tables, OCA\Forms) stay unconditional: those apps
// genuinely may not be installed, and their class_exists() guards do work,
// because nothing else is racing to define them.
//
// "Present" means INSTALLED, not merely checked out. `lib/base.php` from a
// source tree that was never installed (the workspace checkout above
// apps-extra/ has a 0-byte config/config.php) still declares `OC` and builds
// `\OC::$server` before it throws "Not installed". That server cannot be
// undone (`OC::$server` is a typed static), so from then on every
// `\OC::$server->get()` in the code under test hits a container that knows
// none of this app's registrations and autowires from scratch; constructor
// cycles then recurse until memory runs out (19 GB and 6 GB of swap in one
// openregister run on 2026-09-08). The decision therefore has to be made
// BEFORE base.php is loaded, on the `installed` flag in config/config.php.

/**
 * Tell whether a Nextcloud root is an INSTALLED instance, not just a source tree.
 *
 * @param string $ncRoot Candidate Nextcloud root.
 *
 * @return bool True when config/config.php declares `installed => true`.
 */
function integriq_nc_root_is_installed(string $ncRoot): bool
{
	$configFile = $ncRoot . '/config/config.php';
	if (is_file($configFile) === false || filesize($configFile) === 0) {
		return false;
	}

	// The config file is a plain `$CONFIG = [...]` script; including it in a
	// closure keeps `$CONFIG` out of the global scope.
	$config = (static function () use ($configFile): array {
		$CONFIG = [];
		try {
			include $configFile;
		} catch (\Throwable) {
			return [];
		}

		if (is_array($CONFIG) === false) {
			return [];
		}

		return $CONFIG;
	})();

	return ($config['installed'] ?? false) === true;
}//end integriq_nc_root_is_installed()

$ncRoot = realpath(__DIR__ . '/../../..');
$ncBase = __DIR__ . '/../../../lib/base.php';
$ncPresent = (defined('OC_CONSOLE') === false
	&& $ncRoot !== false
	&& file_exists($ncBase) === true
	&& integriq_nc_root_is_installed($ncRoot) === true);

if ($ncPresent === false && defined('OC_CONSOLE') === false && $ncRoot !== false && file_exists($ncBase) === true) {
	fwrite(
		STDERR,
		sprintf(
			"[integriq/tests/bootstrap] Nextcloud root at %s is not an installed instance (config/config.php lacks installed => true); "
			. "skipping lib/base.php and running with composer autoload and stubs only (pure-unit mode).\n",
			$ncRoot
		)
	);
}

// Register the OCP/NCU namespaces from the nextcloud/ocp dev dependency so that
// unit tests can run in a bare environment (no installed Nextcloud server). When
// NC is present its own autoloader provides these and these mappings are inert.
// Must come BEFORE the Doctrine/OpenRegister stub registration because the
// ObjectEntity stub extends OCP\AppFramework\Db\Entity.
if ($autoloader instanceof \Composer\Autoload\ClassLoader && is_dir(__DIR__ . '/../vendor/nextcloud/ocp/OCP') === true) {
	$autoloader->addPsr4('OCP\\', __DIR__ . '/../vendor/nextcloud/ocp/OCP/');
	if (is_dir(__DIR__ . '/../vendor/nextcloud/ocp/NCU') === true) {
		$autoloader->addPsr4('NCU\\', __DIR__ . '/../vendor/nextcloud/ocp/NCU/');
	}
}

// OpenRegister's PUBLISHED contracts. Not stubs: these are the real
// files, shipped byte for byte by conduction/hydra-gates v1.18.0 and
// held identical to openregister's own `lib/Contract/` by gate 67
// (`openregister-contract-parity`). Loading the real definition is the
// whole point: a hand-written double of a published contract is what
// ADR-084 exists to stop.
//
// They need a `require_once` because the package declares no PSR-4
// autoload for `OCA\OpenRegister\Contract\`; it ships the directory as
// data. Verified against the installed vendor tree, not assumed:
// `interface_exists()` on the resolver contract is false after a plain
// composer install and true after this line.
//
// One source only. shillinq's run copied these files into its own repo
// and dragged OpenRegister's `@spec` annotations along with them, which
// the anchor gate then tried to resolve against the consuming repo:
// seven findings for paths that were never going to be there. Reading
// them out of vendor keeps the annotations pointing at the repo that
// owns them.
//
// `RegisterSlugResolution` is a CLASS and `RegisterSlugResolverInterface`
// an INTERFACE, so the guard has to ask both questions; a
// `require_once` of an already-declared type is a fatal, not a no-op.
$contractsDir = __DIR__ . '/../vendor/conduction/hydra-gates/hydra-gates/contracts';
foreach (['RegisterSlugResolution', 'RegisterSlugResolverInterface', 'ObjectEntityInterface', 'RegisterSchemaSlugs'] as $contract) {
	$fqcn = 'OCA\\OpenRegister\\Contract\\' . $contract;
	if (class_exists($fqcn) === true || interface_exists($fqcn) === true) {
		continue;
	}

	if (is_file($contractsDir . '/' . $contract . '.php') === true) {
		require_once $contractsDir . '/' . $contract . '.php';
	}
}

// An integration run that names a Nextcloud server checkout gets that server's
// real doctrine/dbal instead of the stubs below. The stubs carry only what the
// unit tests touch, so a test that opens a real database connection (the
// database adapter's live test) fails inside DBAL on a missing constant.
// Only the Doctrine namespaces are mapped, not the server's whole 3rdparty.
$ncRoot = getenv('INTEGRIQ_NC_ROOT');
if ($autoloader instanceof \Composer\Autoload\ClassLoader
	&& is_string($ncRoot) === true
	&& is_dir($ncRoot . '/3rdparty/doctrine/dbal/src') === true
) {
	$autoloader->addPsr4('Doctrine\\DBAL\\', $ncRoot . '/3rdparty/doctrine/dbal/src/', true);
	$autoloader->addPsr4('Doctrine\\Common\\', $ncRoot . '/3rdparty/doctrine/event-manager/src/', true);
}

// Register test stubs for Doctrine\DBAL\* (referenced at parse-time by OCP
// QueryBuilder interfaces) and OCA\OpenRegister\* (peer app not in vendor).
// Stubs are guarded by class_exists() so they never clobber a real class when
// running inside a full Nextcloud installation.
//
// Important: The Composer ClassLoader caches "missing" class lookups after the
// first failed autoload. Eagerly require_once the stub files to guarantee the
// classes are defined regardless of lookup-cache state.
if ($autoloader instanceof \Composer\Autoload\ClassLoader) {
	$stubsDir = __DIR__ . '/stubs';
	$autoloader->addPsr4('OCA\\OpenRegister\\', $stubsDir . '/OCA/OpenRegister/');
	if (is_dir($stubsDir) === true) {
		// Doctrine\DBAL stubs — required by OCP\DB\QueryBuilder\IQueryBuilder
		// and OCP\DB\QueryBuilder\IExpressionBuilder which reference constants
		// at class-body level (not inside methods), so they must exist before
		// PHP parses those OCP interface files.
		//
		// Bare mode only: a server ships the real doctrine/dbal, and standing in
		// for it there breaks core rather than completing it.
		if ($ncPresent === false) {
			if (class_exists('Doctrine\\DBAL\\ParameterType') === false) {
				require_once $stubsDir . '/Doctrine/DBAL/ParameterType.php';
				require_once $stubsDir . '/Doctrine/DBAL/ArrayParameterType.php';
			}

			if (class_exists('Doctrine\\DBAL\\Types\\Types') === false) {
				require_once $stubsDir . '/Doctrine/DBAL/Types/Types.php';
			}

			if (class_exists('Doctrine\\DBAL\\Query\\Expression\\ExpressionBuilder') === false) {
				require_once $stubsDir . '/Doctrine/DBAL/Query/Expression/ExpressionBuilder.php';
			}

			// The connection, schema and type classes the database seam
			// (DbalDatabaseConnection and its factory) calls, so its unit tests
			// can drive it over mocks. Types before Schema: Column names Type.
			if (class_exists('Doctrine\\DBAL\\Connection') === false) {
				foreach (['Types/TypeRegistry', 'Types/Type', 'Schema/Column', 'Schema/View', 'Schema/AbstractSchemaManager', 'Result', 'Connection', 'DriverManager'] as $dbalStub) {
					require_once $stubsDir . '/Doctrine/DBAL/' . $dbalStub . '.php';
				}
			}
		}//end if

		// OCA\OpenRegister AppHost stubs — peer app not in vendor. Used by the
		// integriq HealthController delegation path (licence-and-or-
		// requirement-honesty change).
		if (class_exists('OCA\\OpenRegister\\AppHost\\Controller\\GenericHealthController') === false) {
			require_once $stubsDir . '/OCA/OpenRegister/AppHost/Controller/GenericHealthController.php';
		}

		// OCA\OpenRegister AppHost observability stubs — peer app not in
		// vendor. IntegriqMetricsProvider implements IMetricsProvider
		// and returns MetricSample instances (retry-and-circuit-breaker-policies,
		// REQ-PROM-011); MetricSample must load before IMetricsProvider's
		// docblock @return type is referenced.
		if (class_exists('OCA\\OpenRegister\\AppHost\\Observability\\MetricSample') === false) {
			require_once $stubsDir . '/OCA/OpenRegister/AppHost/Observability/MetricSample.php';
		}

		if (interface_exists('OCA\\OpenRegister\\AppHost\\IMetricsProvider') === false) {
			require_once $stubsDir . '/OCA/OpenRegister/AppHost/IMetricsProvider.php';
		}

		// OCA\OpenRegister stubs — peer app not in vendor.
		if (class_exists('OCA\\OpenRegister\\Db\\ObjectEntity') === false) {
			require_once $stubsDir . '/OCA/OpenRegister/Db/ObjectEntity.php';
		}

		// OpenRegister's form submit path and destination validator, and the save
		// options of main's object API, as on main (open-formulieren-submits-into-its-case).
		// Schema first: FormDestination takes one; the save options last.
		$formStubs = [
			'OCA\\OpenRegister\\Db\\Schema' => '/OCA/OpenRegister/Db/Schema.php',
			'OCA\\OpenRegister\\Exception\\FormSubmitRefusedException' => '/OCA/OpenRegister/Exception/FormSubmitRefusedException.php',
			'OCA\\OpenRegister\\Service\\Form\\FormSubmitter' => '/OCA/OpenRegister/Service/Form/FormSubmitter.php',
			'OCA\\OpenRegister\\Service\\Form\\FormSubmission' => '/OCA/OpenRegister/Service/Form/FormSubmission.php',
			'OCA\\OpenRegister\\Service\\Form\\FormDestination' => '/OCA/OpenRegister/Service/Form/FormDestination.php',
			'OCA\\OpenRegister\\Service\\Form\\FormDestinationValidatorInterface' => '/OCA/OpenRegister/Service/Form/FormDestinationValidatorInterface.php',
			'OCA\\OpenRegister\\Service\\Form\\FormSubmitServiceInterface' => '/OCA/OpenRegister/Service/Form/FormSubmitServiceInterface.php',
			'OCA\\OpenRegister\\Kernel\\Contracts\\Value\\ObjectFindTarget' => '/OCA/OpenRegister/Kernel/Contracts/Value/ObjectFindTarget.php',
			'OCA\\OpenRegister\\Kernel\\Contracts\\Value\\SavePolicy' => '/OCA/OpenRegister/Kernel/Contracts/Value/SavePolicy.php',
			'OCA\\OpenRegister\\Kernel\\Contracts\\Value\\SaveActor' => '/OCA/OpenRegister/Kernel/Contracts/Value/SaveActor.php',
			'OCA\\OpenRegister\\Kernel\\Contracts\\Value\\ObjectSaveOptions' => '/OCA/OpenRegister/Kernel/Contracts/Value/ObjectSaveOptions.php',
		];
		foreach ($formStubs as $formClass => $formFile) {
			if (class_exists($formClass) === false && interface_exists($formClass) === false) {
				require_once $stubsDir . $formFile;
			}
		}

		// The shared task entity + service the HITL mirror writes through
		// (hitl-on-shared-tasks). The entity must load before the service:
		// the service's signatures reference it.
		if (class_exists('OCA\\OpenRegister\\Db\\Task') === false) {
			require_once $stubsDir . '/OCA/OpenRegister/Db/Task.php';
		}

		if (class_exists('OCA\\OpenRegister\\Kernel\\Contracts\\Value\\TaskActorRef') === false) {
			require_once $stubsDir . '/OCA/OpenRegister/Kernel/Contracts/Value/TaskActorRef.php';
		}

		if (class_exists('OCA\\OpenRegister\\Service\\Task\\TaskService') === false) {
			require_once $stubsDir . '/OCA/OpenRegister/Service/Task/TaskService.php';
		}

		if (class_exists('OCA\\OpenRegister\\Event\\TaskTerminalEvent') === false) {
			require_once $stubsDir . '/OCA/OpenRegister/Event/TaskTerminalEvent.php';
		}

		if (class_exists('OCA\\OpenRegister\\Kernel\\Contracts\\RenderSelection') === false) {
			require_once $stubsDir . '/OCA/OpenRegister/Kernel/Contracts/RenderSelection.php';
		}

		if (class_exists('OCA\\OpenRegister\\Service\\ObjectService') === false) {
			require_once $stubsDir . '/OCA/OpenRegister/Service/ObjectService.php';
		}

		// openregister main's object API value objects (ObjectFindOptions and
		// friends), which replaced the register:/schema: named arguments.
		foreach (['ObjectFindTarget', 'ObjectFindOptions', 'ObjectSaveOptions', 'ObjectDeletion'] as $valueStub) {
			if (class_exists('OCA\\OpenRegister\\Kernel\\Contracts\\Value\\' . $valueStub) === false) {
				require_once $stubsDir . '/OCA/OpenRegister/Kernel/Contracts/Value/' . $valueStub . '.php';
			}
		}

		// OpenRegister's note writer and its value objects (copied from openregister
		// 441133f13); the issue-tracker sync files a GitHub comment as a case note.
		if (interface_exists('OCA\\OpenRegister\\Kernel\\Contracts\\Notes\\NoteWriterInterface') === false) {
			foreach (['NoteDraft', 'NoteAuthor', 'NoteEdit'] as $noteValue) {
				if (class_exists('OCA\\OpenRegister\\Kernel\\Contracts\\Value\\' . $noteValue) === false) {
					require_once $stubsDir . '/OCA/OpenRegister/Kernel/Contracts/Value/' . $noteValue . '.php';
				}
			}

			require_once $stubsDir . '/OCA/OpenRegister/Kernel/Contracts/Notes/NoteWriterInterface.php';
		}

		// OpenRegister's actor-forwarded run (copied from openregister cbcab7cd4); the
		// issue-tracker write-back job runs its deferred entries through it.
		if (interface_exists('OCA\\OpenRegister\\Kernel\\Contracts\\Core\\ActorForwardedRunInterface') === false) {
			require_once $stubsDir . '/OCA/OpenRegister/Kernel/Contracts/Core/ActorForwardedRunInterface.php';
		}

		// OpenRegister main's PermissionHandler::hasPermission() takes one
		// PermissionAsk; DsoAccountRights builds it when the handler asks for it.
		if (class_exists('OCA\\OpenRegister\\Service\\Object\\PermissionAsk') === false) {
			require_once $stubsDir . '/OCA/OpenRegister/Service/Object/PermissionAsk.php';
		}

		if (class_exists('OCA\\OpenRegister\\Service\\ObjectServiceMapperAdapter') === false) {
			require_once $stubsDir . '/OCA/OpenRegister/Service/ObjectServiceMapperAdapter.php';
		}

		// OpenRegister's MCP attribute surface, copied from openregister
		// development 8e001f4ec1 (hermiq-ai-tooling): the attribute, the opt-in
		// interface, and the REAL scanner and validator, so the catalogue test
		// reads IntegriqAgentTools the way OpenRegister does.
		foreach (['Mcp/Attribute/McpTool', 'Mcp/IMcpScannableServices', 'Mcp/Service/Mcp/McpAnnotationValidator', 'Mcp/AttributeToolScanner'] as $mcpStub) {
			$mcpClass = 'OCA\\OpenRegister\\' . str_replace('/', '\\', $mcpStub);
			if (class_exists($mcpClass) === false && interface_exists($mcpClass) === false) {
				require_once $stubsDir . '/OCA/OpenRegister/' . $mcpStub . '.php';
			}
		}

		// A stub file that nothing requires is a stub that does not exist.
		// `SynchronizationContractService::persist()` calls
		// `(new SystemOperationContext())->run()` unguarded, so without this line three
		// tests error with `Class not found` — pointing at production code and
		// naming nothing about a missing stub.
		if (class_exists('OCA\\OpenRegister\\Service\\SystemOperationContext') === false) {
			require_once $stubsDir . '/OCA/OpenRegister/Service/SystemOperationContext.php';
		}

		// The scope contract OpenRegister publishes since it dropped the static
		// API. The class stub above stays the pre-contract shape, so both of
		// SystemWrite's paths are exercised.
		if (interface_exists('OCA\\OpenRegister\\Kernel\\Contracts\\SystemOperationContextInterface') === false) {
			require_once $stubsDir . '/OCA/OpenRegister/Kernel/Contracts/SystemOperationContextInterface.php';
		}

		// gate 23: integriq's inbound credential checks run in OpenRegister's
		// AuthorizationService. These are the REAL files, copied byte for byte
		// from openregister development 75088d6237 (#4361 landed), so the
		// tests verify real signed tokens against OpenRegister's own code and
		// not against a double. ConsumerMapper is the one stand-in: a required
		// constructor argument integriq never lets the service read. Order
		// matters: interfaces and value classes before the service.
		foreach (
			[
				'Exception/AuthenticationException',
				'Db/ConsumerMapper',
				'Service/Consumer/ConsumerSource',
				'Service/Consumer/ConsumerIdentity',
				'Service/Consumer/ConsumerAuthorization',
				'Service/Consumer/ResolvedConsumer',
				'Service/Consumer/RsaJwsVerifier',
				'Service/Consumer/JwtValidator',
				'Service/Consumer/EndpointAllowList',
				'Service/AuthorizationService',
			] as $authStub
		) {
			$authClass = 'OCA\\OpenRegister\\' . str_replace('/', '\\', $authStub);
			if (class_exists($authClass) === false && interface_exists($authClass) === false) {
				require_once $stubsDir . '/OCA/OpenRegister/' . $authStub . '.php';
			}
		}

		// The abstract base is a copy of OpenRegister's: it implements the
		// interface and throws its NotImplementedException, so both load first.
		if (interface_exists('OCA\\OpenRegister\\Service\\Integration\\IntegrationProvider') === false) {
			require_once $stubsDir . '/OCA/OpenRegister/Service/Integration/IntegrationProvider.php';
		}

		if (class_exists('OCA\\OpenRegister\\Exception\\NotImplementedException') === false) {
			require_once $stubsDir . '/OCA/OpenRegister/Exception/NotImplementedException.php';
		}

		if (class_exists('OCA\\OpenRegister\\Service\\Integration\\AbstractIntegrationProvider') === false) {
			require_once $stubsDir . '/OCA/OpenRegister/Service/Integration/AbstractIntegrationProvider.php';
		}

		// connector-catalog-ui: CatalogRegistryService reads OR's
		// IntegrationRegistry — stub both the interface and the registry
		// class so unit tests can mock them without a live OR install.
		if (interface_exists('OCA\\OpenRegister\\Service\\Integration\\IntegrationProvider') === false) {
			require_once $stubsDir . '/OCA/OpenRegister/Service/Integration/IntegrationProvider.php';
		}

		if (class_exists('OCA\\OpenRegister\\Service\\Integration\\IntegrationRegistry') === false) {
			require_once $stubsDir . '/OCA/OpenRegister/Service/Integration/IntegrationRegistry.php';
		}

		if (class_exists('OCA\\OpenRegister\\Db\\RegisterMapper') === false) {
			require_once $stubsDir . '/OCA/OpenRegister/Db/RegisterMapper.php';
		}

		if (class_exists('OCA\\OpenRegister\\Db\\SchemaMapper') === false) {
			require_once $stubsDir . '/OCA/OpenRegister/Db/SchemaMapper.php';
		}

		if (class_exists('OCA\\OpenRegister\\Service\\File\\FileTarget') === false) {
			require_once $stubsDir . '/OCA/OpenRegister/Service/File/FileTarget.php';
		}

		if (class_exists('OCA\\OpenRegister\\Service\\File\\FileTransfer') === false) {
			require_once $stubsDir . '/OCA/OpenRegister/Service/File/FileTransfer.php';
		}

		if (class_exists('OCA\\OpenRegister\\Service\\File\\FileUpload') === false) {
			require_once $stubsDir . '/OCA/OpenRegister/Service/File/FileUpload.php';
		}

		// The event apps contribute mapping Twig functions on.
		if (class_exists('OCA\\OpenRegister\\Service\\RegisterMappingFunctionsEvent') === false) {
			require_once $stubsDir . '/OCA/OpenRegister/Service/RegisterMappingFunctionsEvent.php';
		}

		if (class_exists('OCA\\OpenRegister\\Service\\FileService') === false) {
			require_once $stubsDir . '/OCA/OpenRegister/Service/FileService.php';
		}

		if (class_exists('OCA\\OpenRegister\\Db\\Mapping') === false) {
			require_once $stubsDir . '/OCA/OpenRegister/Db/Mapping.php';
		}

		// OC\Hooks\Emitter — required by OCP\Files\IRootFolder at interface-load time.
		//
		// Bare mode only, like the Doctrine stubs: core defines this itself, and
		// its OC\Files\Node\LazyFolder implements it. The stub's declaration is
		// kept byte-compatible with core's as a second line of defence, since a
		// mismatch here is a parse-time fatal rather than a test failure.
		if ($ncPresent === false && interface_exists('OC\\Hooks\\Emitter') === false) {
			require_once $stubsDir . '/OC/Hooks/Emitter.php';
		}

		// flow-workflowengine-integration: OC\AppFramework\Http\Request stub.
		// EndpointService::buildSyntheticRequest() constructs NC's REAL
		// concrete IRequest implementation at runtime (design.md Decision 5);
		// it is a private `\OC\` class, absent from the standalone
		// `nextcloud/ocp` dev-dependency, so EndpointServiceTest needs this
		// stand-in to exercise triggerFromFlow() without a live NC install.
		if ($ncPresent === false && class_exists('OC\\AppFramework\\Http\\Request') === false) {
			require_once $stubsDir . '/OC/AppFramework/Http/Request.php';
		}

		// api-product-gateway: OC\AppFramework\Http stub (STATUS_* constants) —
		// see tests/stubs/OC/AppFramework/Http.php docblock for why this was a
		// pre-existing, previously-unsurfaced gap.
		if ($ncPresent === false && class_exists('OC\\AppFramework\\Http') === false) {
			require_once $stubsDir . '/OC/AppFramework/Http.php';
		}

		// OC\AppFramework\DependencyInjection\DIContainer: the declared type of
		// App::$container on NC 35, absent from nextcloud/ocp. Bare mode only.
		if ($ncPresent === false && class_exists('OC\\AppFramework\\DependencyInjection\\DIContainer') === false) {
			require_once $stubsDir . '/OC/AppFramework/DependencyInjection/DIContainer.php';
		}

		if (class_exists('OCA\\OpenRegister\\Service\\OrganisationService') === false) {
			require_once $stubsDir . '/OCA/OpenRegister/Service/OrganisationService.php';
		}

		// ADR-078 deferral contract (gate-61). ViewDeletedEventListener injects
		// ListenerDeferralService so its cascade runs in a background job under
		// the captured actor rather than inside the user's delete request.
		if (class_exists('OCA\\OpenRegister\\Service\\Deferral\\ListenerDeferralService') === false) {
			require_once $stubsDir . '/OCA/OpenRegister/Service/Deferral/ListenerDeferralService.php';
		}

		// The other half of the ADR-078 deferral contract: the context value
		// object the job list hands back, and the QueuedJob base class that
		// re-establishes the captured actor around runDeferred(). Without
		// these, DeferredViewCascadeJob cannot be loaded at all — which is
		// exactly why it shipped with zero executed statements.
		//
		// Order matters: ActorForwardedJob references DeferredListenerContext
		// in its abstract method signature.
		if (class_exists('OCA\\OpenRegister\\Service\\Deferral\\DeferredListenerContext') === false) {
			require_once $stubsDir . '/OCA/OpenRegister/Service/Deferral/DeferredListenerContext.php';
		}

		if (class_exists('OCA\\OpenRegister\\BackgroundJob\\Support\\ActorForwardingServices') === false) {
			require_once $stubsDir . '/OCA/OpenRegister/BackgroundJob/Support/ActorForwardingServices.php';
		}

		if (class_exists('OCA\\OpenRegister\\BackgroundJob\\ActorForwardedJob') === false) {
			require_once $stubsDir . '/OCA/OpenRegister/BackgroundJob/ActorForwardedJob.php';
		}

		if (class_exists('OCA\\OpenRegister\\Service\\RegisterResolverService') === false) {
			require_once $stubsDir . '/OCA/OpenRegister/Service/RegisterResolverService.php';
		}

		// Credential-broker stubs (source-broker-credentials change). The
		// broker stub mirrors the OR origin/development request() signature
		// WITHOUT the acting-user parameter, so the reflection-based
		// feature-detection path is exercised realistically in tests.
		if (class_exists('OCA\\OpenRegister\\Service\\Credential\\CredentialBrokerService') === false) {
			require_once $stubsDir . '/OCA/OpenRegister/Service/Credential/CredentialBrokerService.php';
		}

		if (class_exists('OCA\\OpenRegister\\Service\\Credential\\CredentialAccessDeniedException') === false) {
			require_once $stubsDir . '/OCA/OpenRegister/Service/Credential/CredentialAccessDeniedException.php';
		}

		if (class_exists('OCA\\OpenRegister\\Service\\Credential\\CredentialUpstreamException') === false) {
			require_once $stubsDir . '/OCA/OpenRegister/Service/Credential/CredentialUpstreamException.php';
		}

		// Handoff engine stubs (open-formulieren-intake change). Nothing in lib/
		// injects HandoffService since open-formulieren-submits-into-its-case
		// task 1.4; HandoffException/NotAuthorizedException stay for the tests
		// that still name them.
		if (class_exists('OCA\\OpenRegister\\Service\\Handoff\\HandoffService') === false) {
			require_once $stubsDir . '/OCA/OpenRegister/Service/Handoff/HandoffService.php';
		}

		if (class_exists('OCA\\OpenRegister\\Exception\\HandoffException') === false) {
			require_once $stubsDir . '/OCA/OpenRegister/Exception/HandoffException.php';
		}

		if (class_exists('OCA\\OpenRegister\\Exception\\NotAuthorizedException') === false) {
			require_once $stubsDir . '/OCA/OpenRegister/Exception/NotAuthorizedException.php';
		}

		// ValidationException — what ProductSubscriptionsController catches to
		// turn a failed activation into a 400 instead of a 500. Missing here
		// made both of that test's failure cases error out on the NC stable31
		// legs (no openregister checkout) while stable32 passed.
		if (class_exists('OCA\\OpenRegister\\Exception\\ValidationException') === false) {
			require_once $stubsDir . '/OCA/OpenRegister/Exception/ValidationException.php';
		}

		// ReferentialIntegrityException and its DeletionAnalysis, copied from
		// openregister development 98a3469c0f: what a permanent delete throws
		// when another object restricts it (synchronisation-source-destruction-purge).
		if (class_exists('OCA\\OpenRegister\\Dto\\DeletionAnalysis') === false) {
			require_once $stubsDir . '/OCA/OpenRegister/Dto/DeletionAnalysis.php';
		}

		if (class_exists('OCA\\OpenRegister\\Exception\\ReferentialIntegrityException') === false) {
			require_once $stubsDir . '/OCA/OpenRegister/Exception/ReferentialIntegrityException.php';
		}

		// OCA\OpenRegister\Event\Object{Created,Updated,Deleted}Event stubs —
		// peer app not in vendor. Used by outbound-webhooks-activation's
		// CloudEventListenerTest to construct real event instances (PHPUnit
		// cannot mock these: they are constructor-only DTOs in the real app,
		// and mocking them would not exercise the
		// getObject()/getNewObject()/getOldObject() shape this listener
		// depends on).
		if (class_exists('OCA\\OpenRegister\\Event\\RegistrySubscriptionRequestedEvent') === false) {
			require_once $stubsDir . '/OCA/OpenRegister/Event/RegistrySubscriptionRequestedEvent.php';
		}

		if (class_exists('OCA\\OpenRegister\\Event\\ObjectCreatedEvent') === false) {
			require_once $stubsDir . '/OCA/OpenRegister/Event/ObjectCreatedEvent.php';
		}

		if (class_exists('OCA\\OpenRegister\\Event\\ObjectUpdatedEvent') === false) {
			require_once $stubsDir . '/OCA/OpenRegister/Event/ObjectUpdatedEvent.php';
		}

		if (class_exists('OCA\\OpenRegister\\Event\\ObjectDeletedEvent') === false) {
			require_once $stubsDir . '/OCA/OpenRegister/Event/ObjectDeletedEvent.php';
		}

		if (class_exists('OCA\\OpenRegister\\Event\\ObjectDeletingEvent') === false) {
			require_once $stubsDir . '/OCA/OpenRegister/Event/ObjectDeletingEvent.php';
		}

		if (class_exists('OCA\\OpenRegister\\Event\\ObjectLeavingEvent') === false) {
			require_once $stubsDir . '/OCA/OpenRegister/Event/ObjectLeavingEvent.php';
		}

		if (interface_exists('OCA\\OpenRegister\\Notifications\\Service\\Notification\\RecipientResolverInterface') === false) {
			require_once $stubsDir . '/OCA/OpenRegister/Notifications/Service/Notification/RecipientResolverInterface.php';
		}

		// OpenRegister's scheduled-notification grammar and its annotation
		// validator with the rule validators it delegates to, copied verbatim
		// from openregister main (0f8e856049) so the register's scheduled
		// rules are validated, parsed and matched by the code that runs them
		// live. Interfaces first: the validator implements one.
		if (interface_exists('OCA\\OpenRegister\\Service\\Notification\\ReferencedAddressNotifierInterface') === false) {
			require_once $stubsDir . '/OCA/OpenRegister/Service/Notification/ReferencedAddressNotifierInterface.php';
		}

		$notificationClasses = [
			'NotificationAnnotationValidatorInterface',
			'ScheduledFilterGrammar',
			'ScheduledFilterPosition',
			'ScheduledFilterClause',
			'ScheduledFilterDates',
			'ScheduledFilterParser',
			'ScheduledFilterTarget',
			'ScheduledFilterEvaluator',
			'ForcedChannelPolicy',
			'DeclaredTrigger',
			'RecipientEntry',
			'NotificationRuleContext',
			'NotificationSchemaFacts',
			'NotificationTriggerValidator',
			'NotificationRecipientValidator',
			'NotificationContentValidator',
			'NotificationDigestValidator',
			'NotificationTransportValidator',
			'NotificationAnnotationValidator',
		];
		foreach ($notificationClasses as $notificationClass) {
			$notificationFqcn = 'OCA\\OpenRegister\\Notifications\\Service\\Notification\\'.$notificationClass;
			if (class_exists($notificationFqcn) === false && interface_exists($notificationFqcn) === false) {
				require_once $stubsDir . '/OCA/OpenRegister/Notifications/Service/Notification/'.$notificationClass.'.php';
			}
		}

		if (class_exists('OCA\\OpenRegister\\Event\\ObjectCreatingEvent') === false) {
			require_once $stubsDir . '/OCA/OpenRegister/Event/ObjectCreatingEvent.php';
		}

		if (class_exists('OCA\\OpenRegister\\Event\\ObjectUpdatingEvent') === false) {
			require_once $stubsDir . '/OCA/OpenRegister/Event/ObjectUpdatingEvent.php';
		}

		// nextcloud-event-hub: the four OCP\Calendar\Events\* stubs that used to
		// be required here are GONE, along with tests/stubs/OCP/Calendar/ (#1174).
		// They existed because those classes are `@since 32.0.0` and this repo
		// pinned `nextcloud/ocp: dev-stable29`, so vendor/nextcloud/ocp did not
		// carry them. The pin is now `^32.0` and it does, so the calendar
		// listeners are exercised against the REAL OCP classes — a hand-written
		// stub of an API you also declare a hard dependency on can only ever
		// agree with itself.
		//
		// nextcloud-event-hub: OCA\DAV\Events\Cached* stubs — `dav` is an NC
		// core app not present in the standalone composer dev-environment.
		if (class_exists('OCA\\DAV\\Events\\CachedCalendarObjectCreatedEvent') === false) {
			require_once $stubsDir . '/OCA/DAV/Events/CachedCalendarObjectCreatedEvent.php';
			require_once $stubsDir . '/OCA/DAV/Events/CachedCalendarObjectUpdatedEvent.php';
			require_once $stubsDir . '/OCA/DAV/Events/CachedCalendarObjectDeletedEvent.php';
		}

		// nextcloud-event-hub: OCA\Tables\* stubs — optional App Store app,
		// not present in this environment (verified against public source —
		// see discovery.md). Model must load before the events that type-hint it.
		if (class_exists('OCA\\Tables\\Model\\Public\\Row') === false) {
			require_once $stubsDir . '/OCA/Tables/Model/Public/Row.php';
			require_once $stubsDir . '/OCA/Tables/Event/AbstractRowEvent.php';
			require_once $stubsDir . '/OCA/Tables/Event/RowAddedEvent.php';
			require_once $stubsDir . '/OCA/Tables/Event/RowUpdatedEvent.php';
			require_once $stubsDir . '/OCA/Tables/Event/RowDeletedEvent.php';
		}

		// nextcloud-event-hub: OCA\Forms\* stubs — optional App Store app,
		// not present in this environment (verified against public source —
		// see discovery.md). Db entities must load before the events that
		// type-hint them.
		if (class_exists('OCA\\Forms\\Db\\Form') === false) {
			require_once $stubsDir . '/OCA/Forms/Db/Form.php';
			require_once $stubsDir . '/OCA/Forms/Db/Submission.php';
			require_once $stubsDir . '/OCA/Forms/Events/AbstractFormEvent.php';
			require_once $stubsDir . '/OCA/Forms/Events/FormSubmittedEvent.php';
		}

		// adopt-apphost: AppHost boilerplate stubs (peer app not in vendor).
		// The leaf `IntegriqAdmin` (Settings + Sections) and
		// `InitializeActions` classes extend these directly, so autoloading
		// the subclass requires the parent to resolve.
		foreach (['SettingsPlacement', 'SectionAppearance', 'AdminFormServices'] as $settingsValue) {
			if (class_exists('OCA\\OpenRegister\\AppHost\\Settings\\' . $settingsValue) === false) {
				require_once $stubsDir . '/OCA/OpenRegister/AppHost/Settings/' . $settingsValue . '.php';
			}
		}

		if (class_exists('OCA\\OpenRegister\\AppHost\\Settings\\GenericAdminSettings') === false) {
			require_once $stubsDir . '/OCA/OpenRegister/AppHost/Settings/GenericAdminSettings.php';
		}

		if (class_exists('OCA\\OpenRegister\\AppHost\\Settings\\GenericSettingsSection') === false) {
			require_once $stubsDir . '/OCA/OpenRegister/AppHost/Settings/GenericSettingsSection.php';
		}

		if (class_exists('OCA\\OpenRegister\\AppHost\\Service\\GenericActionAuthService') === false) {
			require_once $stubsDir . '/OCA/OpenRegister/AppHost/Service/GenericActionAuthService.php';
		}

		if (class_exists('OCA\\OpenRegister\\AppHost\\Repair\\GenericInitializeActions') === false) {
			require_once $stubsDir . '/OCA/OpenRegister/AppHost/Repair/GenericInitializeActions.php';
		}

		// Flow-engine stubs (integriq-flow-nodes change). The two
		// contributed node classes `implements IFlowNode`, so the interface
		// must exist before they are parsed — exactly the compile-time
		// reference the runtime `class_exists()` guard in Application.php
		// exists to avoid resolving on an instance without a flow engine.
		if (class_exists('OCA\\OpenRegister\\Service\\Flow\\FlowNodeCall') === false) {
			require_once $stubsDir . '/OCA/OpenRegister/Service/Flow/FlowNodeCall.php';
		}

		if (interface_exists('OCA\\OpenRegister\\Service\\Flow\\IFlowNode') === false) {
			require_once $stubsDir . '/OCA/OpenRegister/Service/Flow/IFlowNode.php';
		}

		if (class_exists('OCA\\OpenRegister\\Service\\Flow\\FlowNodeRegistry') === false) {
			require_once $stubsDir . '/OCA/OpenRegister/Service/Flow/FlowNodeRegistry.php';
		}

		if (class_exists('OCA\\OpenRegister\\Service\\Flow\\RegisterFlowNodesEvent') === false) {
			require_once $stubsDir . '/OCA/OpenRegister/Service/Flow/RegisterFlowNodesEvent.php';
		}

		// flow-native-synchronization: the page-level sync nodes additionally
		// `implements IFlowNodeConfigKeys, IFlowNodeConfigForm` and build their
		// output through FlowItems — same compile-time-reference reasoning as
		// IFlowNode above. These three are verbatim copies of the real
		// OpenRegister files, so bare mode parses exactly what a server runs.
		if (interface_exists('OCA\\OpenRegister\\Service\\Flow\\IFlowNodeConfigKeys') === false) {
			require_once $stubsDir . '/OCA/OpenRegister/Service/Flow/IFlowNodeConfigKeys.php';
		}

		if (interface_exists('OCA\\OpenRegister\\Service\\Flow\\IFlowNodeConfigForm') === false) {
			require_once $stubsDir . '/OCA/OpenRegister/Service/Flow/IFlowNodeConfigForm.php';
		}

		if (class_exists('OCA\\OpenRegister\\Service\\Flow\\FlowItems') === false) {
			require_once $stubsDir . '/OCA/OpenRegister/Service/Flow/FlowItems.php';
		}

		// Pre-existing bare-mode gap, closed while wiring the three above:
		// SourceCallNode `implements IFlowNodeLogActions` and takes a real
		// FlowConcurrency in FlowNodeListenerTest, so without these two the
		// listener tests errored in bare mode while passing in-server.
		if (interface_exists('OCA\\OpenRegister\\Service\\Flow\\IFlowNodeLogActions') === false) {
			require_once $stubsDir . '/OCA/OpenRegister/Service/Flow/IFlowNodeLogActions.php';
		}

		if (class_exists('OCA\\OpenRegister\\Service\\Flow\\FlowConcurrency') === false) {
			require_once $stubsDir . '/OCA/OpenRegister/Service/Flow/FlowConcurrency.php';
		}

		if (class_exists('OCA\\OpenRegister\\Service\\Flow\\FlowSuspension') === false) {
			require_once $stubsDir . '/OCA/OpenRegister/Service/Flow/FlowSuspension.php';
		}

		// retire-integriq-flow-schema: ApprovalRequestNode rides on the
		// engine's await-signal semantics — it throws FlowStop on a rejected
		// or expired approval and reads/writes its FlowNodeResumeState slot
		// (whose parent FlowResumeState must parse first). All three are
		// verbatim copies of the real OpenRegister files.
		if (class_exists('OCA\\OpenRegister\\Service\\Flow\\FlowStop') === false) {
			require_once $stubsDir . '/OCA/OpenRegister/Service/Flow/FlowStop.php';
		}

		if (class_exists('OCA\\OpenRegister\\Service\\Flow\\FlowResumeState') === false) {
			require_once $stubsDir . '/OCA/OpenRegister/Service/Flow/FlowResumeState.php';
		}

		if (class_exists('OCA\\OpenRegister\\Service\\Flow\\FlowNodeResumeState') === false) {
			require_once $stubsDir . '/OCA/OpenRegister/Service/Flow/FlowNodeResumeState.php';
		}

		// Contract-sweep-reports-completed: ContractSweepNode `implements
		// IFlowEndNode`, a marker interface, so its own type satisfies the
		// connectivity check without a trailing `openregister.end` node, which
		// used to make every generated sync report `stopped` instead of
		// `completed`. Verbatim copy of the real OpenRegister file.
		if (interface_exists('OCA\\OpenRegister\\Service\\Flow\\IFlowEndNode') === false) {
			require_once $stubsDir . '/OCA/OpenRegister/Service/Flow/IFlowEndNode.php';
		}

		// Flow-run-step-summaries: SourcePaginateNode, ContractMatchNode,
		// ContractCommitNode and ContractSweepNode all write a per-hop summary
		// (fetched/paged counts, contract outcome tallies, commit counts, swept
		// count) onto the run log through this handle, the same mechanism
		// FlowMessagingService already uses for `report.messaging`. A subset of
		// the real OpenRegister class (see the stub's own docblock).
		if (class_exists('OCA\\OpenRegister\\Service\\Flow\\FlowStepReport') === false) {
			require_once $stubsDir . '/OCA/OpenRegister/Service/Flow/FlowStepReport.php';
		}
	}
}

// Bootstrap Nextcloud only when the root is an installed instance (i.e., in a
// properly provisioned dev/CI environment). A bare source tree was reported
// above and runs in pure-unit mode: OCP stubs are sufficient for unit-only
// test suites.
//
// $ncPresent, decided at the top of this file, is the same condition; the core
// and vendor stubs above were skipped precisely because this block is about to
// run and provide the real classes.
if ($ncPresent === true) {
	try {
		require_once $ncBase;
	} catch (\Throwable $e) {
		// The tree IS installed, so the dangerous case this guard exists for
		// (loading a bare source tree) did not happen. base.php still failed
		// part-way.
		//
		// This does NOT abort. `OC::$server` is a typed static, so a half-built
		// container cannot be unset, and aborting was tried: it turned all six
		// PHPUnit legs red on a suite that passes (humaniq, 2026-09-08). The
		// runaway this guard exists for needs an autowiring lookup to reach the
		// poisoned container, this app has none in lib, and phpunit.xml's 2G cap
		// bounds one anyway.
		//
		// So: say plainly that the container is unreliable, and let the pure unit
		// tests run. A container-bound test failing loudly is the intended outcome.
		fwrite(
			STDERR,
			sprintf(
				"[integriq/tests/bootstrap] Nextcloud at %s could not finish booting (%s).\n"
				. "  \\OC::\$server now holds a HALF-BUILT container and cannot be unset. Pure unit tests\n"
				. "  continue; anything resolving a service from that container is UNVERIFIED by this run.\n",
				$ncRoot,
				$e->getMessage()
			)
		);
	}

	// Load Test\TestCase and other NC test classes (NC convention).
	if (file_exists(__DIR__ . '/../../../tests/autoload.php') === true) {
		require_once __DIR__ . '/../../../tests/autoload.php';
	}

	// Load all enabled apps if Nextcloud is available.
	if (class_exists('OC_App')) {
		\OC_App::loadApps();

		// Load our specific app.
		\OC_App::loadApp('integriq');

		// Clear hooks for testing.
		OC_Hook::clear();
	}
}
