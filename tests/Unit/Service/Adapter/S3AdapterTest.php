<?php

/**
 * Unit tests for S3Adapter.
 *
 * @category Test
 * @package  OCA\Integriq\Tests\Unit\Service\Adapter
 *
 * @author    Conduction Development Team <info@conduction.nl>
 * @copyright 2026 Conduction B.V.
 * @license   EUPL-1.2
 *
 * @spec openspec/changes/archive/2026-09-29-connector-category-adapter-scaffolding/tasks.md#task-5
 *
 * SPDX-FileCopyrightText: 2026 Conduction B.V. <info@conduction.nl>
 * SPDX-License-Identifier: EUPL-1.2
 */

declare(strict_types=1);

namespace OCA\Integriq\Tests\Unit\Service\Adapter;

use OCA\Integriq\Service\Adapter\DataInfra\S3Adapter;
use OCA\OpenRegister\Service\Credential\CredentialAccessDeniedException;
use OCA\OpenRegister\Service\Credential\CredentialBrokerService;
use OCP\AppFramework\Db\DoesNotExistException;
use OCP\IAppConfig;
use OCP\IL10N;
use PHPUnit\Framework\TestCase;
use Psr\Log\LoggerInterface;

/**
 * Tests for the S3-compatible reference adapter (REQ-DIC-001).
 *
 * @spec openspec/changes/archive/2026-09-29-connector-category-adapter-scaffolding/tasks.md#task-5
 */
class S3AdapterTest extends TestCase {

	/**
	 * The golden write outcomes, taken before the shared write was reshaped.
	 *
	 * @var string
	 */
	private const GOLDEN_WRITES = '[["create",null,"RuntimeException","S3 write of \\"dir\\/k.txt\\" to bucket \\"b 1\\" did not complete."],["update",null,"RuntimeException","S3 write of \\"dir\\/k.txt\\" to bucket \\"b 1\\" did not complete."],["create",199,"RuntimeException","S3 write of \\"dir\\/k.txt\\" to bucket \\"b 1\\" was rejected upstream (status 199)."],["update",199,"RuntimeException","S3 write of \\"dir\\/k.txt\\" to bucket \\"b 1\\" was rejected upstream (status 199)."],["create",200,"returned",{"bucket":"b 1","key":"dir\\/k.txt","status":200}],["update",200,"returned",{"bucket":"b 1","key":"dir\\/k.txt","status":200}],["create",204,"returned",{"bucket":"b 1","key":"dir\\/k.txt","status":204}],["update",204,"returned",{"bucket":"b 1","key":"dir\\/k.txt","status":204}],["create",299,"returned",{"bucket":"b 1","key":"dir\\/k.txt","status":299}],["update",299,"returned",{"bucket":"b 1","key":"dir\\/k.txt","status":299}],["create",300,"RuntimeException","S3 write of \\"dir\\/k.txt\\" to bucket \\"b 1\\" was rejected upstream (status 300)."],["update",300,"RuntimeException","S3 write of \\"dir\\/k.txt\\" to bucket \\"b 1\\" was rejected upstream (status 300)."],["create",403,"RuntimeException","S3 write of \\"dir\\/k.txt\\" to bucket \\"b 1\\" was rejected upstream (status 403)."],["update",403,"RuntimeException","S3 write of \\"dir\\/k.txt\\" to bucket \\"b 1\\" was rejected upstream (status 403)."]]';

	/**
	 * @var CredentialBrokerService|\PHPUnit\Framework\MockObject\MockObject
	 */
	private $credentialBroker;

	/**
	 * @var S3Adapter
	 */
	private S3Adapter $adapter;

	/**
	 * Set up test fixtures.
	 *
	 * @return void
	 */
	protected function setUp(): void {
		parent::setUp();

		$this->credentialBroker = $this->createMock(CredentialBrokerService::class);

		$appConfig = $this->createMock(IAppConfig::class);
		$appConfig->method('getValueString')->willReturn('cred-uuid-s3');

		$l10n = $this->createMock(IL10N::class);
		$l10n->method('t')->willReturnArgument(0);

		$this->adapter = new S3Adapter(
			credentialBroker: $this->credentialBroker,
			appConfig: $appConfig,
			logger: $this->createMock(LoggerInterface::class),
			l10n: $l10n
		);
	}//end setUp()

	/**
	 * Declares the read/write/list capability vocabulary.
	 *
	 * @return void
	 */
	public function testCapabilities(): void {
		$this->assertSame(['object-read', 'object-write', 'object-list'], $this->adapter->getCapabilities());
	}//end testCapabilities()

