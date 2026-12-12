<?php

/**
 * Unit tests for SamlVerifiedAssertion::normalised() over a toolkit Response
 * double: the edge cases the signed fixtures do not reach.
 *
 * @category Test
 * @package  OCA\Integriq\Tests\Unit\Auth\Idp\Adapter
 *
 * @author    Conduction Development Team <info@conduction.nl>
 * @copyright 2026 Conduction B.V.
 * @license   EUPL-1.2
 *
 * SPDX-FileCopyrightText: 2026 Conduction B.V. <info@conduction.nl>
 * SPDX-License-Identifier: EUPL-1.2
 */

declare(strict_types=1);

namespace OCA\Integriq\Tests\Unit\Auth\Idp\Adapter;

use DOMDocument;
use OCA\Integriq\Auth\Idp\Adapter\SamlVerifiedAssertion;
use OCA\Integriq\Auth\Idp\IdpRegistration;
use OCA\Integriq\Exception\IdpAssertionException;
use OneLogin\Saml2\Response;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\Attributes\UsesClass;
use PHPUnit\Framework\TestCase;

/**
 * The normalised assertion from a verified Response.
 */
#[CoversClass(SamlVerifiedAssertion::class)]
#[UsesClass(IdpRegistration::class)]
final class SamlVerifiedAssertionTest extends TestCase {

	/**
	 * A Response double over this XML.
	 *
	 * @param string              $xml         The Response document.
	 * @param string              $assertionId The verified assertion's id.
	 * @param array<string,mixed> $attributes  The attributes.
	 * @param list<string>        $audiences   The audiences.
	 *
	 * @return Response
	 */
	private function response(string $xml, string $assertionId, array $attributes = [], array $audiences = []): Response {
		$document = new DOMDocument();
		$document->loadXML($xml);
		$response = $this->createMock(Response::class);
		$response->method('getAssertionId')->willReturn($assertionId);
		$response->method('getXMLDocument')->willReturn($document);
		$response->method('getAttributes')->willReturn($attributes);
		$response->method('getAudiences')->willReturn($audiences);
		$response->document = $document;

		return $response;
	}//end response()

	/**
	 * The assertion under test.
	 *
	 * @param array<string,string> $mapping The subject mapping.
	 *
	 * @return SamlVerifiedAssertion
	 */
	private static function assertion(array $mapping): SamlVerifiedAssertion {
		return new SamlVerifiedAssertion(
			registration: new IdpRegistration(id: 'idp-1', data: ['subjectMapping' => $mapping, 'organisation' => 'org-1']),
			entityId: 'https://sp.example.invalid'
		);
	}//end assertion()

	/**
	 * A bare assertion: no Conditions, no AuthnStatement; a scalar attribute
	 * value and a nested-list value; an audience that is not ours.
	 *
	 * @return void
	 */
	public function testABareAssertionIsNormalisedFromWhatItCarries(): void {
		$xml = '<samlp:Response xmlns:samlp="urn:oasis:names:tc:SAML:2.0:protocol" xmlns:saml="urn:oasis:names:tc:SAML:2.0:assertion" InResponseTo=" req-1 ">'
			. '<saml:Assertion ID="a-1"><saml:Subject/></saml:Assertion></samlp:Response>';
		$response = $this->response(
			xml: $xml,
			assertionId: 'a-1',
			attributes: ['bsnAttr' => [['nested']], 'kvkAttr' => ' 12345678 ', 'branchAttr' => '000012345678'],
			audiences: [' https://other.example.invalid ']
		);

		$normalised = self::assertion(mapping: ['bsn' => 'bsnAttr', 'kvk' => 'kvkAttr', 'branch' => 'branchAttr'])->normalised(response: $response);

		$this->assertSame('a-1', $normalised['id']);
		$this->assertSame('req-1', $normalised['inResponseTo']);
		$this->assertSame('https://other.example.invalid', $normalised['audience']);
		$this->assertSame('', $normalised['notBefore']);
		$this->assertSame('', $normalised['notOnOrAfter']);
		$this->assertSame('12345678', $normalised['subject'], 'the non-scalar bsn value is skipped');
		$this->assertSame('kvk', $normalised['subType']);
		$this->assertSame('', $normalised['assuranceLevel']);
		$this->assertSame('org-1', $normalised['organisation']);
		$this->assertSame('000012345678', $normalised['branch']);
	}//end testABareAssertionIsNormalisedFromWhatItCarries()

	/**
	 * Our own entity id is chosen when the assertion names it among others.
	 *
	 * @return void
	 */
	public function testOurEntityIdIsTheAudienceWhenNamed(): void {
		$xml = '<samlp:Response xmlns:samlp="urn:oasis:names:tc:SAML:2.0:protocol" xmlns:saml="urn:oasis:names:tc:SAML:2.0:assertion">'
			. '<saml:Assertion ID="a-1"/></samlp:Response>';
		$response = $this->response(xml: $xml, assertionId: 'a-1', audiences: ['https://other.example.invalid', 'https://sp.example.invalid']);

		$this->assertSame('https://sp.example.invalid', self::assertion(mapping: [])->normalised(response: $response)['audience']);
	}//end testOurEntityIdIsTheAudienceWhenNamed()

	/**
	 * Two assertions carrying the verified id are refused.
	 *
	 * @return void
	 */
	public function testADuplicatedAssertionIdIsRefused(): void {
		$xml = '<samlp:Response xmlns:samlp="urn:oasis:names:tc:SAML:2.0:protocol" xmlns:saml="urn:oasis:names:tc:SAML:2.0:assertion">'
			. '<saml:Assertion ID="a-1"/><saml:Assertion ID="a-1"/></samlp:Response>';

		$this->expectException(IdpAssertionException::class);
		$this->expectExceptionMessage('cannot be found once');
		self::assertion(mapping: [])->normalised(response: $this->response(xml: $xml, assertionId: 'a-1'));
	}//end testADuplicatedAssertionIdIsRefused()
}//end class
