<?php

namespace App\Models\Concerns;

use App\Http\Middleware\SetCurrentStore;
use App\Models\Store;
use App\Models\User;
use App\Support\CrmPrivacyLock;
use App\Support\CurrentStore;
use Illuminate\Database\Eloquent\ModelNotFoundException;
use Illuminate\Database\Eloquent\Builder;

trait BelongsToStore
{
    public function scopeForStore(Builder $query, int $storeId): Builder
    {
        return $query->where($this->getTable().'.store_id', $storeId);
    }

    /**
     * Implicit route binding limited to the active backoffice store.
     *
     * `SubstituteBindings` runs before {@see SetCurrentStore}, so {@see CurrentStore}
     * may be empty; replica a resolução da loja com sessão + utilizador autenticado.
     */
    public function resolveRouteBinding($value, $field = null)
    {
        $field = $field ?? $this->getRouteKeyName();
        $storeId = $this->resolveRouteBindingStoreId();

        $model = static::query()
            ->where($field, $value)
            ->forStore($storeId)
            ->first();

        if ($model === null) {
            $model = $this->resolveRouteBindingFromOtherStore($field, $value, $storeId);
        }

        if ($model === null) {
            throw (new ModelNotFoundException)->setModel(static::class, [$value]);
        }

        return $model;
    }

    /**
     * Registo de outra loja a que o utilizador tem acesso (ex.: marcação de outra loja aberta a partir da ficha
     * do cliente ou da página de serviços). O pedido passa a correr nessa loja ({@see SetCurrentStore::BINDING_STORE_ATTR}),
     * sem mudar a loja da sessão. Não se aplica ao booking público nem com o posto bloqueado.
     */
    protected function resolveRouteBindingFromOtherStore(string $field, mixed $value, int $currentStoreId): ?static
    {
        $request = request();
        $user = auth()->user();
        if (! $user instanceof User || $user->isBookingClient()) {
            return null;
        }

        $routeName = (string) ($request->route()?->getName() ?? '');
        if (str_starts_with($routeName, 'booking.')) {
            return null;
        }

        if ($request->hasSession() && $request->session()->get(CrmPrivacyLock::SESSION_LOCKED_KEY)) {
            return null;
        }

        $storeIds = $user->accessibleStores()->pluck('id')
            ->map(fn ($id) => (int) $id)
            ->reject(fn (int $id) => $id === $currentStoreId)
            ->values()
            ->all();
        if ($storeIds === []) {
            return null;
        }

        $model = static::query()
            ->where($field, $value)
            ->whereIn($this->getTable().'.store_id', $storeIds)
            ->first();

        if ($model !== null) {
            $storeId = (int) $model->store_id;
            $request->attributes->set(SetCurrentStore::BINDING_STORE_ATTR, $storeId);

            // Se o middleware de loja já correu neste pedido, alinha já a loja ativa.
            $current = app(CurrentStore::class);
            if ($current->tryId() !== null && $current->tryId() !== $storeId) {
                $store = Store::query()->find($storeId);
                if ($store !== null) {
                    $current->set($store);
                }
            }
        }

        return $model;
    }

    protected function resolveRouteBindingStoreId(): int
    {
        $bound = app(CurrentStore::class)->tryId();
        if ($bound !== null) {
            return $bound;
        }

        $fromRoute = $this->resolveStoreIdFromRouteParameter();
        if ($fromRoute !== null) {
            return $fromRoute;
        }

        $user = auth()->user();
        if ($user instanceof User) {
            if ($user->isBookingClient()) {
                $user->loadMissing('client');
                if ($user->client !== null) {
                    return (int) $user->client->store_id;
                }
            }

            return (int) SetCurrentStore::resolveActiveStore($user, request())->getKey();
        }

        return Store::defaultPublicBookingStoreId();
    }

    /**
     * Loja do segmento `{store}` nas rotas `/booking/{store}/…` (binding corre antes de BookingContext).
     */
    protected function resolveStoreIdFromRouteParameter(): ?int
    {
        $route = request()->route();
        if ($route === null) {
            return null;
        }

        $name = (string) ($route->getName() ?? '');
        if ($name !== '' && ! str_starts_with($name, 'booking.')) {
            return null;
        }

        $store = $route->parameter('store');
        if ($store instanceof Store) {
            return (int) $store->id;
        }

        $slug = is_string($store) || is_numeric($store) ? trim((string) $store) : '';
        if ($slug === '') {
            return null;
        }

        $id = Store::query()->where('slug', $slug)->value('id');

        return $id !== null ? (int) $id : null;
    }
}