	/**
	 * The label tells an administrator that native AWS S3 is not reachable.
	 *
	 * The broker injects one templated header and cannot sign AWS Signature
	 * Version 4, so every request to AWS S3 is refused. The label said only
	 * "S3-compatible object storage", which reads as AWS S3 included
	 * (integriq#2214).
	 *
	 * @return void
	 */
	public function testTheLabelSaysAwsS3IsNotSupported(): void {
		$label = $this->adapter->getLabel();

		$this->assertStringContainsString('not AWS S3', $label);
		$this->assertStringContainsString('API key', $label);
	}//end testTheLabelSaysAwsS3IsNotSupported()

	/**
	 * `listObjects()` parses a real `ListObjectsV2` XML response shape.
	 *
	 * @return void
	 */
	public function testListObjectsParsesListObjectsV2Xml(): void {
		$xml = <<<XML
<?xml version="1.0" encoding="UTF-8"?>
<ListBucketResult xmlns="http://s3.amazonaws.com/doc/2006-03-01/">
    <Name>my-bucket</Name>
    <Contents>
        <Key>folder/report.pdf</Key>
        <LastModified>2026-01-01T00:00:00.000Z</LastModified>
        <ETag>&quot;d41d8cd98f00b204e9800998ecf8427e&quot;</ETag>
        <Size>12345</Size>
    </Contents>
</ListBucketResult>
XML;

		$this->credentialBroker->expects($this->once())
			->method('request')
			->with(
				'cred-uuid-s3',
				'openconnector',
				'GET',
				$this->stringContains('/my-bucket?list-type=2'),
				[],
				null,
				null
			)
			->willReturn(['status' => 200, 'headers' => [], 'body' => $xml]);

		$objects = $this->adapter->listObjects('my-bucket');

		$this->assertCount(1, $objects);
		$this->assertSame('folder/report.pdf', $objects[0]['key']);
		$this->assertSame(12345, $objects[0]['size']);
		$this->assertSame('d41d8cd98f00b204e9800998ecf8427e', $objects[0]['etag']);
	}//end testListObjectsParsesListObjectsV2Xml()

	/**
	 * A prefix filter is appended to the list path.
	 *
	 * @return void
	 */
	public function testListObjectsAppliesPrefixFilter(): void {
		$this->credentialBroker->expects($this->once())
			->method('request')
			->with(
				'cred-uuid-s3',
				'openconnector',
				'GET',
				$this->stringContains('prefix=reports%2F'),
				[],
				null,
				null
			)
			->willReturn(['status' => 200, 'headers' => [], 'body' => '<ListBucketResult></ListBucketResult>']);

		$this->adapter->listObjects('my-bucket', 'reports/');
	}//end testListObjectsAppliesPrefixFilter()

	/**
	 * `readObject()` returns the raw response body on a 2xx status.
	 *
	 * @return void
	 */
	public function testReadObjectReturnsRawBody(): void {
		$this->credentialBroker->method('request')
			->willReturn(['status' => 200, 'headers' => [], 'body' => 'binary-content']);

		$this->assertSame('binary-content', $this->adapter->readObject('my-bucket', 'folder/report.pdf'));
	}//end testReadObjectReturnsRawBody()

	/**
	 * `readObject()` returns null (not an exception) on a 404.
	 *
	 * @return void
	 */
	public function testReadObjectReturnsNullOnNotFound(): void {
		$this->credentialBroker->method('request')
			->willReturn(['status' => 404, 'headers' => [], 'body' => '']);

		$this->assertNull($this->adapter->readObject('my-bucket', 'missing.txt'));
	}//end testReadObjectReturnsNullOnNotFound()

	/**
	 * `writeObject()` issues a PUT with the raw body and returns the upstream status.
	 *
	 * @return void
	 */
	public function testWriteObjectIssuesPut(): void {
		$this->credentialBroker->expects($this->once())
			->method('request')
			->with(
				'cred-uuid-s3',
				'openconnector',
				'PUT',
				'/my-bucket/report.pdf',
				[],
				'file-bytes',
				null
			)
			->willReturn(['status' => 200, 'headers' => [], 'body' => '']);

		$result = $this->adapter->writeObject('my-bucket', 'report.pdf', 'file-bytes');

		$this->assertSame(200, $result['status']);
	}//end testWriteObjectIssuesPut()

