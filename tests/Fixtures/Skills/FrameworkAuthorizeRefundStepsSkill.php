<?php

declare(strict_types=1);

namespace MujahidAbbas\Umpire\Tests\Fixtures\Skills;

use Illuminate\Routing\Attributes\Controllers\Authorize;
use Laravel\Mcp\Server\Skill;

#[Authorize('issue-refunds')]
class FrameworkAuthorizeRefundStepsSkill extends Skill
{
    public function path(): string
    {
        return __DIR__.'/refund-steps';
    }
}
