<?php

/**
 * SPDX-FileCopyrightText: 2019-2024 Nextcloud GmbH and Nextcloud contributors
 * SPDX-FileCopyrightText: 2016 ownCloud, Inc.
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */

namespace Test\Files\Storage;

use OC\Files\Storage\Wrapper\Jail;
use OC\Files\Storage\Wrapper\Wrapper;
use OCP\Files;
use OCP\Files\IFilenameValidator;
use OCP\Files\InvalidCharacterInPathException;
use OCP\Files\InvalidPathException;
use OCP\ITempManager;
use OCP\Server;
use PHPUnit\Framework\MockObject\MockObject;

/**
 * Class CommonTest
 *
 *
 * @package Test\Files\Storage
 */
#[\PHPUnit\Framework\Attributes\Group('DB')]
class CommonTest extends Storage {

	private const int PAST_MTIME = 946684800;

	private string $tmpDir;
	private IFilenameValidator&MockObject $filenameValidator;

	#[\Override]
	protected function setUp(): void {
		parent::setUp();

		$this->filenameValidator = $this->createMock(IFilenameValidator::class);
		$this->overwriteService(IFilenameValidator::class, $this->filenameValidator);
		$this->tmpDir = Server::get(ITempManager::class)->getTemporaryFolder();
		$this->instance = new \OC\Files\Storage\CommonTest(['datadir' => $this->tmpDir]);
	}

	#[\Override]
	protected function tearDown(): void {
		Files::rmdirr($this->tmpDir);
		$this->restoreService(IFilenameValidator::class);
		parent::tearDown();
	}

	public function testVerifyPath(): void {
		$this->filenameValidator
			->expects($this->once())
			->method('validateFilename')
			->with('invalid:char.txt')
			->willThrowException(new InvalidCharacterInPathException());
		$this->expectException(InvalidPathException::class);

		$this->instance->verifyPath('/', 'invalid:char.txt');
	}

	public function testVerifyPathSucceed(): void {
		$this->filenameValidator
			->expects($this->once())
			->method('validateFilename')
			->with('valid-char.txt');

		$this->instance->verifyPath('/', 'valid-char.txt');
	}

	public function testMoveFromStorageWrapped(): void {
		/** @var \OC\Files\Storage\CommonTest|MockObject $instance */
		$instance = $this->getMockBuilder(\OC\Files\Storage\CommonTest::class)
			->onlyMethods(['copyFromStorage', 'rmdir', 'unlink'])
			->setConstructorArgs([['datadir' => $this->tmpDir]])
			->getMock();
		$instance->method('copyFromStorage')
			->willThrowException(new \Exception('copy'));

		$source = new Wrapper([
			'storage' => $instance,
		]);

		$instance->file_put_contents('foo.txt', 'bar');
		$instance->moveFromStorage($source, 'foo.txt', 'bar.txt');
		$this->assertTrue($instance->file_exists('bar.txt'));
	}

	public function testMoveFromStorageJailed(): void {
		/** @var \OC\Files\Storage\CommonTest|MockObject $instance */
		$instance = $this->getMockBuilder(\OC\Files\Storage\CommonTest::class)
			->onlyMethods(['copyFromStorage', 'rmdir', 'unlink'])
			->setConstructorArgs([['datadir' => $this->tmpDir]])
			->getMock();
		$instance->method('copyFromStorage')
			->willThrowException(new \Exception('copy'));

		$source = new Jail([
			'storage' => $instance,
			'root' => 'foo'
		]);
		$source = new Wrapper([
			'storage' => $source
		]);

		$instance->mkdir('foo');
		$instance->file_put_contents('foo/foo.txt', 'bar');
		$instance->moveFromStorage($source, 'foo.txt', 'bar.txt');
		$this->assertTrue($instance->file_exists('bar.txt'));
	}

