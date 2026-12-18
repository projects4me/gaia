<?php

/**
 * Projects4Me Copyright (c) 2026. Licensing : http://legal.projects4.me/LICENSE.txt. Do not remove this line
 */

namespace Gaia\Tests\Libraries\Workflows;

use Gaia\Libraries\Limits\LimitScope;
use Gaia\Libraries\Workflows\CascadeLimits;
use PHPUnit\Framework\TestCase;

/**
 * The chain depth and budget resolve through the limits catalog (Limits D-003).
 */
class CascadeLimitsResolverTest extends TestCase
{
    public function testTheDocumentedDefaults()
    {
        $this->assertSame(5, CascadeLimits::maxDepth());
        $this->assertSame(20, CascadeLimits::chainBudget());
    }

    public function testAWorkflowOverrideChangesTheValueAndIsCapped()
    {
        $this->assertSame(2, CascadeLimits::maxDepth(LimitScope::system()->withWorkflow(['chain.maxDepth' => 2])));
        $this->assertSame(10, CascadeLimits::maxDepth(LimitScope::system()->withWorkflow(['chain.maxDepth' => 50])));
        $this->assertSame(7, CascadeLimits::chainBudget(LimitScope::system()->withWorkflow(['chain.runsPer10Minutes' => 7])));
    }
}
