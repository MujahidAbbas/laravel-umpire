<?php

declare(strict_types=1);

namespace MujahidAbbas\Umpire\Tests\Fixtures\Skills;

use Laravel\Mcp\Server\Skill;
use MujahidAbbas\Umpire\Attributes\Authorize;
use MujahidAbbas\Umpire\Concerns\AuthorizesWithGate;

#[Authorize('issue-refunds')]
class OverridingRefundStepsSkill extends Skill
{
    use AuthorizesWithGate;

    public function shouldRegister(): bool
    {
        return true;
    }

    public function path(): string
    {
        return __DIR__.'/refund-steps';
    }
}
