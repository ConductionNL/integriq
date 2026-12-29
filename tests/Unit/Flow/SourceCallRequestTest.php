<?php

/**
 * Unit tests for the source-call request configuration builder.
 *
 * @category Test
 * @package  OCA\Integriq\Tests\Unit\Flow
 *
 * @author    Conduction Development Team <info@conduction.nl>
 * @copyright 2026 Conduction B.V.
 * @license   EUPL-1.2
 *
 * SPDX-FileCopyrightText: 2026 Conduction B.V. <info@conduction.nl>
 * SPDX-License-Identifier: EUPL-1.2
 */

declare(strict_types=1);

namespace OCA\Integriq\Tests\Unit\Flow;

use OCA\Integriq\Flow\SourceCallRequest;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\TestCase;

#[CoversClass(\OCA\Integriq\Flow\SourceCallRequest::class)]
class SourceCallRequestTest extends TestCase
{
    /**
     * Query and headers are rendered against the item and a string body travels as `body`.
     *
     * @return void
     */
    public function testBuildRendersQueryHeadersAndStringBody(): void
    {
        $result = SourceCallRequest::build(
            config: [
                'query'   => ['id' => '{{ number }}'],
                'headers' => ['X-Case' => 'case-{{ number }}'],
                'body'    => 'hello {{ name }}',
            ],
            json: ['number' => 7, 'name' => 'Ada'],
        );

        $this->assertSame(
            [
                'query'   => ['id' => 7],
                'headers' => ['X-Case' => 'case-7'],
                'body'    => 'hello Ada',
            ],
            $result
        );
    }//end testBuildRendersQueryHeadersAndStringBody()

    /**
     * Empty query, headers and body produce no request options at all.
     *
     * @return void
     */
    public function testBuildOmitsEmptyParts(): void
    {
        $this->assertSame(
            [],
            SourceCallRequest::build(config: ['query' => [], 'headers' => [], 'body' => ''], json: ['a' => 1])
        );
    }//end testBuildOmitsEmptyParts()
}//end class
