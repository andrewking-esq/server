<?php

/**
 * SPDX-FileCopyrightText: 2023 Nextcloud GmbH and Nextcloud contributors
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */

namespace lib\Files\Storage\Wrapper;

use OC\Files\Storage\Temporary;
use OC\Files\Storage\Wrapper\KnownMtime;
use PHPUnit\Framework\MockObject\MockObject;
use Psr\Clock\ClockInterface;
use Test\Files\Storage\Storage;

#[\PHPUnit\Framework\Attributes\Group('DB')]
class KnownMtimeTest extends Storage {
	/** @var Temporary */
	private $sourceStorage;

	/** @var ClockInterface|MockObject */
	private $clock;
	private int $fakeTime = 0;

	#[\Override]
	protected function setUp(): void {
		parent::setUp();
		$this->fakeTime = 0;
		$this->sourceStorage = new Temporary([]);
		$this->clock = $this->createMock(ClockInterface::class);
		$this->clock->method('now')->willReturnCallback(function () {
			if ($this->fakeTime) {
				return new \DateTimeImmutable("@{$this->fakeTime}");
			} else {
				return new \DateTimeImmutable();
			}
		});
		$this->instance = $this->getWrappedStorage();
	}

	#[\Override]
	protected function tearDown(): void {
		$this->sourceStorage->cleanUp();
		parent::tearDown();
	}

	protected function getWrappedStorage() {
		return new KnownMtime([
			'storage' => $this->sourceStorage,
			'clock' => $this->clock,
		]);
	}

	public function testNewerKnownMtime(): void {
		$future = time() + 1000;
		$this->fakeTime = $future;

		$this->instance->file_put_contents('foo.txt', 'bar');

		// fuzzy match since the clock might have ticked
		$this->assertLessThan(2, abs(time() - $this->sourceStorage->filemtime('foo.txt')));
		$this->assertEquals($this->sourceStorage->filemtime('foo.txt'), $this->sourceStorage->stat('foo.txt')['mtime']);
		$this->assertEquals($this->sourceStorage->filemtime('foo.txt'), $this->sourceStorage->getMetaData('foo.txt')['mtime']);

		$this->assertEquals($future, $this->instance->filemtime('foo.txt'));
		$this->assertEquals($future, $this->instance->stat('foo.txt')['mtime']);
		$this->assertEquals($future, $this->instance->getMetaData('foo.txt')['mtime']);
	}

	public function testMoveFromStorageKeepsSourceMtime(): void {
		$past = 946684800;
		// A clock ahead of the real time makes a wrapper that records "now" hide the preserved mtime.
		$this->fakeTime = time() + 100000;

		$source = new Temporary([]);
		$source->file_put_contents('plain.txt', 'plain');
		$source->mkdir('folder');
		$source->mkdir('folder/nested');
		$source->file_put_contents('folder/nested/file.txt', 'nested');
		$source->touch('plain.txt', $past);
		$source->touch('folder/nested/file.txt', $past + 1);
		$source->touch('folder/nested', $past + 2);
		$source->touch('folder', $past + 3);

		$this->assertTrue($this->instance->moveFromStorage($source, 'plain.txt', 'plain.txt'));
		$this->assertTrue($this->instance->moveFromStorage($source, 'folder', 'folder'));

		$this->assertSame($past, $this->instance->filemtime('plain.txt'));
		$this->assertSame($past, $this->instance->stat('plain.txt')['mtime']);
		$this->assertSame($past + 1, $this->instance->filemtime('folder/nested/file.txt'));
		$this->assertSame($past + 2, $this->instance->filemtime('folder/nested'));
		$this->assertSame($past + 3, $this->instance->filemtime('folder'));
		$source->cleanUp();
	}

	public function testCopyFromStorageCanPreserveMtime(): void {
		$past = 946684800;
		$this->fakeTime = time() + 100000;

		$source = new Temporary([]);
		$source->file_put_contents('plain.txt', 'plain');
		$source->touch('plain.txt', $past);

		$this->assertTrue($this->instance->copyFromStorage($source, 'plain.txt', 'plain.txt', true));
		$this->assertSame($past, $this->instance->filemtime('plain.txt'));

		$this->assertTrue($this->instance->copyFromStorage($source, 'plain.txt', 'fresh.txt', false));
		$this->assertSame($this->fakeTime, $this->instance->filemtime('fresh.txt'));
		$source->cleanUp();
	}
}