	/**
	 * Object keys containing `/` keep the slash literal (path separator),
	 * rather than percent-encoding it to `%2F`.
	 *
	 * @return void
	 */
	public function testObjectKeyWithSlashPreservesPathSeparators(): void {
		$this->credentialBroker->expects($this->once())
			->method('request')
			->with(
				'cred-uuid-s3',
				'openconnector',
				'GET',
				'/my-bucket/folder/sub%20folder/report.pdf',
				[],
				null,
				null
			)
			->willReturn(['status' => 200, 'headers' => [], 'body' => 'x']);

		$this->adapter->readObject('my-bucket', 'folder/sub folder/report.pdf');
	}//end testObjectKeyWithSlashPreservesPathSeparators()

	/**
	 * `get()` (the generic IntegrationProvider entry point) expects a
	 * "bucket/key" shaped entityId and throws `DoesNotExistException` for
	 * a malformed shape.
	 *
	 * @return void
	 */
	public function testGetThrowsOnMalformedEntityId(): void {
		$this->expectException(DoesNotExistException::class);

		$this->adapter->get('register', 'schema', 'object-id', 'no-slash-here');
	}//end testGetThrowsOnMalformedEntityId()

	/**
	 * `get()` splits "bucket/key" and delegates to `readObject()`.
	 *
	 * @return void
	 */
	public function testGetSplitsBucketAndKey(): void {
		$this->credentialBroker->method('request')
			->willReturn(['status' => 200, 'headers' => [], 'body' => 'content-here']);

		$result = $this->adapter->get('register', 'schema', 'object-id', 'my-bucket/folder/file.txt');

		$this->assertSame('my-bucket', $result['bucket']);
		$this->assertSame('folder/file.txt', $result['key']);
		$this->assertSame('content-here', $result['content']);
	}//end testGetSplitsBucketAndKey()

	/**
	 * `list()` requires `$filters['bucket']`; missing it returns an empty array.
	 *
	 * @return void
	 */
	public function testListRequiresBucketFilter(): void {
		$this->credentialBroker->expects($this->never())->method('request');

		$this->assertSame([], $this->adapter->list('register', 'schema', 'object-id', []));
	}//end testListRequiresBucketFilter()

	// ---------------------------------------------------------------------
	// The write seam (integriq#1191).
	//
	// `object-write` has been advertised by getCapabilities() and implemented
	// by writeObject() since this adapter was scaffolded, but create()/update()
	// were never overridden — so every write arriving through the
	// IntegrationProvider interface hit AbstractIntegrationProvider's default
	// and threw NotImplementedException. These tests pin the seam that makes
	// the advertised capability reachable, and the two failure shapes that must
	// never be reported as a successful write.
	// ---------------------------------------------------------------------

	/**
	 * `create()` PUTs the content to `/{bucket}/{key}` and reports the upstream
	 * status. The METHOD is asserted because a GET here would silently read
	 * instead of write, and the path is asserted because writing to the wrong
	 * key is indistinguishable from success at the status level.
	 *
	 * @return void
	 */
	public function testCreatePutsTheContentToTheBucketKeyPath(): void {
		$this->credentialBroker->expects($this->once())
			->method('request')
			->with(
				credentialId: 'cred-uuid-s3',
				appId: 'openconnector',
				method: 'PUT',
				path: '/my-bucket/folder/file.txt',
				headers: [],
				body: 'the-content'
			)
			->willReturn(['status' => 200, 'headers' => [], 'body' => '']);

		$result = $this->adapter->create(
			'register',
			'schema',
			'object-id',
			['bucket' => 'my-bucket', 'key' => 'folder/file.txt', 'content' => 'the-content']
		);

		$this->assertSame('my-bucket', $result['bucket']);
		$this->assertSame('folder/file.txt', $result['key']);
		$this->assertSame(200, $result['status']);
	}//end testCreatePutsTheContentToTheBucketKeyPath()

	/**
	 * A payload without a bucket or key is refused before anything is sent —
	 * a PUT to a path assembled from empty segments would target the bucket
	 * root.
	 *
	 * @return void
	 */
	public function testCreateWithoutBucketOrKeyNeverReachesTheBroker(): void {
		$this->credentialBroker->expects($this->never())->method('request');

		$this->expectException(DoesNotExistException::class);

		$this->adapter->create('register', 'schema', 'object-id', ['content' => 'orphan']);
	}//end testCreateWithoutBucketOrKeyNeverReachesTheBroker()

