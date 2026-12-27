<?php

declare(strict_types=1);

namespace RealmForge\Controllers;

use RealmForge\Core\ApiIdempotency;
use RealmForge\Core\ApiTokens;
use RealmForge\Core\FamilyGame;
use RealmForge\Core\GameError;
use RealmForge\Core\Lang;
use RealmForge\Core\RateLimiter;
use RealmForge\Core\Router;

/**
 * The JSON API at /api/v1 (docs/API.md). Every call but the index needs a personal token in the Authorization
 * header ("Bearer rf_..."); each token may make api.per_minute calls a minute. Answers are JSON objects; a refusal
 * is {"error": key, "message": text} with a 4xx status. The API uses no cookies and no session.
 */
final class ApiController
{
    public const VERSION = 'v1';

    /** The core's own reads; a family's list may not take one of their names. */
    private const CORE_READS = ['me', 'round', 'rounds', 'rankings', 'news', 'actions', 'map'];

    /** @var array{user_id:int, username:string, token_id:int}|null */
    private ?array $caller = null;

    /** @param array<string,mixed> $config */
    public function __construct(
        private FamilyGame $game,
        private ApiTokens $tokens,
        private RateLimiter $limiter,
        private Lang $lang,
        private array $config,
        private ?ApiIdempotency $idempotency = null,
    ) {}

    /** Register the API's routes. */
    public function routes(Router $router): void
    {
        $base = '/api/' . self::VERSION;
        $router->get($base, [$this, 'index']);
        $router->get("$base/me", $this->guarded(fn(): array => ['player' => ['user_id' => $this->caller['user_id'] ?? 0,
            'username' => $this->caller['username'] ?? '']] + $this->game->apiState($this->caller['user_id'] ?? 0)));
        $router->get("$base/round", $this->guarded(function (): array {
            $round = $this->game->rounds()->current();
            return ['round' => $round, 'sections' => $round === null ? [] : $this->game->roundInfo($round['round_id'])];
        }));
        $router->get("$base/rounds", $this->guarded(fn(): array => ['rounds' => $this->game->rounds()->past()]));
        $router->get("$base/rounds/{id}/results", $this->guarded(fn(string $id): array =>
            ['round' => $this->namedRound(self::id($id)), 'results' => $this->game->rounds()->results(self::id($id), 1000)]));
        $router->get("$base/rounds/{id}/hall-of-fame", $this->guarded(fn(string $id): array =>
            ['round' => $this->namedRound(self::id($id)), 'hall_of_fame' => $this->game->rounds()->hallOfFame(self::id($id))]));
        $router->get("$base/rankings", $this->guarded(fn(): array => ['rankings' => $this->currentRound(
            fn(int $r): array => $this->game->rankings($r, 500, (string)($_GET['sort'] ?? ''))),
            'fallen' => $this->currentRound(fn(int $r): array => $this->game->fallen($r))]));
        $router->get("$base/news", $this->guarded(fn(): array => ['news' => $this->currentRound(
            fn(int $r): array => $this->game->news()->feed($r, 100))]));
        $router->get("$base/actions", $this->guarded(fn(): array => ['actions' => array_map(
            static fn(array $a): array => $a['params'], $this->game->apiActions())]));
        $router->post("$base/actions/{name}", $this->guarded(fn(string $name): array|ApiAnswer => $this->act($name)));
        if ($this->game->map() !== null) {
            $router->get("$base/map", $this->guarded(fn(): array => $this->map()));
        }
        foreach ($this->game->apiLists() as $name => $list) {
            // a list's name may go on with placeholders (`reports/{turn}`): the values come to the list after the caller and the query
            if (preg_match('#^([a-z][a-z0-9_-]{0,31})(/\{[a-z]+\})*$#', $name, $m) === 1 && !in_array($m[1], self::CORE_READS, true)) {
                $router->get("$base/$name", $this->guarded(fn(string ...$path): array => $list($this->caller['user_id'] ?? 0, $_GET, ...$path)));
            }
        }
    }

    /**
     * GET /api/v1/map (only for a ruleset with a map): the running round's map and, with ?place=<key>, that place with the places
     * next to it. Built by GameMap::read(), the same view the Map page shows, for the caller's own empire.
     * @return array{map:?array<string,mixed>, place:?array<string,mixed>}
     */
    private function map(): array
    {
        $round = $this->game->rounds()->current();
        if ($round === null) {
            return ['map' => null, 'place' => null];
        }
        return $this->game->map()?->read($round['round_id'], $this->game->mapSubject($this->caller['user_id'] ?? 0),
            (string)($_GET['place'] ?? '')) ?? ['map' => null, 'place' => null];
    }

    /** GET /api/v1: what the API is; needs no token. */
    public function index(): string
    {
        return $this->send(200, ['api' => self::VERSION, 'enabled' => $this->enabled(),
            'auth' => 'Authorization: Bearer <token>. Make a token on your account page (/account/tokens).',
            'per_minute' => $this->perMinute()]);
    }

    /** Answer a path under /api/ that no route matched. */
    public function notFound(int $status): string
    {
        return $this->send($status, ['error' => $status === 405 ? 'not_allowed' : 'not_found',
            'message' => $status === 405 ? 'That address does not take this kind of request.' : 'There is no API call at this address.']);
    }

    // ------------------------------------------------------------------ helpers

