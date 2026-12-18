<?php

namespace App\Support;

use App\Http\Middleware\SetCurrentStore;
use App\Models\Store;
use App\Models\User;
use Illuminate\Http\Request;
use Illuminate\Support\Collection;

/**
 * Preferência de loja operacional (cookie + sessão).
 * Usada na agenda / dashboards / relatórios; não amarra catálogo nem definições.
 */
final class StoreContextPreference
{
    public const COOKIE_NAME = 'crm_store_context';

    /**
     * Escolha do filtro «Todas / loja» dos dashboards e relatórios, à parte da loja da agenda: só muda quando se
     * escolhe no seletor dessas páginas (?loja=), não quando a agenda muda de loja (ex.: abrir uma marcação de outra loja).
     */
    public const FILTER_COOKIE_NAME = 'crm_store_filter';

    public const FILTER_SESSION_KEY = 'store_filter';

    /** 1 ano */
    public const COOKIE_MINUTES = 525600;

    public const QUERY_STORE = 'loja';

    public const SCOPE_ALL = 'todas';

    /**
     * Resolve uma loja concreta acessível (nunca "todas").
     * Ordem: query ?loja=ID → cookie → sessão → home.
     */
    public static function resolveStoreId(User $user, Request $request): int
    {
        $accessible = $user->accessibleStores();
        $ids = $accessible->pluck('id')->map(fn ($id) => (int) $id)->all();
        if ($ids === []) {
            abort(503, 'A sua conta não está associada a uma loja. Contacte o administrador.');
        }

        $fromQuery = self::parseStoreIdParam($request->query(self::QUERY_STORE));
        if ($fromQuery !== null && in_array($fromQuery, $ids, true)) {
            return $fromQuery;
        }

        $fromCookie = self::readCookie($request);
        if ($fromCookie !== null && in_array($fromCookie, $ids, true)) {
            return $fromCookie;
        }

        $sessionId = $request->session()->get(SetCurrentStore::SESSION_KEY);
        $sessionId = is_numeric($sessionId) ? (int) $sessionId : null;
        if ($sessionId !== null && in_array($sessionId, $ids, true)) {
            return $sessionId;
        }

        $home = $user->agent?->store_id;
        if ($home !== null && in_array((int) $home, $ids, true)) {
            return (int) $home;
        }

        return $ids[0];
    }

    /**
     * Para páginas com opção "Todas": devolve store_id ou null (= todas).
     * Query ?loja=todas → null; ?loja=ID → ID; cookie "todas" → null; senão loja concreta.
     *
     * @return array{store_id: ?int, scope: 'loja'|'todas', store_ids: list<int>}
     */
    public static function resolveFilter(User $user, Request $request, bool $allowAll = true): array
    {
        $accessible = $user->accessibleStores();
        $ids = $accessible->pluck('id')->map(fn ($id) => (int) $id)->values()->all();
        if ($ids === []) {
            abort(503, 'A sua conta não está associada a uma loja. Contacte o administrador.');
        }

        $all = ['store_id' => null, 'scope' => self::SCOPE_ALL, 'store_ids' => $ids];
        $raw = $request->query(self::QUERY_STORE);
        if ($allowAll && self::isAllScopeParam($raw)) {
            return $all;
        }

        // Sem ?loja: a última escolha feita no seletor destas páginas (sessão, depois cookie).
        if ($raw === null || $raw === '') {
            $saved = self::savedFilter($request);
            if ($saved === self::SCOPE_ALL && $allowAll) {
                return $all;
            }
            if (is_int($saved) && in_array($saved, $ids, true)) {
                return ['store_id' => $saved, 'scope' => 'loja', 'store_ids' => [$saved]];
            }
            // Ainda sem escolha guardada (antes desta preferência): «todas» no cookie antigo.
            if ($saved === null && $allowAll && self::cookieIsAll($request)) {
                return $all;
            }
        }

        $storeId = self::resolveStoreId($user, $request);

        return [
            'store_id' => $storeId,
            'scope' => 'loja',
            'store_ids' => [$storeId],
        ];
    }

