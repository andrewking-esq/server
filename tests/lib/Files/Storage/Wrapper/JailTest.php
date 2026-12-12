<?php

/**
 * SPDX-FileCopyrightText: 2019-2024 Nextcloud GmbH and Nextcloud contributors
 * SPDX-FileCopyrightText: 2016 ownCloud, Inc.
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */

namespace Test\Files\Storage\Wrapper;

use OC\Files\Filesystem;
use OC\Files\Storage\Temporary;
use OC\Files\Storage\Wrapper\Jail;

class JailTest extends \Test\Files\Storage\Storage {
	/**
	 * @var Temporary
	 */
	private $sourceStorage;

	#[\Override]
	protected function setUp(): void {
		parent::setUp();
		$this->sourceStorage = new Temporary([]);
		$this->sourceStorage->mkdir('foo');
		$this->instance = new Jail([
			'storage' => $this->sourceStorage,
			'root' => 'foo'
		]);
	}

	#[\Override]
	protected function tearDown(): void {
		// test that nothing outside our jail is touched
		$contents = [];
		$dh = $this->sourceStorage->opendir('');
		while (($file = readdir($dh)) !== false) {
			if (!Filesystem::isIgnoredDir($file)) {
				$contents[] = $file;
			}
		}
		$this->assertEquals(['foo'], $contents);
		$this->sourceStorage->cleanUp();
		parent::tearDown();
	}

	public function testMkDirRooted(): void {
		$this->instance->mkdir('bar');
		$this->assertTrue($this->sourceStorage->is_dir('foo/bar'));
	}

	public function testFilePutContentsRooted(): void {
		$this->instance->file_put_contents('bar', 'asd');
		$this->assertEquals('asd', $this->sourceStorage->file_get_contents('foo/bar'));
	}

	public function testCopyFromStoragePreservesMtime(): void {
		$past = 946684800;
		$source = new Temporary([]);
		$source->mkdir('folder');
		$source->mkdir('folder/nested');
		$source->file_put_contents('folder/nested/file.txt', 'nested');
		$source->file_put_contents('plain.txt', 'plain');
		$source->touch('folder/nested/file.txt', $past);
		$source->touch('folder/nested', $past + 1);
		$source->touch('folder', $past + 2);
		$source->touch('plain.txt', $past + 3);

		$this->assertTrue($this->instance->copyFromStorage($source, 'plain.txt', 'plain.txt', true));
		$this->assertTrue($this->instance->copyFromStorage($source, 'folder', 'folder', true));

		$this->assertSame($past + 3, $this->sourceStorage->filemtime('foo/plain.txt'));
		$this->assertSame($past, $this->sourceStorage->filemtime('foo/folder/nested/file.txt'));
		$this->assertSame($past + 1, $this->sourceStorage->filemtime('foo/folder/nested'));
		$this->assertSame($past + 2, $this->sourceStorage->filemtime('foo/folder'));
		$source->cleanUp();
	}
}
