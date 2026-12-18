<?php

use App\Models\User;
use App\Services\ExceptionReportService;
use App\Support\FriendlyErrorMessages;
use Illuminate\Auth\Access\AuthorizationException;
use Illuminate\Auth\AuthenticationException;
use Illuminate\Database\Eloquent\ModelNotFoundException;
use Illuminate\Foundation\Application;
use Illuminate\Foundation\Configuration\Exceptions;
use Illuminate\Foundation\Configuration\Middleware;
use Illuminate\Http\Request;
use Illuminate\Session\TokenMismatchException;
use Illuminate\Validation\ValidationException;
use Symfony\Component\HttpKernel\Exception\HttpExceptionInterface;

return Application::configure(basePath: dirname(__DIR__))
    ->withRouting(
        web: __DIR__.'/../routes/web.php',
        api: __DIR__.'/../routes/api.php',
        commands: __DIR__.'/../routes/console.php',
        health: '/up',
    )
    ->withMiddleware(function (Middleware $middleware): void {
        // Aplicar middleware para garantir que apenas users com agent podem aceder
        $middleware->append(\App\Http\Middleware\RewriteBookingPublicHost::class);

        $middleware->alias([
            'has.agent' => \App\Http\Middleware\EnsureUserHasAgent::class,
            'set.current.store' => \App\Http\Middleware\SetCurrentStore::class,
            'cash.register.open' => \App\Http\Middleware\EnsureCashRegisterOpen::class,
            'backoffice.access' => \App\Http\Middleware\EnsureBackofficeAccess::class,
            'crm.unlocked' => \App\Http\Middleware\EnsureCrmUnlocked::class,
            'log.page.view' => \App\Http\Middleware\LogUserPageView::class,
            'super.admin' => \App\Http\Middleware\EnsureSuperAdmin::class,
            'booking' => \App\Http\Middleware\BookingContext::class,
            'booking.locale' => \App\Http\Middleware\SetBookingLocale::class,
            'booking.client' => \App\Http\Middleware\EnsureUserIsBookingClient::class,
            'api.booking.store' => \App\Http\Middleware\ResolveApiBookingStore::class,
        ]);

        $middleware->redirectGuestsTo(function (Request $request) {
            if (preg_match('#^booking/([^/]+)/conta#', $request->path(), $m)) {
                return route('booking.index', [
                    'store' => $m[1],
                    'open_auth' => '1',
                ]);
            }

            // «Sair» com a sessão já expirada: volta ao início do booking, não ao login do CRM.
            if (preg_match('#^booking/([^/]+)/sair$#', $request->path(), $m)) {
                return route('booking.index', ['store' => $m[1]]);
            }

            return route('login');
        });

        $middleware->redirectUsersTo(function (Request $request) {
            $user = $request->user();
            if ($user instanceof User && $user->isPrestador()) {
                return route('agenda.index');
            }
            if ($user instanceof User && $user->isBookingClient()) {
                return route('booking.index', [
                    'store' => $user->bookingPublicHomeStoreSlug(),
                ]);
            }
            if ($user instanceof User && $user->isSuperAdmin()) {
                return route('super-admin.dashboard');
            }

            return route('dashboard');
        });

        $middleware->validateCsrfTokens(except: [
            'stripe/webhook',
        ]);
    })
    ->withExceptions(function (Exceptions $exceptions): void {
        // API da app móvel: erros sempre em JSON, mesmo sem cabeçalho Accept.
        $exceptions->shouldRenderJsonWhen(
            fn (Request $request, Throwable $e): bool => $request->is('api/*') || $request->expectsJson()
        );

        $exceptions->reportable(function (Throwable $e): void {
            app(ExceptionReportService::class)->report($e);
        });

        $exceptions->render(function (TokenMismatchException $e, Request $request) {
            $message = FriendlyErrorMessages::CSRF_SESSION_EXPIRED;

            if ($request->expectsJson()) {
                return response()->json(['message' => $message], 419);
            }

            return redirect()
                ->back()
                ->withInput($request->except('_token'))
                ->withErrors(['_token' => $message]);
        });

        $exceptions->render(function (Throwable $e, Request $request) {
            if (config('app.debug')) {
                return null;
            }

            if ($e instanceof ValidationException
                || $e instanceof AuthenticationException
                || $e instanceof AuthorizationException
                || $e instanceof ModelNotFoundException) {
                return null;
            }

            if ($e instanceof HttpExceptionInterface && $e->getStatusCode() < 500) {
                return null;
            }

            if ($request->expectsJson() || $request->is('api/*')) {
                return response()->json([
                    'message' => config('errors.user_message'),
                    'reference' => ExceptionReportService::currentReference(),
                ], $e instanceof HttpExceptionInterface ? $e->getStatusCode() : 500);
            }

            return null;
        });
    })->create();
