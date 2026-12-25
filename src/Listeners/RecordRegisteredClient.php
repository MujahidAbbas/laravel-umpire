<?php

declare(strict_types=1);

namespace MujahidAbbas\Umpire\Listeners;

use Illuminate\Contracts\Config\Repository;
use Illuminate\Contracts\Container\Container;
use Illuminate\Contracts\Debug\ExceptionHandler;
use Illuminate\Database\ConnectionResolverInterface;
use Illuminate\Foundation\Http\Events\RequestHandled;
use Illuminate\Support\Carbon;
use Laravel\Passport\ClientRepository;
use Throwable;
use UnexpectedValueException;

/**
 * Records each client laravel/mcp registers through dynamic client registration, so the purge can
 * tell them from clients made any other way: stock Passport stores nothing that marks them.
 *
 * @internal
 */
class RecordRegisteredClient
{
    public function __construct(
        protected Repository $config,
        protected ConnectionResolverInterface $db,
        protected ExceptionHandler $exceptions,
        protected Container $container,
    ) {}

    public function handle(RequestHandled $event): void
    {
        if (! $event->request->routeIs('mcp.oauth.register') || $event->response->getStatusCode() !== 201) {
            return;
        }

        if (! $this->config->get('umpire.clients.record')) {
            return;
        }

        // A failed write is reported, never thrown: it must not break the registration.
        try {
            $body = json_decode((string) $event->response->getContent(), true, flags: JSON_THROW_ON_ERROR);
            $clientId = is_array($body) ? ($body['client_id'] ?? null) : null;

            if (! is_string($clientId) || $clientId === '') {
                throw new UnexpectedValueException('Umpire could not read the client_id of a client registered through mcp.oauth.register.');
            }

            $clientId = $this->storedKey($clientId);
            $connection = $this->config->get('passport.connection');
            $table = $this->config->get('umpire.clients.table');

            $db = $this->db->connection(is_string($connection) ? $connection : null);
            $insert = fn (): int => $db->table(is_string($table) ? $table : 'mcp_registered_clients')
                ->insertOrIgnore(['client_id' => $clientId, 'registered_at' => Carbon::now()]);

            // Inside a transaction, write through a savepoint: on PostgreSQL a failed insert
            // would otherwise abort the caller's transaction.
            $db->transactionLevel() > 0 ? $db->transaction($insert) : $insert();
        } catch (Throwable $exception) {
            $this->exceptions->report($exception);
        }
    }

    /**
     * The key of the client's row in Passport's table. A stateless client has no row until a user
     * approves it, and its client_id is an encrypted payload, not that key. The key is derived
     * from the payload, so Passport can already tell it at registration.
     */
    protected function storedKey(string $clientId): string
    {
        // Passport before 13.13 has no stateless clients.
        if (! defined(ClientRepository::class.'::STATELESS_PREFIX')) {
            return $clientId;
        }

        $clients = $this->container->make(ClientRepository::class);

        if (! $clients->isStatelessIdentifier($clientId)) {
            return $clientId;
        }

        $key = $clients->findActive($clientId)?->getKey();

        return is_string($key) ? $key : throw new UnexpectedValueException('Umpire could not resolve the key of a stateless client registered through mcp.oauth.register.');
    }
}