	public function testMoveFromStorageNestedJail(): void {
		/** @var \OC\Files\Storage\CommonTest|MockObject $instance */
		$instance = $this->getMockBuilder(\OC\Files\Storage\CommonTest::class)
			->onlyMethods(['copyFromStorage', 'rmdir', 'unlink'])
			->setConstructorArgs([['datadir' => $this->tmpDir]])
			->getMock();
		$instance->method('copyFromStorage')
			->willThrowException(new \Exception('copy'));

		$source = new Jail([
			'storage' => $instance,
			'root' => 'foo'
		]);
		$source = new Wrapper([
			'storage' => $source
		]);
		$source = new Jail([
			'storage' => $source,
			'root' => 'bar'
		]);
		$source = new Wrapper([
			'storage' => $source
		]);

		$instance->mkdir('foo');
		$instance->mkdir('foo/bar');
		$instance->file_put_contents('foo/bar/foo.txt', 'bar');
		$instance->moveFromStorage($source, 'foo.txt', 'bar.txt');
		$this->assertTrue($instance->file_exists('bar.txt'));
	}

	public function testCopyFileOntoItselfIsSuccessfulNoOp(): void {
		$this->instance->file_put_contents('same.txt', 'contents');

		$this->assertTrue($this->instance->copy('same.txt', 'same.txt'));
		$this->assertSame('contents', $this->instance->file_get_contents('same.txt'));
	}

	public function testCopyDirectoryOntoItselfIsSuccessfulNoOp(): void {
		$this->instance->mkdir('same');
		$this->instance->file_put_contents('same/file.txt', 'contents');

		$this->assertTrue($this->instance->copy('same', 'same'));
		$this->assertSame('contents', $this->instance->file_get_contents('same/file.txt'));
	}

	public function testCopyMissingPathOntoItselfFails(): void {
		$this->assertFalse($this->instance->copy('missing', 'missing'));
	}

	public function testCopyDirectoryOntoAncestorFails(): void {
		$this->instance->mkdir('parent');
		$this->instance->mkdir('parent/child');
		$this->instance->file_put_contents('parent/child/file.txt', 'child');
		$this->instance->file_put_contents('parent/file.txt', 'parent');

		$this->assertFalse($this->instance->copy('parent/child', 'parent'));
		$this->assertSame('child', $this->instance->file_get_contents('parent/child/file.txt'));
		$this->assertSame('parent', $this->instance->file_get_contents('parent/file.txt'));
	}

	public function testCopyDirectoryIntoDescendantFails(): void {
		$this->instance->mkdir('parent');
		$this->instance->mkdir('parent/child');
		$this->instance->file_put_contents('parent/file.txt', 'parent');

		$this->assertFalse($this->instance->copy('parent/', 'parent/child'));
		$this->assertSame('parent', $this->instance->file_get_contents('parent/file.txt'));
		$this->assertFalse($this->instance->file_exists('parent/child/child'));
	}

	public function testCopyDirectoryFailsWhenRemovingTheTargetRemovedTheSource(): void {
		$instance = $this->getMockBuilder(\OC\Files\Storage\CommonTest::class)
			->onlyMethods(['remove'])
			->setConstructorArgs([['datadir' => $this->tmpDir]])
			->getMock();
		$instance->mkdir('source');
		$instance->file_put_contents('source/file.txt', 'contents');
		$instance->mkdir('alias');
		// Removing an alias of the source, e.g. a differently cased name, removes the source as well
		$instance->expects($this->once())
			->method('remove')
			->with('alias')
			->willReturnCallback(function (): bool {
				Files::rmdirr($this->tmpDir . '/alias');
				Files::rmdirr($this->tmpDir . '/source');
				return true;
			});

		$this->assertFalse($instance->copy('source', 'alias'));
		$this->assertFalse($instance->file_exists('alias'));
	}

	public function testCopyFileFailsWhenWrittenSizeDiffers(): void {
		$instance = $this->getMockBuilder(\OC\Files\Storage\CommonTest::class)
			->onlyMethods(['filesize'])
			->setConstructorArgs([['datadir' => $this->tmpDir]])
			->getMock();
		$instance->file_put_contents('source.txt', 'contents');
		// A stream wrapper that fails while writing on close still lets fclose() succeed
		$instance->expects($this->once())
			->method('filesize')
			->with('target.txt')
			->willReturn(3);

		$this->assertFalse($instance->copy('source.txt', 'target.txt'));
	}

