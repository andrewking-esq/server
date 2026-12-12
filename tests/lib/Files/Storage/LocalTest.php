<?php

/**
 * SPDX-FileCopyrightText: 2016-2024 Nextcloud GmbH and Nextcloud contributors
 * SPDX-FileCopyrightText: 2016 ownCloud, Inc.
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */

namespace Test\Files\Storage;

use OC\Files\Storage\Local;
use OC\Files\Storage\Wrapper\Jail;
use OCP\Files;
use OCP\Files\ForbiddenException;
use OCP\Files\StorageNotAvailableException;
use OCP\IConfig;
use OCP\ITempManager;
use OCP\Server;

/**
 * Class LocalTest
 *
 *
 * @package Test\Files\Storage
 */
#[\PHPUnit\Framework\Attributes\Group('DB')]
class LocalTest extends Storage {
	private const int PAST_MTIME = 946684800;

	/**
	 * @var string tmpDir
	 */
	private $tmpDir;

	#[\Override]
	protected function setUp(): void {
		parent::setUp();

		$this->tmpDir = Server::get(ITempManager::class)->getTemporaryFolder();
		$this->instance = new Local(['datadir' => $this->tmpDir]);
	}

	#[\Override]
	protected function tearDown(): void {
		Files::rmdirr($this->tmpDir);
		parent::tearDown();
	}

	public function testStableEtag(): void {
		$this->instance->file_put_contents('test.txt', 'foobar');
		$etag1 = $this->instance->getETag('test.txt');
		$etag2 = $this->instance->getETag('test.txt');
		$this->assertEquals($etag1, $etag2);
	}

	public function testEtagChange(): void {
		$this->instance->file_put_contents('test.txt', 'foo');
		$this->instance->touch('test.txt', time() - 2);
		$etag1 = $this->instance->getETag('test.txt');
		$this->instance->file_put_contents('test.txt', 'bar');
		$etag2 = $this->instance->getETag('test.txt');
		$this->assertNotEquals($etag1, $etag2);
	}

	public function testInvalidArgumentsEmptyArray(): void {
		$this->expectException(\InvalidArgumentException::class);

		new Local([]);
	}

	public function testInvalidArgumentsNoArray(): void {
		$this->expectException(\InvalidArgumentException::class);

		new Local([]);
	}

	public function testDisallowSymlinksOutsideDatadir(): void {
		$this->expectException(ForbiddenException::class);

		$subDir1 = $this->tmpDir . 'sub1';
		$subDir2 = $this->tmpDir . 'sub2';
		$sym = $this->tmpDir . 'sub1/sym';
		mkdir($subDir1);
		mkdir($subDir2);

		symlink($subDir2, $sym);

		$storage = new Local(['datadir' => $subDir1]);

		$storage->file_put_contents('sym/foo', 'bar');
	}

	public function testDisallowSymlinksInsideDatadir(): void {
		$subDir1 = $this->tmpDir . 'sub1';
		$subDir2 = $this->tmpDir . 'sub1/sub2';
		$sym = $this->tmpDir . 'sub1/sym';
		mkdir($subDir1);
		mkdir($subDir2);

		symlink($subDir2, $sym);

		$storage = new Local(['datadir' => $subDir1]);

		$storage->file_put_contents('sym/foo', 'bar');
		$this->addToAssertionCount(1);
	}

	public static function directorySymlinkRemovalProvider(): array {
		return [
			'rmdir' => ['rmdir'],
			'unlink' => ['unlink'],
		];
	}

	#[\PHPUnit\Framework\Attributes\DataProvider('directorySymlinkRemovalProvider')]
	public function testRemovingDirectorySymlinkPreservesTarget(string $operation): void {
		$targetPath = $this->tmpDir . 'target';
		$linkPath = $this->tmpDir . 'link';

		$this->assertTrue($this->instance->mkdir('target'));
		$this->assertSame(
			strlen('target contents'),
			$this->instance->file_put_contents('target/file.txt', 'target contents'),
		);

		if (!@symlink($targetPath, $linkPath)) {
			$this->markTestSkipped('Failed to create directory symlink');
		}

		$this->assertTrue(is_link($linkPath));
		$this->assertTrue($this->instance->$operation('link'));

		$this->assertFalse(
			is_link($linkPath),
			'The symbolic link should be removed',
		);
		$this->assertDirectoryExists(
			$targetPath,
			'The target directory should be preserved',
		);
		$this->assertFileExists(
			$targetPath . '/file.txt',
			'Files inside the target directory should be preserved',
		);
		$this->assertSame(
			'target contents',
			file_get_contents($targetPath . '/file.txt'),
			'The target file contents should remain unchanged',
		);
	}