    /**
     * Wrap a handler: check the API is on, the token and the rate limit, then send what the handler returns as JSON.
     * @param callable $handler takes the route's placeholder values, returns the answer's fields
     */
    private function guarded(callable $handler): callable
    {
        return function (string ...$args) use ($handler): string {
            if (!$this->enabled()) {
                return $this->send(404, ['error' => 'api_off', 'message' => 'The API is turned off on this server.']);
            }
            $header = (string)($_SERVER['HTTP_AUTHORIZATION'] ?? $_SERVER['REDIRECT_HTTP_AUTHORIZATION'] ?? '');
            $token = preg_match('/^Bearer\s+(\S+)$/i', trim($header), $m) === 1 ? $m[1] : '';
            $this->caller = $this->tokens->authenticate($token);
            if ($this->caller === null) {
                header('WWW-Authenticate: Bearer');
                return $this->send(401, ['error' => 'bad_token', 'message' => 'Send a valid token in the header Authorization: Bearer <token>.']);
            }
            $bucket = 'api:' . $this->caller['token_id'];
            if (!$this->limiter->allowed($bucket, $this->perMinute(), 60)) {
                header('Retry-After: ' . (60 - time() % 60));
                return $this->send(429, ['error' => 'rate_limited', 'message' => 'Too many calls. Wait a minute and try again.']);
            }
            $used = $this->limiter->hit($bucket, 60);
            header('X-RateLimit-Limit: ' . $this->perMinute());
            header('X-RateLimit-Remaining: ' . max(0, $this->perMinute() - $used));
            try {
                $answer = $handler(...$args);
                if ($answer instanceof ApiAnswer) {
                    if ($answer->replayed) {
                        header('Idempotent-Replayed: true');
                    }
                    return $this->send($answer->status, $answer->data);
                }
                return $this->send(200, $answer);
            } catch (GameError $e) {
                return $this->send(self::status($e), $this->refusal($e));
            }
        };
    }

    /** The HTTP status for a refusal. */
    private static function status(GameError $e): int
    {
        return match ($e->key) {
            'no_such_round' => 404,
            'in_progress' => 409,
            default => 422,
        };
    }

    /** @return array{error:string, message:string} */
    private function refusal(GameError $e): array
    {
        return ['error' => $e->key, 'message' => $this->lang->t('error.' . $e->key, $e->params)];
    }

    /**
     * POST /api/v1/actions/{name}, run once per Idempotency-Key when the client sends one: a repeat gets the first
     * answer (marked with Idempotent-Replayed: true), or in_progress while the first still runs.
     * @return array<string,mixed>|ApiAnswer
     */
    private function act(string $name): array|ApiAnswer
    {
        $key = $_SERVER['HTTP_IDEMPOTENCY_KEY'] ?? null;
        if ($key === null || $this->idempotency === null) {
            return $this->run($name);
        }
        if (!is_string($key) || preg_match(ApiIdempotency::KEY_PATTERN, $key) !== 1) {
            throw new GameError('bad_param', ['param' => ApiIdempotency::HEADER]);
        }
        $token = (int)($this->caller['token_id'] ?? 0);
        $earlier = $this->idempotency->claim($token, $key, $name);
        if ($earlier !== null) {
            if ($earlier['action'] !== $name) {
                throw new GameError('key_reused', ['action' => $earlier['action']]);
            }
            if ($earlier['status'] === null) {
                throw new GameError('in_progress');
            }
            return new ApiAnswer($earlier['status'], $earlier['body'] ?? [], true);
        }
        try {
            $result = $this->run($name);
        } catch (GameError $e) {
            $this->idempotency->finish($token, $key, self::status($e), $this->refusal($e));
            throw $e;
        } catch (\Throwable $e) {
            $this->idempotency->release($token, $key);
            throw $e;
        }
        $this->idempotency->finish($token, $key, 200, $result);
        return $result;
    }

    /** Run an action with the request's JSON object of parameters. @return array<string,mixed> */
    private function run(string $name): array
    {
        $actions = $this->game->apiActions();
        if (!isset($actions[$name])) {
            throw new GameError('no_action', ['param' => $name]);
        }
        $body = (string)file_get_contents('php://input');
        $params = $body === '' ? [] : json_decode($body, true);
        if (!is_array($params) || ($params !== [] && array_is_list($params))) {
            throw new GameError('bad_json');
        }
        $result = ($actions[$name]['run'])($this->caller['user_id'] ?? 0, $params);
        return is_array($result) ? $result : ['result' => $result];
    }

    /**
     * A round by its id, as the results and the Hall of Fame name it: `round_id`, `name` and `number` (its place among the
     * rounds of its ruleset); null when there is no such round.
     * @return array{round_id:int, name:string, number:int}|null
     */
    private function namedRound(int $id): ?array
    {
        $round = $this->game->rounds()->details($id);
        return $round === null ? null : ['round_id' => $round['round_id'], 'name' => $round['name'], 'number' => $round['number']];
    }

    /** @param callable(int):array<mixed> $read @return array<mixed> */
    private function currentRound(callable $read): array
    {
        $round = $this->game->rounds()->current() ?? throw new GameError('no_round');
        return $read($round['round_id']);
    }

    private static function id(string $id): int
    {
        if (preg_match('/^\d{1,9}$/', $id) !== 1) {
            throw new GameError('no_such_round');
        }
        return (int)$id;
    }

    private function enabled(): bool
    {
        return (bool)($this->config['api']['enabled'] ?? true);
    }

    private function perMinute(): int
    {
        return max(1, (int)($this->config['api']['per_minute'] ?? 60));
    }

    /** Print $data as the JSON answer. @param array<string,mixed> $data @return string nothing more to print */
    private function send(int $status, array $data): string
    {
        http_response_code($status);
        header('Content-Type: application/json; charset=utf-8');
        header('Cache-Control: no-store');
        echo json_encode($data, JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE | JSON_PRESERVE_ZERO_FRACTION);
        return '';
    }
}
