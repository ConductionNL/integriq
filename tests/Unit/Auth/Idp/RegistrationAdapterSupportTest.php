<?php

/**
 * Unit tests for RegistrationAdapterSupport.
 *
 * @category Test
 * @package  OCA\Integriq\Tests\Unit\Auth\Idp
 *
 * @author    Conduction Development Team <info@conduction.nl>
 * @copyright 2026 Conduction B.V.
 * @license   EUPL-1.2
 *
 * @spec openspec/specs/digid-eherkenning-auth-adapter/spec.md
 *
 * SPDX-FileCopyrightText: 2026 Conduction B.V. <info@conduction.nl>
 * SPDX-License-Identifier: EUPL-1.2
 */

declare(strict_types=1);

namespace OCA\Integriq\Tests\Unit\Auth\Idp;

use OCA\Integriq\Auth\Idp\Adapter\RegistrationAdapterSupport;
use OCA\Integriq\Exception\IdpAssertionException;
use OCA\Integriq\Exception\IdpSecretRefusedException;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\TestCase;

/**
 * The helpers every registration-backed IdP adapter shares: provider id, the assurance spellings that
 * reach the floor, credential reads that never leak a secret refusal, and stream bodies.
 */
#[CoversClass(RegistrationAdapterSupport::class)]
class RegistrationAdapterSupportTest extends TestCase {

	/**
	 * A host over fake collaborators.
	 *
	 * @param array<string, string> $assurance The registration's assuranceMapping (spelling to alias).
	 * @param array<string, string> $trust     The trust a spelling maps to; a spelling not listed is unmapped.
	 * @param array<int, string>    $floor     The trust levels that meet the floor.
	 * @param bool                  $refuse    Whether the secret store refuses a read.
	 *
	 * @return object
	 */
	private function host(array $assurance=[], array $trust=[], array $floor=[], bool $refuse=false): object {
		$registration = new class ($assurance) {
			public string $id = 'reg-1';

			/** @var array<int, string> */
			public array $roles = [];

			public function __construct(private array $assurance)
			{
			}

			public function provider(): string
			{
				return 'digid';
			}

			public function organisation(): string
			{
				return 'org-1';
			}

			public function stringMap(string $key): array
			{
				return ($key === 'assuranceMapping') ? $this->assurance : [];
			}

			public function credential(string $role): string
			{
				$this->roles[] = $role;
				return 'ref-'.$role;
			}
		};
		$trustMapper  = new class ($trust, $floor) {
			public function __construct(private array $trust, private array $floor)
			{
			}

			public function map(string $provider, string $level, array $aliases=[]): string
			{
				if (isset($this->trust[$level]) === false) {
					throw new IdpAssertionException('unmapped '.$level);
				}

				return $this->trust[$level];
			}

			public function meetsFloor(string $trust): bool
			{
				return in_array($trust, $this->floor, true);
			}
		};
		$secrets      = new class ($refuse) {
			/** @var array<string, string> */
			public array $asked = [];

			public function __construct(private bool $refuse)
			{
			}

			public function read(string $registration, string $organisation, string $role, string $reference): string
			{
				$this->asked = compact('registration', 'organisation', 'role', 'reference');
				if ($this->refuse === true) {
					throw new IdpSecretRefusedException('vault-sealed', 'sealed');
				}

				return 'secret-for-'.$reference;
			}
		};

		return new class ($registration, $trustMapper, $secrets) {
			use RegistrationAdapterSupport;

			public function __construct(public object $registration, public object $trust, public object $secrets)
			{
			}

			public function spellings(): array
			{
				return $this->floorSpellings();
			}

			public function secretFor(string $role): string
			{
				return $this->credential($role);
			}

			public function bodyOf(mixed $body): string
			{
				return self::body($body);
			}
		};
	}//end host()

	public function testTheProviderIdIsTheRegistrationsProviderAndTheAdapterIsAlwaysConfigured(): void {
		$host = $this->host();

		$this->assertSame('digid', $host->getProviderId());
		$this->assertTrue($host->isConfigured());
	}//end testTheProviderIdIsTheRegistrationsProviderAndTheAdapterIsAlwaysConfigured()

	public function testOnlySpellingsThatMapToATrustAtOrAboveTheFloorAreListed(): void {
		$host = $this->host(
			assurance: ['LOW' => 'x', 'SUB' => 'y', 'HIGH' => 'z', 'WEIRD' => 'q'],
			trust: ['LOW' => 'low', 'SUB' => 'substantial', 'HIGH' => 'high'],
			floor: ['substantial', 'high']
		);

		$this->assertSame(['SUB', 'HIGH'], $host->spellings());
	}//end testOnlySpellingsThatMapToATrustAtOrAboveTheFloorAreListed()

	public function testASpellingThePolicyCannotMapIsSkippedNotFatal(): void {
		$host = $this->host(assurance: ['WEIRD' => 'q', 'SUB' => 'y'], trust: ['SUB' => 'substantial'], floor: ['substantial']);

		$this->assertSame(['SUB'], $host->spellings());
	}//end testASpellingThePolicyCannotMapIsSkippedNotFatal()

	public function testWithoutAMappingNoSpellingIsListed(): void {
		$this->assertSame([], $this->host(floor: ['high'])->spellings());
	}//end testWithoutAMappingNoSpellingIsListed()

	public function testACredentialIsReadForTheRegistrationItsOrganisationAndTheRoleReference(): void {
		$host = $this->host();

		$this->assertSame('secret-for-ref-signing', $host->secretFor('signing'));
		$this->assertSame(
			['registration' => 'reg-1', 'organisation' => 'org-1', 'role' => 'signing', 'reference' => 'ref-signing'],
			$host->secrets->asked
		);
	}//end testACredentialIsReadForTheRegistrationItsOrganisationAndTheRoleReference()

	public function testARefusedSecretReadSurfacesAsAnAssertionFailureThatNamesTheRoleOnly(): void {
		$host = $this->host(refuse: true);

		try {
			$host->secretFor('encryption');
			$this->fail('A refused read must not return a credential.');
		} catch (IdpAssertionException $e) {
			$this->assertSame('The encryption credential of the registration could not be read.', $e->getMessage());
			$this->assertInstanceOf(IdpSecretRefusedException::class, $e->getPrevious());
			$this->assertStringNotContainsString('sealed', $e->getMessage());
		}
	}//end testARefusedSecretReadSurfacesAsAnAssertionFailureThatNamesTheRoleOnly()

	public function testABodyIsReadFromAStreamOrCastFromAString(): void {
		$host   = $this->host();
		$stream = fopen('php://memory', 'r+');
		fwrite($stream, '<xml/>');
		rewind($stream);

		$this->assertSame('<xml/>', $host->bodyOf($stream));
		$this->assertSame('plain', $host->bodyOf('plain'));
		$this->assertSame('', $host->bodyOf(null));
	}//end testABodyIsReadFromAStreamOrCastFromAString()
}//end class
