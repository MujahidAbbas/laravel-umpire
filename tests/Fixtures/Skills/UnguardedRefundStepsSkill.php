<?php

declare(strict_types=1);

namespace MujahidAbbas\Umpire\Tests\Fixtures\Skills;

use Laravel\Mcp\Server\Skill;
use MujahidAbbas\Umpire\Attributes\Authorize;

#[Authorize('issue-refunds')]
class UnguardedRefundStepsSkill extends Skill
{
    public function path(): string
    {
        return __DIR__.'/refund-steps';
    }
}