	/**
	 * `update()` takes the same `"bucket/key"` address `get()` accepts, so an
	 * object that was read can be written back without re-deriving it. S3 has
	 * no distinct update verb — a PUT to an existing key replaces it.
	 *
	 * @return void
	 */
	public function testUpdateAddressesTheObjectTheSameWayGetDoes(): void {
		$this->credentialBroker->expects($this->once())
			->method('request')
			->with(
				credentialId: 'cred-uuid-s3',
				appId: 'openconnector',
				method: 'PUT',
				path: '/my-bucket/folder/file.txt',
				headers: [],
				body: 'replacement'
			)
			->willReturn(['status' => 204, 'headers' => [], 'body' => '']);

		$result = $this->adapter->update(
			'register',
			'schema',
			'object-id',
			'my-bucket/folder/file.txt',
			['content' => 'replacement']
		);

		$this->assertSame('my-bucket', $result['bucket']);
		$this->assertSame('folder/file.txt', $result['key']);
		$this->assertSame(204, $result['status']);
	}//end testUpdateAddressesTheObjectTheSameWayGetDoes()

	/**
	 * A malformed entityId is refused before anything is sent, matching
	 * `get()`'s contract rather than writing to a guessed address.
	 *
	 * @return void
	 */
	public function testUpdateRejectsAMalformedEntityIdWithoutWriting(): void {
		$this->credentialBroker->expects($this->never())->method('request');

		$this->expectException(DoesNotExistException::class);

		$this->adapter->update('register', 'schema', 'object-id', 'no-slash-here', ['content' => 'x']);
	}//end testUpdateRejectsAMalformedEntityIdWithoutWriting()

	/**
	 * FAILURE SHAPE 1 — the brokered request never completed. The broker
	 * enforces four guards (owner, allowed-app, allow-rules, host-lock) and
	 * raises on denial; `brokeredRequest()` catches that and returns null, so
	 * `writeObject()` returns null and no status ever exists. Returning an
	 * array here would report a write that never left the process.
	 *
	 * @return void
	 */
	public function testAnIncompleteBrokeredRequestIsNotReportedAsAWrite(): void {
		$this->credentialBroker->method('request')->willThrowException(
			new CredentialAccessDeniedException('host-lock denied')
		);

		$this->expectException(\RuntimeException::class);
		$this->expectExceptionMessage('did not complete');

		$this->adapter->create(
			'register',
			'schema',
			'object-id',
			['bucket' => 'my-bucket', 'key' => 'k', 'content' => 'c']
		);
	}//end testAnIncompleteBrokeredRequestIsNotReportedAsAWrite()

	/**
	 * FAILURE SHAPE 2 — the bucket answered, and refused. A 403 is a completed
	 * HTTP exchange, so the null check above does not catch it; without the
	 * status check a permission denial would be returned as `status: 403` in a
	 * success-shaped array and read as a stored object.
	 *
	 * @return void
	 */
	public function testAnUpstreamRejectionIsNotReportedAsAWrite(): void {
		$this->credentialBroker->method('request')
			->willReturn(['status' => 403, 'headers' => [], 'body' => 'AccessDenied']);

		$this->expectException(\RuntimeException::class);
		$this->expectExceptionMessage('rejected upstream (status 403)');

		$this->adapter->update(
			'register',
			'schema',
			'object-id',
			'my-bucket/k',
			['content' => 'c']
		);
	}//end testAnUpstreamRejectionIsNotReportedAsAWrite()

	/**
	 * An absent `content` key writes an empty object rather than failing — an
	 * empty object is a legitimate S3 write (it is how a "directory marker" is
	 * created), and the caller asked for a write.
	 *
	 * @return void
	 */
	public function testAbsentContentWritesAnEmptyObject(): void {
		$this->credentialBroker->expects($this->once())
			->method('request')
			->with(
				credentialId: 'cred-uuid-s3',
				appId: 'openconnector',
				method: 'PUT',
				path: '/my-bucket/marker/',
				headers: [],
				body: ''
			)
			->willReturn(['status' => 200, 'headers' => [], 'body' => '']);

		$result = $this->adapter->create(
			'register',
			'schema',
			'object-id',
			['bucket' => 'my-bucket', 'key' => 'marker/']
		);

		$this->assertSame(200, $result['status']);
	}//end testAbsentContentWritesAnEmptyObject()

