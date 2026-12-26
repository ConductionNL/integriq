<?php

/**
 * Integriq Software Catalogue Service.
 *
 * Service for handling Software Catalogue operations. Provides functionality
 * for managing software catalogue items, including version management,
 * synchronization, view extension and event handling.
 *
 * @category Service
 * @package  OCA\Integriq\Service
 *
 * @author    Conduction Development Team <info@conduction.nl>
 * @copyright 2024 Conduction B.V.
 * @license   EUPL-1.2 https://joinup.ec.europa.eu/collection/eupl/eupl-text-eupl-12
 *
 * @version GIT: <git_id>
 *
 * @link https://www.Integriq.nl
 *
 * @SuppressWarnings(PHPMD.ShortVariable)
 * @SuppressWarnings(PHPMD.MissingImport)
 * @SuppressWarnings(PHPMD.UnusedLocalVariable)
 * @SuppressWarnings(PHPMD.UnusedPrivateMethod)
 *
 * SPDX-FileCopyrightText: 2025 Conduction B.V. <info@conduction.nl>
 * SPDX-License-Identifier: EUPL-1.2
 */

namespace OCA\Integriq\Service;

use Exception;
use OCA\OpenRegister\Db\ObjectEntity;
use OCA\OpenRegister\Db\SchemaMapper;
use OCA\OpenRegister\Kernel\Contracts\Value\ObjectFindOptions;
use OCA\OpenRegister\Kernel\Contracts\Value\ObjectSaveOptions;
use OCP\AppFramework\Db\DoesNotExistException;
use OCP\IAppConfig;
use Psr\Log\LoggerInterface;
use React\Promise\Deferred;
use React\Promise\Promise;
use React\Promise\PromiseInterface;
use function React\Promise\all;

/**
 * Handles Software Catalogue model/view extension and organisation/contact lifecycle events.
 */
class SoftwareCatalogueService implements SoftwareCatalogueServiceInterface {

	public const SUFFIX = '-sc';

	/**
	 * Software catalogue slug suffix — read from admin-config
	 * `integriq.software_catalogue.suffix` (default `-sc`).
	 *
	 * @var string
	 */
	private string $suffix;

	/**
	 * Array to store all elements from the model.
	 *
	 * @var array
	 */
	private array $elements = [];

	/**
	 * Array to store all relations from the model.
	 *
	 * @var array
	 */
	private array $relations = [];

	/**
	 * Cache of previously-extended views, indexed numerically.
	 *
	 * @var array
	 */
	private array $existingViews = [];

	/**
	 * Constructor for SoftwareCatalogueService.
	 *
	 * @param LoggerInterface $logger The logger instance.
	 * @param SourceMappingService $objectService The source mapping service for accessing OpenRegister.
	 * @param SchemaMapper $schemaMapper The schema mapper for accessing OpenRegister.
	 * @param IAppConfig $appConfig App config to read admin-tunable suffix.
	 *
	 * @spec openspec/changes/archive/2026-06-14-openconnector-adopt-or-abstractions/tasks.md#phase-7
	 */
	public function __construct(
		private readonly LoggerInterface $logger,
		private readonly SourceMappingService $objectService,
		private readonly SchemaMapper $schemaMapper,
		IAppConfig $appConfig,
	) {
		$this->suffix = $appConfig->getValueString(
			app: 'integriq',
			key: 'software_catalogue.suffix',
			default: '-sc'
		);

	}//end __construct()

