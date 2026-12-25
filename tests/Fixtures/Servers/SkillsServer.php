<?php

declare(strict_types=1);

namespace MujahidAbbas\Umpire\Tests\Fixtures\Servers;

use Laravel\Mcp\Server;
use Laravel\Mcp\Server\Attributes\Name;
use MujahidAbbas\Umpire\Tests\Fixtures\Skills\RefundStepsSkill;

#[Name('Helpdesk skills')]
class SkillsServer extends Server
{
    protected array $skills = [
        RefundStepsSkill::class,
    ];
}
