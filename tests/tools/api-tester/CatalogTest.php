<?php

/**
 * Projects4Me Copyright (c) 2026. Licensing : http://legal.projects4.me/LICENSE.txt. Do not remove this line
 */

namespace Gaia\Tests\Tools\ApiTester;

use ApiTester\Catalog;
use PHPUnit\Framework\TestCase;

/**
 * Unit tests for loading an api-tester catalog from a file or a directory of files (agaia-5604).
 *
 * @author Hammad Hassan <gollomer@gmail.com>
 * @package Gaia\Tests
 * @category Tests
 * @license http://www.gnu.org/licenses/agpl.html AGPLv3
 */
class CatalogTest extends TestCase
{
    /**
     * @var string
     */
    private $dir;

    protected function setUp(): void
    {
        $this->dir = sys_get_temp_dir() . '/api-tester-catalog-' . bin2hex(random_bytes(4));
        mkdir($this->dir, 0777, true);
    }

    protected function tearDown(): void
    {
        array_map('unlink', glob($this->dir . '/*'));
        rmdir($this->dir);
    }

    /**
     * @param string $name
     * @param string[] $ids
     */
    private function write(string $name, array $ids)
    {
        $cases = array_map(function ($id) {
            return ['id' => $id, 'method' => 'GET', 'path' => '/api/v1/' . $id];
        }, $ids);
        file_put_contents($this->dir . '/' . $name, json_encode(['apis' => $cases]));
    }

    public function testADirectoryRunsItsJsonFilesInFileNameOrder()
    {
        $this->write('widget.json', ['widget-list']);
        $this->write('000-existing.json', ['first', 'second']);
        $this->write('gadget-reports.json', ['gadget-report']);
        $this->write('gadget.json', ['gadget-list']);
        file_put_contents($this->dir . '/README.md', 'not a catalog file');

        $catalog = new Catalog($this->dir . '/');

        $this->assertTrue($catalog->exists());
        $this->assertSame(
            ['000-existing.json', 'gadget-reports.json', 'gadget.json', 'widget.json'],
            array_map('basename', $catalog->files())
        );
        $this->assertSame(
            ['first', 'second', 'gadget-report', 'gadget-list', 'widget-list'],
            array_column($catalog->cases(), 'id')
        );
    }

    public function testASingleFileIsItsOwnCatalog()
    {
        $this->write('live.json', ['one', 'two']);

        $catalog = new Catalog($this->dir . '/live.json');

        $this->assertTrue($catalog->exists());
        $this->assertSame(['one', 'two'], array_column($catalog->cases(), 'id'));
        $this->assertFalse((new Catalog($this->dir . '/missing.json'))->exists());
    }

    public function testAnIdRepeatedAcrossFilesIsRefused()
    {
        $this->write('000-existing.json', ['issue-list']);
        $this->write('issue.json', ['issue-list']);

        $this->expectException(\RuntimeException::class);
        $this->expectExceptionMessage('Duplicate case id issue-list');

        (new Catalog($this->dir))->cases();
    }

    public function testADirectoryWithoutCatalogFilesIsRefused()
    {
        file_put_contents($this->dir . '/notes.txt', 'not a catalog');

        $this->expectException(\RuntimeException::class);
        $this->expectExceptionMessage('No catalog files (*.json) in ' . $this->dir);

        (new Catalog($this->dir))->cases();
    }

    public function testAFileWithoutAnApisListIsRefused()
    {
        $this->write('000-existing.json', ['one']);
        file_put_contents($this->dir . '/broken.json', '{"cases": []}');

        $this->expectException(\RuntimeException::class);
        $this->expectExceptionMessage('Invalid APIs file: ' . $this->dir . '/broken.json');

        (new Catalog($this->dir))->cases();
    }
}