	/**
	 * Extend all views for a model.
	 *
	 * @param integer|string $modelId The id of the model for which the views should be extended.
	 *
	 * @return PromiseInterface The resulting promises.
	 *
	 * @throws \Psr\Container\ContainerExceptionInterface Container failure.
	 * @throws \Psr\Container\NotFoundExceptionInterface Container miss.
	 *
	 * @spec openspec/specs/software-catalogus-events/spec.md
	 */
	public function extendModel(int|string $modelId): PromiseInterface {
		// Create a deferred object to manage the promise.
		$deferred = new Deferred();

		// Get the OpenRegister service.
		$openRegister = $this->objectService->getOpenRegisters();
		if ($openRegister === null) {
			$deferred->reject(new Exception('OpenRegister service is not available'));
			return $deferred->promise();
		}

		$modelObject = $openRegister->find($modelId, new ObjectFindOptions(register: 'vng-gemma', schema: 'model'));
		$model = $modelObject->jsonSerialize();
		$views = $model['views'];

		// Set the register and schema.
		$openRegister->setRegister($modelObject->getRegister());
		$extendViewSchema = $this->schemaMapper->find('extendview');
		$openRegister->setSchema($extendViewSchema);

		// Find all views that have been extended before.
		$this->existingViews = $openRegister->findAll(
			[
				'filters' => [
					'register' => $modelObject->getRegister(),
					'schema' => $extendViewSchema->getId(),
				],
			]
		);

		// Extend all views.
		all([$views, $model])
			->then(
				function ($data) use ($deferred, $openRegister) {
					[$views, $model] = $data;

					$promises = array_map(
						function ($view) use ($model) {
							$this->extendView(viewPromise: $view, modelPromise: $model);
						},
						$views
					);

					all($promises)
						->then(
							onRejected: function ($error) use ($deferred) {
								$deferred->reject($error);
							}
						);
				}
			);

		// Marks the rejection as handled here; the caller's own handler reads the reason.
		$deferred->promise()->catch(
			static function (): void {
			}
		);

		return $deferred->promise();
	}//end extendModel()

	/**
	 * Extends a view by fetching it from the object store and processing its nodes in parallel.
	 *
	 * @param array $viewPromise The view to extend.
	 * @param array $modelPromise The model used for extension.
	 *
	 * @return PromiseInterface A promise that resolves when all nodes have been processed.
	 *
	 * @throws DoesNotExistException If the view or model does not exist in the object store.
	 *
	 * @psalm-return PromiseInterface<void>
	 *
	 * @spec openspec/specs/software-catalogus-events/spec.md
	 */
	public function extendView(array $viewPromise, array $modelPromise): PromiseInterface {
		// Create a deferred object to manage the promise.
		$deferred = new Deferred();

		// Get the OpenRegister service.
		$openRegister = $this->objectService->getOpenRegisters();
		if ($openRegister === null) {
			$deferred->reject(new Exception('OpenRegister service is not available'));
			return $deferred->promise();
		}

		// Fetch both view and model objects.
		// Lets get the extendView from the schema mapper by slug.
		$extendViewSchema = $this->schemaMapper->find('extendview');
		unset($viewPromise['@self'], $viewPromise['id']);

		$id = $this->existingViewUuid(identifier: $viewPromise['identifier']);

		// Lets prepare the object service for saving to the extend view.
		$openRegister->setSchema($extendViewSchema);

		$this->elements = $modelPromise['elements'];
		$this->relations = $modelPromise['relationships'];
		$nodes = $viewPromise['nodes'];
		$connections = $viewPromise['connections'];

		// Process both objects.
		all([$viewPromise, $modelPromise, $nodes, $connections])
			->then($this->onViewAndModel(deferred: $deferred, id: $id))
			->otherwise($this->rejecter(deferred: $deferred));
		// Marks the rejection as handled here; the caller's own handler reads the reason.
		$deferred->promise()->catch(
			function (): void {
			}
		);

		return $deferred->promise();
	}//end extendView()

	/**
	 * The callback that extends every node and connection once the view and model resolved, then saves the view.
	 *
	 * @param Deferred    $deferred The deferred to reject when the view or model is missing or a step fails.
	 * @param string|null $id       The uuid of the already stored view, or null for a new one.
	 *
	 * @return callable The callback for the resolved [view, model, nodes, connections].
	 *
	 * @spec openspec/specs/software-catalogus-events/spec.md
	 */
	private function onViewAndModel(Deferred $deferred, ?string $id): callable {
		return function (array $results) use ($deferred, $id) {
			[$view, $model, $nodes, $connections] = $results;

			if ($view === null || $model === null) {
				$deferred->reject(new DoesNotExistException('View or model not found'));
				return;
			}

			all($this->extensionPromises(nodes: $nodes, connections: $connections))
				->then($this->saveCallback(resolved: ['view' => $view, 'model' => $model], id: $id))
				->otherwise($this->rejecter(deferred: $deferred));
		};
	}//end onViewAndModel()