	public function testWriteUmaskFilePutContents(): void {
		$oldMask = umask(0333);
		$this->instance->file_put_contents('test.txt', 'sad');
		umask($oldMask);
		$this->assertTrue($this->instance->isUpdatable('test.txt'));
	}

	public function testWriteUmaskMkdir(): void {
		$oldMask = umask(0333);
		$this->instance->mkdir('test.txt');
		umask($oldMask);
		$this->assertTrue($this->instance->isUpdatable('test.txt'));
	}

	public function testWriteUmaskFopen(): void {
		$oldMask = umask(0333);
		$handle = $this->instance->fopen('test.txt', 'w');
		fwrite($handle, 'foo');
		fclose($handle);
		umask($oldMask);
		$this->assertTrue($this->instance->isUpdatable('test.txt'));
	}

	public function testWriteUmaskCopy(): void {
		$this->instance->file_put_contents('source.txt', 'sad');
		$oldMask = umask(0333);
		$this->instance->copy('source.txt', 'test.txt');
		umask($oldMask);
		$this->assertTrue($this->instance->isUpdatable('test.txt'));
	}

	public function testUnavailableExternal(): void {
		$this->expectException(StorageNotAvailableException::class);
		$this->instance = new Local(['datadir' => $this->tmpDir . '/unexist', 'isExternal' => true]);
	}

	public function testUnavailableNonExternal(): void {
		$this->instance = new Local(['datadir' => $this->tmpDir . '/unexist']);
		// no exception thrown
		$this->assertNotNull($this->instance);
	}

	public function testFreeSpaceWithoutReservedMargin(): void {
		$realFree = disk_free_space($this->tmpDir);
		if ($realFree === false) {
			$this->markTestSkipped('disk_free_space is not available');
		}

		// without the config set, free space is reported as-is
		$reported = $this->instance->free_space('');
		$this->assertGreaterThan(0, $reported);
	}

	public function testFreeSpaceReducedByReservedMargin(): void {
		$realFree = disk_free_space($this->tmpDir);
		if ($realFree === false) {
			$this->markTestSkipped('disk_free_space is not available');
		}

		$margin = 1024 * 1024;

		$config = Server::get(IConfig::class);
		$oldValue = $config->getSystemValue('localstorage.min_free_space', 100 * 1024 * 1024);
		try {
			$config->setSystemValue('localstorage.min_free_space', 0);
			$baseline = (new Local(['datadir' => $this->tmpDir]))->free_space('');

			$config->setSystemValue('localstorage.min_free_space', $margin);
			$reported = (new Local(['datadir' => $this->tmpDir]))->free_space('');
		} finally {
			$config->setSystemValue('localstorage.min_free_space', $oldValue);
		}

		// the reported free space must be reduced by (about) the margin;
		// allow a small delta because the real free space can fluctuate
		$this->assertEqualsWithDelta($baseline - $margin, $reported, 64 * 1024);
	}

	public function testFreeSpaceNeverNegativeWithLargeMargin(): void {
		if (disk_free_space($this->tmpDir) === false) {
			$this->markTestSkipped('disk_free_space is not available');
		}

		$config = Server::get(IConfig::class);
		$oldValue = $config->getSystemValue('localstorage.min_free_space', 100 * 1024 * 1024);
		// a margin larger than any plausible disk forces the clamp to 0
		$config->setSystemValue('localstorage.min_free_space', PHP_INT_MAX);
		try {
			$storage = new Local(['datadir' => $this->tmpDir]);
			$reported = $storage->free_space('');
		} finally {
			$config->setSystemValue('localstorage.min_free_space', $oldValue);
		}

		$this->assertSame(0, $reported);
	}

	public function testMoveNestedJail(): void {
		$this->instance->mkdir('foo');
		$this->instance->mkdir('foo/bar');
		$this->instance->mkdir('target');
		$this->instance->file_put_contents('foo/bar/file.txt', 'foo');
		$jail1 = new Jail([
			'storage' => $this->instance,
			'root' => 'foo'
		]);
		$jail2 = new Jail([
			'storage' => $jail1,
			'root' => 'bar'
		]);
		$jail3 = new Jail([
			'storage' => $this->instance,
			'root' => 'target'
		]);
		$jail3->moveFromStorage($jail2, 'file.txt', 'file.txt');
		$this->assertTrue($this->instance->file_exists('target/file.txt'));
	}

