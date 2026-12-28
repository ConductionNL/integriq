<?php

/**
 * Unit tests for SamlSchemaLoader: the SAML toolkit validates against its
 * bundled schemas under Nextcloud's null entity loader, and nothing else loads.
 *
 * @category Test
 * @package  OCA\Integriq\Tests\Unit\Auth\Idp\Adapter
 *
 * @author    Conduction Development Team <info@conduction.nl>
 * @copyright 2026 Conduction B.V.
 * @license   EUPL-1.2
 *
 * @spec openspec/changes/archive/2026-11-30-portal-idp-broker-config/specs/idp-broker-configuration/spec.md#requirement-an-identity-provider-adapter-is-one-of-two-vendor-neutral-kinds-req-idpc-001
 *
 * SPDX-FileCopyrightText: 2026 Conduction B.V. <info@conduction.nl>
 * SPDX-License-Identifier: EUPL-1.2
 */

declare(strict_types=1);

namespace OCA\Integriq\Tests\Unit\Auth\Idp\Adapter;

use DOMDocument;
use OCA\Integriq\Auth\Idp\Adapter\SamlSchemaLoader;
use OCA\Integriq\Tests\Fixtures\Idp\SamlStubIdentityProvider;
use OneLogin\Saml2\Utils;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\TestCase;

/**
 * Under a loader that answers null for everything, as Nextcloud installs one,
 * a Response only validates while the bundled schemas are admitted.
 */
#[CoversClass(\OCA\Integriq\Auth\Idp\Adapter\SamlSchemaLoader::class)]
class SamlSchemaLoaderTest extends TestCase {

	/**
	 * The loader that was installed before the test.
	 *
	 * @var callable|null
	 */
	private $before = null;

	/**
	 * The toolkit's schema directory.
	 *
	 * @var string
	 */
	private string $schemas = '';

	/**
	 * Install Nextcloud's null loader for the length of the test.
	 *
	 * @return void
	 */
	protected function setUp(): void {
		parent::setUp();
		$this->before = libxml_get_external_entity_loader();
		$this->schemas = dirname((string)(new \ReflectionClass(objectOrClass: Utils::class))->getFileName()).'/schemas';
		libxml_set_external_entity_loader(static fn (): ?string => null);
	}//end setUp()

	/**
	 * Put back whatever loader was there.
	 *
	 * @return void
	 */
	protected function tearDown(): void {
		libxml_set_external_entity_loader($this->before);
		parent::tearDown();
	}//end tearDown()

	/**
	 * A real Response, decoded.
	 *
	 * @return string The Response XML.
	 */
	private function responseXml(): string {
		$idp = new SamlStubIdentityProvider(
			spEntityId: 'https://integriq.example.nl/sp',
			acsUrl: 'https://integriq.example.nl/apps/integriq/api/idp/digid/callback'
		);

		return (string)base64_decode(
			$idp->response(inResponseTo: '_req1', attributes: ['urn:nl-eid-gdi:1.0:id:BSN' => '999993653'])
		);
	}//end responseXml()

	/**
	 * Under the null loader the toolkit refuses a valid Response; with the
	 * bundled schemas admitted it accepts it; afterwards the null loader is back.
	 *
	 * @return void
	 */
	public function testAResponseValidatesOnlyWhileTheBundledSchemasAreAdmitted(): void {
		$xml = $this->responseXml();

		// The libxml warning "Invalid Schema" when the schema cannot load is the point.
		$warnings = [];
		set_error_handler(
			static function (int $severity, string $message) use (&$warnings): bool {
				$warnings[] = $message;
				return true;
			}
		);
		try {
			$refused = Utils::validateXML($xml, 'saml-schema-protocol-2.0.xsd');
		} finally {
			restore_error_handler();
		}

		$this->assertIsString(
			actual: $refused,
			message: 'Under the null loader the schema should not load; the test no longer reproduces Nextcloud.'
		);
		$this->assertNotSame(expected: [], actual: $warnings);

		$nullLoader = libxml_get_external_entity_loader();
		$restore = (new SamlSchemaLoader())->allowBundledSchemas(schemaDirectory: $this->schemas);
		$validated = Utils::validateXML($xml, 'saml-schema-protocol-2.0.xsd');
		$restore();

		$this->assertInstanceOf(expected: DOMDocument::class, actual: $validated);
		$this->assertSame(expected: $nullLoader, actual: libxml_get_external_entity_loader());
	}//end testAResponseValidatesOnlyWhileTheBundledSchemasAreAdmitted()

	/**
	 * Only files inside the schema directory resolve: a relative import against
	 * its referring schema, a file:// address inside, and nothing outside, no
	 * URL and no escape through `..`.
	 *
	 * @return void
	 */
	public function testOnlyFilesInsideTheSchemaDirectoryResolve(): void {
		$root = (string)realpath($this->schemas);
		$inside = $root.'/saml-schema-assertion-2.0.xsd';

		$this->assertSame(
			expected: $inside,
			actual: SamlSchemaLoader::resolve(root: $root, systemId: 'saml-schema-assertion-2.0.xsd', context: ['directory' => $root])
		);
		$this->assertSame(expected: $inside, actual: SamlSchemaLoader::resolve(root: $root, systemId: $inside));
		$this->assertSame(expected: $inside, actual: SamlSchemaLoader::resolve(root: $root, systemId: 'file://'.$inside));

		$refused = [
			'/etc/passwd',
			'file:///etc/passwd',
			'http://www.w3.org/2001/XMLSchema.dtd',
			'../../../../../../../../etc/passwd',
			'no-such-schema.xsd',
			'',
		];
		foreach ($refused as $systemId) {
			$this->assertNull(
				actual: SamlSchemaLoader::resolve(root: $root, systemId: $systemId, context: ['directory' => $root]),
				message: $systemId
			);
		}

		$this->assertNull(actual: SamlSchemaLoader::resolve(root: false, systemId: $inside));
	}//end testOnlyFilesInsideTheSchemaDirectoryResolve()
}//end class
