<?php

declare(strict_types=1);

namespace MujahidAbbas\Umpire\Tests\Fixtures\Skills;

use Laravel\Mcp\Server\Skill;
use MujahidAbbas\Umpire\Attributes\Authorize;
use MujahidAbbas\Umpire\Concerns\AuthorizesWithGate;

#[Authorize('issue-refunds')]
class RefundStepsSkill extends Skill
{
    use AuthorizesWithGate;

    public function path(): string
    {
        return __DIR__.'/refund-steps';
    }
}