	public function testFopenRestoresUmaskWhenTheWritePathThrows(): void {
		$storage = new class(['datadir' => $this->tmpDir]) extends Local {
			#[\Override]
			public function __construct(array $parameters) {
				parent::__construct($parameters);
				$this->unlinkOnTruncate = true;
			}

			#[\Override]
			public function unlink(string $path): bool {
				throw new \RuntimeException('unlink failed');
			}
		};

		$ambient = umask(0077);
		$thrown = false;
		try {
			$storage->fopen('target.txt', 'w');
		} catch (\RuntimeException) {
			$thrown = true;
		}
		$leaked = umask($ambient);

		$this->assertTrue($thrown, 'the exception has to propagate');
		$this->assertSame(0077, $leaked, 'umask has to be restored when the write path throws');
	}

	public function testFopenRecoveryLeavesEntriesOutsideTheDataDirectoryAlone(): void {
		if (!function_exists('exec')) {
			$this->markTestSkipped('exec() is required to change the path type out of process');
		}

		$dataDir = rtrim($this->tmpDir, '/');
		$stalePath = $this->tmpDir . 'folder';
		$file = $stalePath . '/a.txt';

		// opened only to get the "not a directory" entry into the realpath cache
		$this->instance->file_put_contents('folder', 'its a file');
		$handle = $this->instance->fopen('folder', 'r');
		$this->assertIsResource($handle);
		fclose($handle);

		if ((realpath_cache_get()[$stalePath]['is_dir'] ?? null) !== false) {
			$this->markTestSkipped('the realpath cache of this setup does not hold the directory flag');
		}

		realpath(__DIR__);
		realpath($dataDir);
		$this->assertArrayHasKey(__DIR__, realpath_cache_get());
		$this->assertArrayHasKey($dataDir, realpath_cache_get());

		exec(
			'rm -f ' . escapeshellarg($stalePath)
			. ' && mkdir -p ' . escapeshellarg($stalePath)
			. ' && printf abc > ' . escapeshellarg($file),
			$output,
			$status
		);
		$this->assertSame(0, $status, 'failed to replace the file with a directory');

		$handle = $this->instance->fopen('folder/a.txt', 'r');
		$this->assertIsResource($handle);
		fclose($handle);

		$cache = realpath_cache_get();
		$this->assertArrayHasKey(__DIR__, $cache, 'entries outside the data directory have to survive');
		$this->assertArrayHasKey($dataDir, $cache, 'the walk has to stop at the data directory');
	}

	public static function dataStaleRealpathCache(): array {
		return [
			// invalidating only the direct parent passes the first and fails the second
			'stale direct parent' => ['staleName' => 'folder', 'filePath' => 'folder/a.txt'],
			'stale grandparent' => ['staleName' => 'nickname', 'filePath' => 'nickname/folder/a.txt'],
		];
	}

	/**
	 * The type change has to happen out of process: PHP drops its own realpath cache
	 * entry when it is the one calling unlink() and mkdir(), so doing it here would
	 * leave nothing stale and the test would pass either way.
	 */
	#[\PHPUnit\Framework\Attributes\DataProvider('dataStaleRealpathCache')]
	public function testFopenRecoversFromStaleRealpathCache(string $staleName, string $filePath): void {
		if (!function_exists('exec')) {
			$this->markTestSkipped('exec() is required to change the path type out of process');
		}

		$stalePath = $this->tmpDir . $staleName;
		$file = $this->tmpDir . $filePath;

		// opened only to get the "not a directory" entry into the realpath cache
		$this->instance->file_put_contents($staleName, 'its a file');
		$handle = $this->instance->fopen($staleName, 'r');
		$this->assertIsResource($handle);
		fclose($handle);

		if ((realpath_cache_get()[$stalePath]['is_dir'] ?? null) !== false) {
			$this->markTestSkipped('the realpath cache of this setup does not hold the directory flag');
		}

		exec(
			'rm -f ' . escapeshellarg($stalePath)
			. ' && mkdir -p ' . escapeshellarg(dirname($file))
			. ' && printf abc > ' . escapeshellarg($file),
			$output,
			$status
		);
		$this->assertSame(0, $status, 'failed to replace the file with a directory');

		$handle = $this->instance->fopen($filePath, 'r');
		$this->assertIsResource($handle, 'fopen() has to recover from the stale realpath cache entry');
		$this->assertSame('abc', stream_get_contents($handle));
		fclose($handle);
	}

