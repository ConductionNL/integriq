<?php

/**
 * Tests for reading another app's connection settings.
 *
 * SPDX-License-Identifier: EUPL-1.2
 * SPDX-FileCopyrightText: 2026 Conduction B.V. <info@conduction.nl>
 *
 * @category Tests
 * @package  OCA\Integriq\Tests\Unit\Service
 *
 * @author    Conduction Development Team <info@conduction.nl>
 * @copyright 2026 Conduction B.V.
 * @license   EUPL-1.2 https://joinup.ec.europa.eu/collection/eupl/eupl-text-eupl-12
 *
 * @link https://www.integriq.nl
 */

declare(strict_types=1);

namespace OCA\Integriq\Tests\Unit\Service;

use OCA\Integriq\Service\ConnectionConfigReader;
use OCP\Exceptions\AppConfigTypeConflictException;
use OCP\IAppConfig;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\TestCase;

/**
 * Missing app ids, missing keys and type conflicts each read the way the callers expect.
 */
#[CoversClass(\OCA\Integriq\Service\ConnectionConfigReader::class)]
class ConnectionConfigReaderTest extends TestCase {

	/**
	 * An adapter without a config key is never simulated, and nothing is read.
	 *
	 * @return void
	 */
	public function testAnAdapterWithoutAConfigKeyIsNotSimulated(): void {
		$config = $this->createMock(originalClassName: IAppConfig::class);
		$config->expects($this->never())->method('getValueString');

		$this->assertFalse(condition: (new ConnectionConfigReader(appConfig: $config))->isSimulated('myapp', ['configKey' => '']));

	}//end testAnAdapterWithoutAConfigKeyIsNotSimulated()

	/**
	 * Without an app id the adapter value is empty, which the default reads as simulated.
	 *
	 * @return void
	 */
	public function testAnEmptyAppIdReadsAsAnEmptyAdapterValue(): void {
		$config = $this->createMock(originalClassName: IAppConfig::class);
		$config->expects($this->never())->method('getValueString');

		$this->assertTrue(condition: (new ConnectionConfigReader(appConfig: $config))->isSimulated('', ['configKey' => 'adapter']));

	}//end testAnEmptyAppIdReadsAsAnEmptyAdapterValue()

	/**
	 * A value stored under another type holds something, so it is not the empty simulated value.
	 *
	 * @return void
	 */
	public function testATypedAdapterValueIsNotEmpty(): void {
		$config = $this->createMock(originalClassName: IAppConfig::class);
		$config->method('getValueString')->with('myapp', 'adapter', '', true)
			->willThrowException(new AppConfigTypeConflictException('typed'));

		$reader = new ConnectionConfigReader(appConfig: $config);

		$this->assertFalse(condition: $reader->isSimulated('myapp', ['configKey' => 'adapter']));
		$this->assertTrue(condition: $reader->isSimulated('myapp', ['configKey' => 'adapter', 'simulatedValues' => ['typed']]));

	}//end testATypedAdapterValueIsNotEmpty()

	/**
	 * Without an app id, a plain or a JSON-path required entry is never filled.
	 *
	 * @return void
	 */
	public function testAnEmptyAppIdFillsNoRequiredEntry(): void {
		$config = $this->createMock(originalClassName: IAppConfig::class);
		$config->expects($this->never())->method('getValueString');

		$reader = new ConnectionConfigReader(appConfig: $config);

		$this->assertFalse(condition: $reader->allFilled('', ['apiKey']));
		$this->assertFalse(condition: $reader->allFilled('', [['configKey' => 'settings', 'jsonPath' => 'url']]));

	}//end testAnEmptyAppIdFillsNoRequiredEntry()

	/**
	 * A JSON-path entry whose key is stored under neither string nor array is not filled.
	 *
	 * @return void
	 */
	public function testAJsonEntryStoredUnderAnotherTypeIsNotFilled(): void {
		$config = $this->createMock(originalClassName: IAppConfig::class);
		$config->expects($this->once())->method('getValueString')
			->willThrowException(new AppConfigTypeConflictException('int'));
		$config->expects($this->once())->method('getValueArray')->with('myapp', 'settings', [], true)
			->willThrowException(new AppConfigTypeConflictException('int'));

		$this->assertFalse(
			condition: (new ConnectionConfigReader(appConfig: $config))->allFilled('myapp', [['configKey' => 'settings', 'jsonPath' => 'url']])
		);

	}//end testAJsonEntryStoredUnderAnotherTypeIsNotFilled()

}//end class
