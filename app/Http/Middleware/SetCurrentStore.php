<?php

namespace App\Http\Middleware;

use App\Models\CrmSetting;
use App\Models\Store;
use App\Models\User;
use App\Services\CashRegisterService;
use App\Support\CrmPrivacyLock;
use App\Support\CurrentStore;
use App\Support\StoreContextPreference;
use Closure;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\View;
use Symfony\Component\HttpFoundation\Response;

class SetCurrentStore
{
    public const SESSION_KEY = 'current_store_id';

    /**
     * Loja do registo resolvido no route binding quando é de outra loja acessível ({@see \App\Models\Concerns\BelongsToStore}).
     * O pedido corre nessa loja; a sessão e o cookie só mudam nas páginas de {@see self::PERSIST_BINDING_STORE_ROUTES}.
     */
    public const BINDING_STORE_ATTR = 'binding_store_id';

    /** Páginas completas em que faz sentido ficar na loja da marcação (os pedidos seguintes já não têm o binding). */
    private const PERSIST_BINDING_STORE_ROUTES = [
        'agenda.checkout',
        'agenda.deposit.show',
    ];

    public function __construct(
        private readonly CurrentStore $currentStore,
        private readonly CashRegisterService $cashRegisterService,
    ) {}

    /**
     * Resolve a loja activa (cookie → sessão → home), sem depender de {@see CurrentStore}.
     * Usado também no route model binding: `SubstituteBindings` corre antes deste middleware.
     */
    public static function resolveActiveStore(User $user, Request $request): Store
    {
        $user->loadMissing(['agent.store']);

        $accessible = $user->accessibleStores();
        $accessibleIds = $accessible->pluck('id')->map(fn ($id) => (int) $id)->all();

        $homeStore = $user->agent?->store;
        if ($homeStore === null) {
            $homeStore = $accessible->first();
        }
        if ($homeStore === null || $accessibleIds === []) {
            abort(503, 'A sua conta não está associada a uma loja. Contacte o administrador.');
        }

        // Posto bloqueado: fica na loja onde foi bloqueado. Ignora ?loja= e o cookie, senão bastava abrir um link
        // de outra loja (sem bloqueio ligado) para sair do modo posto.
        if ($request->hasSession() && $request->session()->get(CrmPrivacyLock::SESSION_LOCKED_KEY)) {
            $lockedId = $request->session()->get(self::SESSION_KEY);
            $lockedId = is_numeric($lockedId) ? (int) $lockedId : null;
            if ($lockedId !== null && in_array($lockedId, $accessibleIds, true) && CrmSetting::privacyLockEnabled($lockedId)) {
                return $accessible->firstWhere('id', $lockedId) ?? $homeStore;
            }
        }

        $fromQuery = StoreContextPreference::parseStoreIdParam(
            $request->query(StoreContextPreference::QUERY_STORE)
        );
        if ($fromQuery !== null && in_array($fromQuery, $accessibleIds, true)) {
            return $accessible->firstWhere('id', $fromQuery) ?? $homeStore;
        }

        $cookieId = StoreContextPreference::readCookie($request);
        if ($cookieId !== null && in_array($cookieId, $accessibleIds, true)) {
            return $accessible->firstWhere('id', $cookieId) ?? $homeStore;
        }

        $sessionId = $request->session()->get(self::SESSION_KEY);
        $sessionId = is_numeric($sessionId) ? (int) $sessionId : null;
        if ($sessionId !== null && in_array($sessionId, $accessibleIds, true)) {
            return $accessible->firstWhere('id', $sessionId) ?? $homeStore;
        }

        return $homeStore;
    }

    /**
     * Resolve a loja activa, valida acesso e regista {@see CurrentStore}.
     *
     * @param  \Closure(\Illuminate\Http\Request): (\Symfony\Component\HttpFoundation\Response)  $next
     */
    public function handle(Request $request, Closure $next): Response
    {
        $user = $request->user() ?? auth()->user();
        if (! $user instanceof User) {
            return $next($request);
        }

        $resolved = self::resolveActiveStore($user, $request);

        $bindingStoreId = $request->attributes->get(self::BINDING_STORE_ATTR);
        if (is_int($bindingStoreId) && $bindingStoreId !== (int) $resolved->id) {
            $bindingStore = $user->accessibleStores()->firstWhere('id', $bindingStoreId);
            if ($bindingStore !== null) {
                $routeName = (string) ($request->route()?->getName() ?? '');
                if (! in_array($routeName, self::PERSIST_BINDING_STORE_ROUTES, true)) {
                    return $this->continueInStore($request, $next, $user, $bindingStore);
                }
                $resolved = $bindingStore;
            }
        }

        $sessionId = $request->session()->get(self::SESSION_KEY);
        $sessionId = is_numeric($sessionId) ? (int) $sessionId : null;

        if ((int) $resolved->id !== $sessionId) {
            $request->session()->put(self::SESSION_KEY, $resolved->id);
        }

        $queryStore = $request->query(StoreContextPreference::QUERY_STORE);
        $wantsAll = StoreContextPreference::isAllScopeParam($queryStore)
            || (($queryStore === null || $queryStore === '') && StoreContextPreference::cookieIsAll($request));

        if ($wantsAll) {
            StoreContextPreference::persistAll($request);
        } else {
            $cookieId = StoreContextPreference::readCookie($request);
            if ($cookieId !== (int) $resolved->id) {
                StoreContextPreference::persist($request, (int) $resolved->id);
            }
        }

        return $this->continueInStore($request, $next, $user, $resolved);
    }

    /**
     * Regista a loja do pedido e partilha o contexto com as views.
     *
     * @param  \Closure(\Illuminate\Http\Request): (\Symfony\Component\HttpFoundation\Response)  $next
     */
    private function continueInStore(Request $request, Closure $next, User $user, Store $resolved): Response
    {
        $this->currentStore->set($resolved);

        $user->loadMissing(['agent.store']);
        $accessible = $user->accessibleStores();

        View::share('activeStore', $resolved);
        View::share('selectableStores', $accessible);
        View::share('canChooseStoreContext', StoreContextPreference::canChooseStore($user));

        $cashRegisterSession = null;
        $cashRegisterCanManage = false;
        if ($this->cashRegisterService->userCanManageCashRegister($user)) {
            $cashRegisterCanManage = true;
            $cashRegisterSession = $this->cashRegisterService->getOpenSession((int) $resolved->id);
        }
        View::share('cashRegisterSession', $cashRegisterSession);
        View::share('cashRegisterCanManage', $cashRegisterCanManage);

        return $next($request);
    }
}
