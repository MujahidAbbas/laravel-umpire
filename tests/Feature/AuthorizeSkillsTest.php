<?php

declare(strict_types=1);

use Illuminate\Contracts\Auth\Authenticatable;
use Illuminate\Support\Facades\Exceptions;
use Illuminate\Support\Facades\Gate;
use Laravel\Mcp\Facades\Mcp;
use Laravel\Mcp\Server\Skill;
use MujahidAbbas\Umpire\Exceptions\AuthorizationNotEnforced;
use MujahidAbbas\Umpire\Tests\Fixtures\Servers\MisconfiguredServer;
use MujahidAbbas\Umpire\Tests\Fixtures\Servers\SkillsServer;
use MujahidAbbas\Umpire\Tests\Fixtures\Skills\FrameworkAuthorizeRefundStepsSkill;
use MujahidAbbas\Umpire\Tests\Fixtures\Skills\OverridingRefundStepsSkill;
use MujahidAbbas\Umpire\Tests\Fixtures\Skills\UnguardedRefundStepsSkill;

// laravel/mcp 1.3 added skills: a server's $skills, listed by skills/list and resources/list and
// read through skills/get and resources/read. A Skill is not a Primitive, but laravel/mcp asks its
// shouldRegister() in the same way.

beforeEach(function (): void {
    if (! class_exists(Skill::class)) {
        $this->markTestSkipped('laravel/mcp has skills from 1.3.');
    }

    Mcp::web('mcp/skills', SkillsServer::class)->middleware('auth:api');
});

afterEach(function (): void {
    MisconfiguredServer::$skill = null;
});

const REFUND_STEPS = 'skill://refund-steps/SKILL.md';
const REFUND_LIMITS = 'skill://refund-steps/references/LIMITS.md';

it('lists and serves a guarded skill to a user the Gate allows', function (): void {
    [$agent, $token] = agentWithToken('passport');
    Gate::define('issue-refunds', fn (Authenticatable $user): bool => $user->getAuthIdentifier() === $agent->getAuthIdentifier());

    expect(array_column(rpcResult(postMcp('mcp/skills', rpcMessage('skills/list'), $token))['skills'], 'uri'))->toBe([REFUND_STEPS])
        ->and(array_column(rpcResult(postMcp('mcp/skills', rpcMessage('resources/list'), $token))['resources'], 'uri'))->toBe([REFUND_STEPS])
        ->and(rpcResult(postMcp('mcp/skills', rpcMessage('resources/read', ['uri' => REFUND_LIMITS]), $token))['contents'][0]['text'])->toContain('Refund limits');
});

it('hides a guarded skill and its files from a user the Gate denies', function (): void {
    [, $token] = agentWithToken('passport');
    Gate::define('issue-refunds', fn (Authenticatable $user): bool => false);

    expect(rpcResult(postMcp('mcp/skills', rpcMessage('skills/list'), $token))['skills'])->toBe([])
        ->and(rpcResult(postMcp('mcp/skills', rpcMessage('resources/list'), $token))['resources'])->toBe([]);

    $get = postMcp('mcp/skills', rpcMessage('skills/get', ['uri' => REFUND_STEPS]), $token, 400);

    expect($get[0]['error']['code'])->toBe(-32602);

    foreach ([REFUND_STEPS, REFUND_LIMITS] as $uri) {
        $read = postMcp('mcp/skills', rpcMessage('resources/read', ['uri' => $uri]), $token, 400);

        expect($read[0]['error']['message'])->toBe("Resource [{$uri}] not found.");
    }
});

it('refuses every request to a server with a skill whose #[Authorize] is not enforced', function (string $skill, string $message): void {
    Exceptions::fake();
    MisconfiguredServer::$skill = $skill;

    foreach (['skills/list', 'resources/list', 'tools/list'] as $method) {
        $messages = postMcp('mcp/misconfigured', rpcMessage($method), status: 500);

        expect(json_encode($messages))->not->toContain('refund-steps');
    }

    Exceptions::assertReported(fn (AuthorizationNotEnforced $exception): bool => str_contains($exception->getMessage(), "[{$skill}]")
        && str_contains($exception->getMessage(), $message));
})->with([
    'without the trait' => [UnguardedRefundStepsSkill::class, 'does not use the'],
    'with its own shouldRegister()' => [OverridingRefundStepsSkill::class, 'defines its own shouldRegister()'],
    "with Laravel's attribute" => [FrameworkAuthorizeRefundStepsSkill::class, "which is not Umpire's"],
]);

it('checks a skill registered as an instance', function (): void {
    Exceptions::fake();
    MisconfiguredServer::$skill = new UnguardedRefundStepsSkill;

    postMcp('mcp/misconfigured', rpcMessage('skills/list'), status: 500);

    Exceptions::assertReported(AuthorizationNotEnforced::class);
});

it('leaves a skill registered by path or built with make() public', function (Closure $skill): void {
    MisconfiguredServer::$skill = $skill();

    expect(rpcResult(postMcp('mcp/misconfigured', rpcMessage('skills/list')))['skills'])->toHaveCount(1);
})->with([
    'path' => [fn (): string => dirname(__DIR__).'/Fixtures/Skills/refund-steps'],
    'make()' => [fn (): Skill => Skill::make('macros', 'Reply macros.', 'Use the macros.')],
]);
