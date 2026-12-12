<?php

/**
 * Integriq ReadAcrossPublicationRegimeRows.
 *
 * Repair step that reads the retired publication-regime rows of the sibling
 * app that used to hold them into integriq's own tables (change
 * publication-regime-mappings-from-decidiq).
 *
 * @category Repair
 * @package  OCA\Integriq\Repair
 *
 * @author    Conduction Development Team <info@conduction.nl>
 * @copyright 2026 Conduction B.V.
 * @license   EUPL-1.2 https://joinup.ec.europa.eu/collection/eupl/eupl-text-eupl-12
 *
 * SPDX-FileCopyrightText: 2026 Conduction B.V. <info@conduction.nl>
 * SPDX-License-Identifier: EUPL-1.2
 *
 * @link https://conduction.nl
 */

declare(strict_types=1);

namespace OCA\Integriq\Repair;

use OCA\Integriq\Service\Publication\PublicationRegimeReadAcross;
use OCP\Migration\IOutput;
use OCP\Migration\IRepairStep;
use Psr\Container\ContainerInterface;
use Throwable;

/**
 * Runs the read-across on every upgrade.
 *
 * No marker: the read-across is keyed on each source row's uuid, so a run
 * after the first writes nothing, and a sibling app installed later is still
 * read across on the next upgrade. The service is resolved lazily, so an
 * instance without OpenRegister skips the step with a warning.
 *
 * @spec openspec/changes/publication-regime-mappings-from-decidiq/specs/woo-index-mapping/spec.md#requirement-decidiqs-retired-rows-are-read-across-once-req-woom-007
 */
class ReadAcrossPublicationRegimeRows implements IRepairStep {

	/**
	 * Constructor.
	 *
	 * @param ContainerInterface $container Resolves the read-across.
	 */
	public function __construct(
		private readonly ContainerInterface $container,
	) {

	}//end __construct()

	/**
	 * The step's name.
	 *
	 * @return string
	 */
	public function getName(): string {
		return 'Read the retired publication category, body identifier and delivery package rows across';

	}//end getName()

	/**
	 * Run the read-across.
	 *
	 * @param IOutput $output The repair output.
	 *
	 * @return void
	 *
	 * @spec openspec/changes/publication-regime-mappings-from-decidiq/specs/woo-index-mapping/spec.md#requirement-decidiqs-retired-rows-are-read-across-once-req-woom-007
	 */
	public function run(IOutput $output): void {
		try {
			$result = $this->container->get(PublicationRegimeReadAcross::class)->run();
		} catch (Throwable $exception) {
			$output->warning(
				'ReadAcrossPublicationRegimeRows: nothing read across (' . $exception->getMessage() . '). '
				. 'Run occ maintenance:repair once OpenRegister is available.'
			);
			return;
		}

		$output->info(
			sprintf(
				'ReadAcrossPublicationRegimeRows: %d read, %d written, %d already present, %d refused.',
				$result['read'],
				$result['written'],
				$result['present'],
				$result['failed']
			)
		);

	}//end run()
}//end class
