<?php

declare(strict_types=1);

use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Exceptions;
use Illuminate\Support\Once;
use Illuminate\Support\Str;
use Illuminate\Testing\PendingCommand;
use Laravel\Mcp\Server\Http\Controllers\OAuthRegisterController;
use Laravel\Passport\ClientRepository;
use Laravel\Passport\Passport;

// laravel/mcp after 1.4 stores no client at registration: the client_id it returns is an encrypted
// payload, and Passport (13.13+) stores the client, under a key derived from that payload, when a
// user approves it. Umpire records that key at registration, so the purge's rule stays the same.

const REDIRECT_URI = 'https://assistant.example/oauth/callback';

beforeEach(function (): void {
    if (! method_exists(OAuthRegisterController::class, 'registerStatelessClient') || ! method_exists(ClientRepository::class, 'isStatelessIdentifier')) {
        $this->markTestSkipped('This laravel/mcp or Passport has no stateless client registration.');
    }

    usePassportKeys();
    Passport::authorizationView(fn (array $parameters): array => ['authToken' => $parameters['authToken']]);
});

afterEach(function (): void {
    if (property_exists(Passport::class, 'statelessClientsExpireIn')) {
        Passport::$statelessClientsExpireIn = null;
    }
});

/**
 * @param  array<string, mixed>  $metadata
 */
function registerStateless(array $metadata = []): string
{
    // Passport remembers a looked-up client for the rest of the request, and tests share one process.
    Once::flush();

    return test()->postJson(route('mcp.oauth.register'), [
        'client_name' => fake()->company().' Assistant',
        'redirect_uris' => [REDIRECT_URI],
        ...$metadata,
    ])->assertCreated()->json('client_id');
}

/**
 * Approve the client as a signed-in user would, and return the code and its PKCE verifier.
 *
 * @return array{string, string}
 */
function approve(string $clientId): array
{
    Once::flush();
    $verifier = Str::random(64);

    test()->actingAs(agent(), 'web');
    $authToken = test()->get(route('passport.authorizations.authorize', [
        'client_id' => $clientId,
        'redirect_uri' => REDIRECT_URI,
        'response_type' => 'code',
        'scope' => 'mcp:use',
        'code_challenge' => rtrim(strtr(base64_encode(hash('sha256', $verifier, true)), '+/', '-_'), '='),
        'code_challenge_method' => 'S256',
    ]))->assertOk()->json('authToken');

    Once::flush();
    $location = test()->post(route('passport.authorizations.approve'), ['auth_token' => $authToken])->assertRedirect()->headers->get('Location');
    parse_str((string) parse_url((string) $location, PHP_URL_QUERY), $query);

    return [$query['code'], $verifier];
}

function markers(): array
{
    return DB::table('mcp_registered_clients')->pluck('client_id')->all();
}

function purge(): PendingCommand
{
    return test()->artisan('mcp:purge-clients', ['--unused' => true, '--force' => true]);
}

it('records the key an approved client is stored under, before the client exists', function (): void {
    Exceptions::fake();

    $clientId = registerStateless();

    expect($clientId)->toStartWith('passport_sc_')
        ->and(Passport::client()->newQuery()->count())->toBe(0)
        ->and(markers())->toHaveCount(1);
    Exceptions::assertNothingReported();

    approve($clientId);

    expect(Passport::client()->newQuery()->pluck('id')->all())->toBe(markers());
});

it('records a confidential client, which laravel/mcp stores straight away', function (): void {
    $clientId = registerStateless(['token_endpoint_auth_method' => 'client_secret_post']);

    expect(markers())->toBe([$clientId])
        ->and(Passport::client()->newQuery()->pluck('id')->all())->toBe([$clientId]);
});

it('purges an approved client whose code was never exchanged, once the code expired', function (): void {
    $this->travelTo(now()->subDays(2));
    $clientId = registerStateless();
    $this->travelBack();
    approve($clientId);

    purge()->expectsOutputToContain('No clients to delete.')->assertSuccessful();
    expect(Passport::client()->newQuery()->count())->toBe(1);

    $this->travel(11)->minutes();
    purge()->expectsOutput('Deleted 1 client.')->assertSuccessful();
    expect(Passport::client()->newQuery()->count())->toBe(0)
        ->and(Passport::authCode()->newQuery()->count())->toBe(0);
});

it('keeps an approved client that holds a token', function (): void {
    $clientId = registerStateless();
    [$code, $verifier] = approve($clientId);

    Once::flush();
    $this->post(route('passport.token'), [
        'grant_type' => 'authorization_code',
        'client_id' => $clientId,
        'redirect_uri' => REDIRECT_URI,
        'code' => $code,
        'code_verifier' => $verifier,
    ])->assertOk();

    $this->travel(31)->days();
    purge()->expectsOutputToContain('No clients to delete.')->assertSuccessful();

    expect(Passport::client()->newQuery()->count())->toBe(1)
        ->and(markers())->toHaveCount(1);
});

it('never touches a stateless client the app issued itself', function (): void {
    $clientId = app(ClientRepository::class)->createStatelessAuthorizationCodeGrantClient('Help desk', [REDIRECT_URI]);
    approve($clientId);

    $this->travel(31)->days();
    purge()->expectsOutputToContain('No clients to delete.')->assertSuccessful();

    expect(Passport::client()->newQuery()->count())->toBe(1);
});

it('still purges a client that a user approves again after a purge', function (): void {
    $clientId = registerStateless();
    approve($clientId);
    $this->travel(2)->days();
    purge()->expectsOutput('Deleted 1 client.')->assertSuccessful();

    approve($clientId);
    expect(Passport::client()->newQuery()->pluck('id')->all())->toBe(markers());

    $this->travel(1)->days();
    purge()->expectsOutput('Deleted 1 client.')->assertSuccessful();
    expect(Passport::client()->newQuery()->count())->toBe(0);
});

it('deletes the marker with a client whose client_id has expired', function (): void {
    $clientId = registerStateless();
    $this->travel(29)->days();
    approve($clientId);
    $this->travel(2)->days();

    purge()->expectsOutput('Deleted 1 client.')->doesntExpectOutputToContain('expired registration')->assertSuccessful();

    expect(markers())->toBe([]);
});

it('deletes the record of a registration no user approved, once it can no longer be approved', function (): void {
    registerStateless();

    $this->travel(30)->days();
    purge()->doesntExpectOutputToContain('expired registration')->assertSuccessful();
    expect(markers())->toHaveCount(1);

    $this->travel(1)->minutes();
    $this->artisan('mcp:purge-clients', ['--unused' => true])
        ->expectsOutput('1 expired registration record without a client would be deleted.')
        ->assertSuccessful();
    expect(markers())->toHaveCount(1);

    purge()->expectsOutput('1 expired registration record without a client deleted.')->assertSuccessful();
    expect(markers())->toBe([]);
});

it('follows Passport::statelessClientsExpireIn()', function (): void {
    Passport::statelessClientsExpireIn(new DateInterval('P60D'));
    registerStateless();

    $this->travel(31)->days();
    purge()->assertSuccessful();
    expect(markers())->toHaveCount(1);

    $this->travel(30)->days();
    purge()->assertSuccessful();
    expect(markers())->toBe([]);
});