	/**
	 * Every node and connection extended in parallel using ReactPHP.
	 *
	 * @param array $nodes       The nodes of the view.
	 * @param array $connections The connections of the view.
	 *
	 * @return array The promises, one per node and connection.
	 */
	private function extensionPromises(array $nodes, array $connections): array {
		return array_merge(array_map([$this, 'extendNode'], $nodes), array_map([$this, 'extendConnection'], $connections));
	}//end extensionPromises()

	/**
	 * The callback that saves the extended view once every node and connection resolved.
	 *
	 * @param array       $resolved The resolved `view` and `model`.
	 * @param string|null $id       The uuid of the already stored view, or null for a new one.
	 *
	 * @return callable The callback for the extended results.
	 */
	private function saveCallback(array $resolved, ?string $id): callable {
		return function (array $results) use ($resolved, $id) {
			$this->saveExtendedView(view: $resolved['view'], model: $resolved['model'], results: $results, id: $id);
		};
	}//end saveCallback()

	/**
	 * The callback that rejects a deferred with the error it receives.
	 *
	 * @param Deferred $deferred The deferred to reject.
	 *
	 * @return callable The rejection callback.
	 *
	 * @spec openspec/specs/software-catalogus-events/spec.md
	 */
	private function rejecter(Deferred $deferred): callable {
		return function ($error) use ($deferred) {
			$deferred->reject($error);
		};
	}//end rejecter()

	/**
	 * The uuid of the already stored view with this identifier, or null when there is none.
	 *
	 * @param string $identifier The view identifier.
	 *
	 * @return string|null The uuid.
	 */
	private function existingViewUuid(string $identifier): ?string {
		$existingObjects = array_filter(
			$this->existingViews,
			function (ObjectEntity $view) use ($identifier) {
				return $view->jsonSerialize()['identifier'] === $identifier;
			}
		);

		if ($existingObjects === []) {
			return null;
		}

		return array_shift($existingObjects)->getUuid();
	}//end existingViewUuid()

	/**
	 * Store the view with its extended nodes and connections (relationships) and its model.
	 *
	 * @param array       $view    The view.
	 * @param array       $model   The model it belongs to.
	 * @param array       $results The extended nodes and connections.
	 * @param string|null $id      The uuid of the stored view, null for a new one.
	 *
	 * @return void
	 */
	private function saveExtendedView(array $view, array $model, array $results, ?string $id): void {
		$view['model'] = ($model['id'] ?? $model['@self']['id']);
		$view['nodes'] = array_values(
			array_filter($results, fn ($result) => $result['type'] !== 'Relationship')
		);
		$view['connections'] = array_values(
			array_filter($results, fn ($result) => $result['type'] === 'Relationship')
		);

		$this->objectService->getOpenRegisters()->saveObject($view, new ObjectSaveOptions(uuid: $id));
	}//end saveExtendedView()

	/**
	 * Extends a single node using the global elements and relations.
	 *
	 * @param array $node The node to extend.
	 *
	 * @return PromiseInterface A promise that resolves with the extended node.
	 *
	 * @psalm-return PromiseInterface<array>
	 *
	 * @spec openspec/specs/software-catalogus-events/spec.md
	 */
	private function extendNode(array $node): PromiseInterface {
		return new Promise(
			function ($resolve, $reject) use ($node) {
				try {
					if (str_ends_with($node['identifier'], $this->suffix) === false) {
						$node['identifier'] = $node['identifier'] . $this->suffix;
					}

					// Find matching element for this node.
					$element = $this->findElementForNode(node: $node);
					if ($element === null) {
						$this->logger->warning('No matching element found for node', ['node' => $node]);
						$resolve($node);
						return;
					}

					// Find relations for this element.
					$relations = $this->findRelationsForElement(element: $element);

					// Extend the node with element properties.
					$node['element'] = $element;

					// Check if the node has nested nodes that need to be extended.
					if (isset($node['nodes']) === false || is_array($node['nodes']) === false) {
						$resolve($node);
						return;
					}

					// Process nested nodes in parallel.
					$nestedPromises = array_map([$this, 'extendNode'], $node['nodes']);

					all($nestedPromises)
						->then(
							function (array $extendedNestedNodes) use ($node, $resolve) {
								$node['nodes'] = $extendedNestedNodes;
								$resolve($node);
							}
						)
						->otherwise(
							function ($error) use ($reject) {
								$reject($error);
							}
						);
				} catch (\Exception $e) {
					$this->logger->error(
						'Failed to extend node: ' . $e->getMessage(),
						[
							'exception' => $e,
							'node' => $node,
						]
					);
					$reject($e);
				}//end try
			}
		);

	}//end extendNode()