	public function testCopyFromStoragePreservesMtimeOnlyWhenRequested(): void {
		$source = new Local(['datadir' => Server::get(ITempManager::class)->getTemporaryFolder()]);
		$targetDir = Server::get(ITempManager::class)->getTemporaryFolder();
		$target = new Local(['datadir' => $targetDir]);
		$this->writeAgedTree($source);

		try {
			$this->assertTrue($target->copyFromStorage($source, 'plain.txt', 'copied.txt', false));
			$this->assertNotSame(self::PAST_MTIME + 3, $target->filemtime('copied.txt'));

			$this->assertTrue($target->copyFromStorage($source, 'plain.txt', 'plain.txt', true));
			$this->assertTrue($target->copyFromStorage($source, 'folder', 'folder', true));
			$this->assertAgedMtimes($target);
		} finally {
			Files::rmdirr($source->getSourcePath(''));
			Files::rmdirr($targetDir);
		}
	}

	public function testMoveFromNonLocalStoragePreservesMtime(): void {
		$source = new class extends \OC\Files\Storage\Temporary {
			#[\Override]
			public function instanceOfStorage(string $class): bool {
				if (ltrim($class, '\\') === Local::class) {
					return false;
				}
				return parent::instanceOfStorage($class);
			}
		};
		$this->writeAgedTree($source);

		$this->assertTrue($this->instance->moveFromStorage($source, 'plain.txt', 'plain.txt'));
		$this->assertTrue($this->instance->moveFromStorage($source, 'folder', 'folder'));
		$this->assertAgedMtimes($this->instance);
		$this->assertFalse($source->file_exists('plain.txt'));
		$this->assertFalse($source->file_exists('folder'));
	}

	public function testCrossFilesystemMovePreservesMtime(): void {
		$sourceDir = '/dev/shm/nc-mtime-src-' . uniqid('', true);
		$targetDir = sys_get_temp_dir() . '/nc-mtime-dst-' . uniqid('', true);
		mkdir($sourceDir);
		mkdir($targetDir);
		$this->assertNotEquals(stat($sourceDir)['dev'], stat($targetDir)['dev'], 'cross-filesystem rename fallback is only reached on two devices');

		$source = new Local(['datadir' => $sourceDir]);
		$target = new Local(['datadir' => $targetDir]);
		$this->writeAgedTree($source);

		try {
			$this->assertTrue($target->moveFromStorage($source, 'plain.txt', 'plain.txt'));
			$this->assertTrue($target->moveFromStorage($source, 'folder', 'folder'));
			$this->assertAgedMtimes($target);
			$this->assertSame('plain', $target->file_get_contents('plain.txt'));
			$this->assertSame('nested', $target->file_get_contents('folder/nested/file.txt'));
			$this->assertFalse($source->file_exists('plain.txt'));
			$this->assertFalse($source->file_exists('folder'));
		} finally {
			Files::rmdirr($sourceDir);
			Files::rmdirr($targetDir);
		}
	}

	private function writeAgedTree(Local $storage): void {
		$storage->mkdir('folder');
		$storage->mkdir('folder/nested');
		$storage->file_put_contents('folder/nested/file.txt', 'nested');
		$storage->file_put_contents('plain.txt', 'plain');
		$storage->touch('folder/nested/file.txt', self::PAST_MTIME);
		$storage->touch('folder/nested', self::PAST_MTIME + 1);
		$storage->touch('folder', self::PAST_MTIME + 2);
		$storage->touch('plain.txt', self::PAST_MTIME + 3);
	}

	private function assertAgedMtimes(Local $storage): void {
		$this->assertSame(self::PAST_MTIME, $storage->filemtime('folder/nested/file.txt'));
		$this->assertSame(self::PAST_MTIME + 1, $storage->filemtime('folder/nested'));
		$this->assertSame(self::PAST_MTIME + 2, $storage->filemtime('folder'));
		$this->assertSame(self::PAST_MTIME + 3, $storage->filemtime('plain.txt'));
	}
}