	public function testCopyReturnsFalseWhenDirectoryCannotBeOpened(): void {
		$this->instance->mkdir('source');

		$instance = $this->getMockBuilder(\OC\Files\Storage\CommonTest::class)
			->onlyMethods(['opendir'])
			->setConstructorArgs([['datadir' => $this->tmpDir]])
			->getMock();
		$instance->expects($this->once())
			->method('opendir')
			->with('source')
			->willReturn(false);

		$this->assertFalse($instance->copy('source', 'target'));
	}

	public function testCopyClosesSourceStreamWhenTargetCannotBeOpened(): void {
		$sourceStream = fopen('php://temp', 'r+');
		fwrite($sourceStream, 'contents');
		rewind($sourceStream);

		$instance = $this->getMockBuilder(\OC\Files\Storage\CommonTest::class)
			->onlyMethods(['fopen'])
			->setConstructorArgs([['datadir' => $this->tmpDir]])
			->getMock();
		$instance->expects($this->exactly(2))
			->method('fopen')
			->willReturnOnConsecutiveCalls($sourceStream, false);

		$this->assertFalse($instance->copy('source.txt', 'target.txt'));
		$this->assertFalse(is_resource($sourceStream));
	}

	public function testMoveFromStoragePreservesMtimeOfFileAndNestedFiles(): void {
		$sourceDir = Server::get(ITempManager::class)->getTemporaryFolder();
		$source = $this->storageWithAgedTree($sourceDir);

		try {
			$this->assertTrue($this->instance->moveFromStorage($source, 'plain.txt', 'plain.txt'));
			$this->assertTrue($this->instance->moveFromStorage($source, 'folder', 'folder'));
			$this->assertAgedMtimes($this->instance);
			$this->assertFalse($source->file_exists('plain.txt'));
			$this->assertFalse($source->file_exists('folder'));
		} finally {
			Files::rmdirr($sourceDir);
		}
	}

	public function testCopyFromStoragePreservesMtimeOnlyWhenRequested(): void {
		$sourceDir = Server::get(ITempManager::class)->getTemporaryFolder();
		$source = $this->storageWithAgedTree($sourceDir);

		try {
			$this->assertTrue($this->instance->copyFromStorage($source, 'plain.txt', 'copied.txt', false));
			$this->assertNotSame(self::PAST_MTIME + 3, $this->instance->filemtime('copied.txt'));

			$this->assertTrue($this->instance->copyFromStorage($source, 'plain.txt', 'plain.txt', true));
			$this->assertTrue($this->instance->copyFromStorage($source, 'folder', 'folder', true));
			$this->assertAgedMtimes($this->instance);
			$this->assertTrue($source->file_exists('plain.txt'));
		} finally {
			Files::rmdirr($sourceDir);
		}
	}

	private function storageWithAgedTree(string $directory): \OC\Files\Storage\CommonTest {
		$storage = new \OC\Files\Storage\CommonTest(['datadir' => $directory]);
		$storage->mkdir('folder');
		$storage->mkdir('folder/nested');
		$storage->file_put_contents('folder/nested/file.txt', 'nested');
		$storage->file_put_contents('plain.txt', 'plain');
		$storage->touch('folder/nested/file.txt', self::PAST_MTIME);
		$storage->touch('folder/nested', self::PAST_MTIME + 1);
		$storage->touch('folder', self::PAST_MTIME + 2);
		$storage->touch('plain.txt', self::PAST_MTIME + 3);
		return $storage;
	}

	private function assertAgedMtimes(\OC\Files\Storage\Common $storage, string $prefix = ''): void {
		$prefix = $prefix === '' ? '' : rtrim($prefix, '/') . '/';
		$this->assertSame(self::PAST_MTIME, $storage->filemtime($prefix . 'folder/nested/file.txt'));
		$this->assertSame(self::PAST_MTIME + 1, $storage->filemtime($prefix . 'folder/nested'));
		$this->assertSame(self::PAST_MTIME + 2, $storage->filemtime($prefix . 'folder'));
		$this->assertSame(self::PAST_MTIME + 3, $storage->filemtime($prefix . 'plain.txt'));
	}
}