	/**
	 * Extend connections in the same way as we extend nodes.
	 *
	 * @param array $connection The connection to extend.
	 *
	 * @return PromiseInterface The resulting promise.
	 *
	 * @spec openspec/specs/software-catalogus-events/spec.md
	 */
	private function extendConnection(array $connection): PromiseInterface {
		return new Promise(
			function ($resolve, $reject) use ($connection) {
				try {
					if (str_ends_with($connection['identifier'], $this->suffix) === false) {
						$connection['identifier'] = $connection['identifier'] . $this->suffix;
					}

					// Find matching element for this node.
					$relationship = $this->findRelationForConnection(connection: $connection);
					if ($relationship === null) {
						$this->logger->warning('No matching element found for node', ['node' => $connection]);
						$resolve($connection);
						return;
					}

					// Find relations for this element.
					// Extend the node with element properties.
					$connection['relationship'] = $relationship;

					if (str_ends_with(haystack: $connection['source'], needle: $this->suffix) === false) {
						$connection['source'] = $connection['source'] . $this->suffix;
					}

					if (str_ends_with(haystack: $connection['target'], needle: $this->suffix) === false) {
						$connection['target'] = $connection['target'] . $this->suffix;
					}

					$resolve($connection);
				} catch (\Exception $e) {
					$this->logger->error(
						'Failed to extend node: ' . $e->getMessage(),
						[
							'exception' => $e,
							'node' => $connection,
						]
					);
					$reject($e);
				}//end try
			}
		);

	}//end extendConnection()

	/**
	 * Finds the matching element for a given node.
	 *
	 * @param array $node The node to find an element for.
	 *
	 * @return array|null The matching element or null if not found.
	 *
	 * @spec openspec/specs/software-catalogus-events/spec.md
	 */
	private function findElementForNode(array $node): ?array {
		if (isset($node['elementRef']) === false) {
			return null;
		}

		$index = array_search(needle: $node['elementRef'], haystack: array_column(array: $this->elements, column_key: 'identifier'), strict: true);

		if ($index !== false) {
			return $this->elements[$index];
		}

		return null;
	}//end findElementForNode()

	/**
	 * Finds the matching relationship for a given connection.
	 *
	 * @param array $connection The connection to find a relationship for.
	 *
	 * @return array|null The matching relationship or null if not found.
	 *
	 * @spec openspec/specs/software-catalogus-events/spec.md
	 */
	private function findRelationForConnection(array $connection): ?array {
		if (isset($connection['relationshipRef']) === false) {
			return null;
		}

		$index = array_search(
			needle: $connection['relationshipRef'],
			haystack: array_column(array: $this->relations, column_key: 'identifier'),
			strict: true
		);

		if ($index !== false) {
			return $this->relations[$index];
		}

		return null;
	}//end findRelationForConnection()

	/**
	 * Finds all relations for a given element.
	 *
	 * Iterate over each relation to find those associated with the given element.
	 *
	 * Check if the element's ID matches the source or target of the relation.
	 *
	 * Add the matching relation to the relations array.
	 *
	 * Return the array of found relations.
	 *
	 * @param array $element The element to find relations for.
	 *
	 * @return array Array of relations.
	 *
	 * @spec openspec/specs/software-catalogus-events/spec.md
	 */
	private function findRelationsForElement(array $element): array {
		$relations = [];
		foreach ($this->relations as $relation) {
			if ($relation['source'] === $element['identifier']
				|| $relation['target'] === $element['identifier']
			) {
				$relations[] = $relation;
			}
		}

		return $relations;
	}//end findRelationsForElement()
}//end class
