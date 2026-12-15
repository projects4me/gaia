<?php

/**
 * Projects4Me Copyright (c) 2026. Licensing : http://legal.projects4.me/LICENSE.txt. Do not remove this line
 */

namespace Gaia\Tests\Libraries\Workflows;

use Gaia\Libraries\Transform\TransformCatalog;
use Gaia\Libraries\Workflows\WorkflowCatalogVersion;
use PHPUnit\Framework\TestCase;

/**
 * The catalog version a run evaluates with: the recorded one, 1 for a row without one, the current for a draft.
 *
 * @author   Agent Odysseus <agent.odysseus@projects4.me>
 * @package  Gaia\Tests
 * @category Tests
 * @license  http://www.gnu.org/licenses/agpl.html AGPLv3
 */
class WorkflowCatalogVersionTest extends TestCase
{
    public function testARowWithoutTheColumnReadsAsVersionOne()
    {
        $this->assertSame(1, WorkflowCatalogVersion::of(null));
        $this->assertSame(1, WorkflowCatalogVersion::of(''));
    }

    public function testARecordedVersionIsReadAsStored()
    {
        $this->assertSame(2, WorkflowCatalogVersion::of(2));
        $this->assertSame(2, WorkflowCatalogVersion::of('2'));
    }

    public function testADraftUsesTheCurrentCatalog()
    {
        $reader = new WorkflowCatalogVersion();

        $this->assertSame(TransformCatalog::VERSION, $reader->forVersion(null));
        $this->assertSame(TransformCatalog::VERSION, $reader->forVersion(''));
    }

    public function testARecordedRowReadsItsVersion()
    {
        $this->assertSame(2, $this->readerFor((object) ['transformCatalogVersion' => 2])->forVersion('v1'));
    }

    public function testARowWithANullColumnReadsAsVersionOne()
    {
        $this->assertSame(1, $this->readerFor((object) ['transformCatalogVersion' => null])->forVersion('v1'));
    }

    public function testAMissingRowReadsAsVersionOne()
    {
        $this->assertSame(1, $this->readerFor(null)->forVersion('v1'));
    }

    private function readerFor(?object $row): WorkflowCatalogVersion
    {
        return new class ($row) extends WorkflowCatalogVersion {
            public function __construct(private ?object $row)
            {
            }

            protected function find(string $versionId): ?object
            {
                return $this->row;
            }
        };
    }
}