	/**
	 * GOLDEN: what create() and update() return or throw at each upstream
	 * status around the 2xx boundary and for an incomplete request, with the
	 * exact messages. Pinned before the shared write was reshaped.
	 *
	 * @return void
	 */
	public function testGoldenWriteOutcomesAtEveryBoundary(): void {
		$outcomes = [];
		foreach ([null, 199, 200, 204, 299, 300, 403] as $status) {
			foreach (['create', 'update'] as $method) {
				$broker = $this->createMock(CredentialBrokerService::class);
				if ($status === null) {
					$broker->method('request')->willThrowException(new CredentialAccessDeniedException('host-lock denied'));
				} else {
					$broker->method('request')->willReturn(['status' => $status, 'headers' => [], 'body' => '']);
				}

				$appConfig = $this->createMock(IAppConfig::class);
				$appConfig->method('getValueString')->willReturn('cred-uuid-s3');
				$l10n = $this->createMock(IL10N::class);
				$l10n->method('t')->willReturnArgument(0);
				$adapter = new S3Adapter(credentialBroker: $broker, appConfig: $appConfig, logger: $this->createMock(LoggerInterface::class), l10n: $l10n);

				try {
					if ($method === 'create') {
						$result = $adapter->create('register', 'schema', 'object-id', ['bucket' => 'b 1', 'key' => 'dir/k.txt', 'content' => 'c']);
					} else {
						$result = $adapter->update('register', 'schema', 'object-id', 'b 1/dir/k.txt', ['content' => 'c']);
					}

					$outcomes[] = [$method, $status, 'returned', $result];
				} catch (\Throwable $exception) {
					$outcomes[] = [$method, $status, get_class($exception), $exception->getMessage()];
				}
			}//end foreach
		}//end foreach

		$this->assertSame(self::GOLDEN_WRITES, json_encode($outcomes));
	}//end testGoldenWriteOutcomesAtEveryBoundary()


	/**
	 * The adapter shows the database icon and needs no other app.
	 *
	 * @return void
	 */
	public function testIconAndRequiredApp(): void {
		$this->assertSame('Database', $this->adapter->getIcon());
		$this->assertNull($this->adapter->getRequiredApp());
	}//end testIconAndRequiredApp()

	/**
	 * A listing the upstream refuses is an empty listing, not an error.
	 *
	 * @return void
	 */
	public function testListObjectsOnAnUpstreamRefusalIsEmpty(): void {
		$this->credentialBroker->expects($this->once())->method('request')
			->willReturn(['status' => 403, 'headers' => [], 'body' => '<Error><Code>AccessDenied</Code></Error>']);

		$this->assertSame([], $this->adapter->listObjects('my-bucket'));
	}//end testListObjectsOnAnUpstreamRefusalIsEmpty()

	/**
	 * A listing body that is not XML is an empty listing.
	 *
	 * @return void
	 */
	public function testListObjectsWithAnUnparsableBodyIsEmpty(): void {
		$this->credentialBroker->method('request')->willReturn(['status' => 200, 'headers' => [], 'body' => 'not <xml']);

		$this->assertSame([], $this->adapter->listObjects('my-bucket'));
	}//end testListObjectsWithAnUnparsableBodyIsEmpty()

	/**
	 * `list()` with a bucket filter lists that bucket under the given prefix.
	 *
	 * @return void
	 */
	public function testListWithABucketFilterListsThatBucketAndPrefix(): void {
		$xml = '<?xml version="1.0"?><ListBucketResult><Contents><Key>in/a.txt</Key><Size>3</Size></Contents></ListBucketResult>';
		$this->credentialBroker->expects($this->once())->method('request')
			->with('cred-uuid-s3', 'openconnector', 'GET', $this->logicalAnd(
				$this->stringContains('/my%20bucket?list-type=2'),
				$this->stringContains('&prefix=in%2F')
			))
			->willReturn(['status' => 200, 'headers' => [], 'body' => $xml]);

		$objects = $this->adapter->list('register', 'schema', 'object-id', ['bucket' => 'my bucket', 'prefix' => 'in/']);

		$this->assertCount(1, $objects);
		$this->assertSame('in/a.txt', $objects[0]['key']);
	}//end testListWithABucketFilterListsThatBucketAndPrefix()

	/**
	 * `get()` of an object the bucket does not hold throws, naming key and bucket.
	 *
	 * @return void
	 */
	public function testGetOfAMissingObjectThrows(): void {
		$this->credentialBroker->method('request')->willReturn(['status' => 404, 'headers' => [], 'body' => '']);

		$this->expectException(DoesNotExistException::class);
		$this->expectExceptionMessage('Object "folder/file.txt" not found in bucket "my-bucket".');
		$this->adapter->get('register', 'schema', 'object-id', 'my-bucket/folder/file.txt');
	}//end testGetOfAMissingObjectThrows()
}//end class
