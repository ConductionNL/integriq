<?php

/**
 * Unit tests for FetchedFile: the state of one file fetch, read from the prepared request.
 *
 * @category Test
 * @package  OCA\Integriq\Tests\Unit\Service\Synchronization
 *
 * @author    Conduction Development Team <info@conduction.nl>
 * @copyright 2026 Conduction B.V.
 * @license   EUPL-1.2 https://joinup.ec.europa.eu/collection/eupl/eupl-text-eupl-12
 *
 * SPDX-FileCopyrightText: 2026 Conduction B.V. <info@conduction.nl>
 * SPDX-License-Identifier: EUPL-1.2
 */

declare(strict_types=1);

namespace OCA\Integriq\Tests\Unit\Service\Synchronization;

use OCA\Integriq\Service\Synchronization\FetchedFile;
use OCA\OpenRegister\Db\ObjectEntity;
use PHPUnit\Framework\TestCase;

/**
 * The constructor copies the prepared request's parts.
 */
class FetchedFileTest extends TestCase {

	public function testThePreparedRequestIsUnpacked(): void {
		$log = new ObjectEntity();
		$prepared = ['originalEndpoint' => 'https://example.org/f.pdf', 'config' => ['headers' => ['a' => 'b']], 'useSink' => true];
		$file = new FetchedFile(prepared: $prepared, callLog: $log);
		$this->assertSame('https://example.org/f.pdf', $file->originalEndpoint);
		$this->assertSame(['headers' => ['a' => 'b']], $file->config);
		$this->assertTrue($file->useSink);
		$this->assertSame($prepared, $file->prepared);
		$this->assertSame($log, $file->callLog);

	}//end testThePreparedRequestIsUnpacked()

	public function testTheOutcomeStartsEmpty(): void {
		$file = new FetchedFile(prepared: ['originalEndpoint' => '', 'config' => [], 'useSink' => false], callLog: new ObjectEntity());
		$this->assertFalse($file->useSink);
		$this->assertNull($file->response);
		$this->assertNull($file->body);
		$this->assertSame('', $file->objectId);
		$this->assertSame([], $file->tags);
		$this->assertNull($file->filename);
		$this->assertNull($file->registerId);

	}//end testTheOutcomeStartsEmpty()
}//end class