    /**
     * Equipa: por defeito todas; ?loja=ID filtra.
     *
     * @return array{store_id: ?int, scope: 'loja'|'todas', store_ids: list<int>}
     */
    public static function resolveEquipaFilter(User $user, Request $request): array
    {
        $accessible = $user->accessibleStores();
        $ids = $accessible->pluck('id')->map(fn ($id) => (int) $id)->values()->all();
        if ($ids === []) {
            abort(503, 'A sua conta não está associada a uma loja. Contacte o administrador.');
        }

        $raw = $request->query(self::QUERY_STORE);
        if ($raw === null || $raw === '') {
            return [
                'store_id' => null,
                'scope' => self::SCOPE_ALL,
                'store_ids' => $ids,
            ];
        }

        return self::resolveFilter($user, $request, true);
    }

    /**
     * Guarda a escolha do seletor dos dashboards/relatórios, só quando veio no pedido (?loja=).
     * Escolher uma loja concreta aí também passa a ser a loja da agenda (como antes); «Todas» não mexe na agenda.
     *
     * @param  array{store_id: ?int, scope: string, store_ids: list<int>}  $filter
     */
    public static function rememberFilter(Request $request, array $filter): void
    {
        $raw = $request->query(self::QUERY_STORE);
        if ($raw === null || $raw === '') {
            return;
        }
        $value = $filter['store_id'] === null ? self::SCOPE_ALL : (string) $filter['store_id'];
        $request->session()->put(self::FILTER_SESSION_KEY, $value);
        cookie()->queue(cookie(self::FILTER_COOKIE_NAME, $value, self::COOKIE_MINUTES, '/', null, null, false, false, 'lax'));
        if ($filter['store_id'] !== null) {
            self::persist($request, (int) $filter['store_id']);
        }
    }

    /** 'todas', id da loja, ou null se ainda não houve escolha. */
    private static function savedFilter(Request $request): string|int|null
    {
        $raw = $request->hasSession() ? $request->session()->get(self::FILTER_SESSION_KEY) : null;
        $raw ??= $request->cookie(self::FILTER_COOKIE_NAME);
        if (self::isAllScopeParam($raw)) {
            return self::SCOPE_ALL;
        }

        return self::parseStoreIdParam($raw);
    }

    public static function persist(Request $request, int $storeId): void
    {
        $request->session()->put(SetCurrentStore::SESSION_KEY, $storeId);
        self::queueCookie((string) $storeId);
    }

    /** Persiste preferência "todas as lojas" no cookie (mantém a sessão na loja activa para mutações). */
    public static function persistAll(Request $request): void
    {
        self::queueCookie(self::SCOPE_ALL);
    }

    public static function readCookie(Request $request): ?int
    {
        return self::parseStoreIdParam($request->cookie(self::COOKIE_NAME));
    }

    public static function cookieIsAll(Request $request): bool
    {
        return self::isAllScopeParam($request->cookie(self::COOKIE_NAME));
    }

    public static function isAllScopeParam(mixed $raw): bool
    {
        return is_string($raw) && strtolower(trim($raw)) === self::SCOPE_ALL;
    }

    public static function parseStoreIdParam(mixed $raw): ?int
    {
        if ($raw === null || $raw === '' || ! is_numeric($raw)) {
            return null;
        }

        $id = (int) $raw;

        return $id > 0 ? $id : null;
    }

    private static function queueCookie(string $value): void
    {
        cookie()->queue(cookie(
            self::COOKIE_NAME,
            $value,
            self::COOKIE_MINUTES,
            '/',
            null,
            null,
            false,
            false,
            'lax'
        ));
    }

    /**
     * @return Collection<int, Store>
     */
    public static function selectableStores(User $user): Collection
    {
        return $user->accessibleStores();
    }

    public static function canChooseStore(User $user): bool
    {
        return $user->canSwitchStore();
    }
}
