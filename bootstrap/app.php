<?php


use App\Http\Middleware\EnsureActiveAccount;
use App\Http\Middleware\EnsureCustomPermissionAccess;
use App\Http\Middleware\EnsurePasteurizadoraExcentricosCaptureAccess;
use App\Http\Middleware\EnsurePasteurizadoraAccess;
use App\Http\Middleware\EnsureTechnicianAccess;
use App\Http\Middleware\StartWebSession;
use Illuminate\Foundation\Application;
use Illuminate\Foundation\Configuration\Exceptions;
use Illuminate\Foundation\Configuration\Middleware;
use Illuminate\Http\Request;
use Illuminate\Session\Middleware\StartSession;
use Illuminate\Support\Facades\Auth;
use Spatie\Permission\Middleware\PermissionMiddleware;
use Spatie\Permission\Middleware\RoleMiddleware;
use Spatie\Permission\Middleware\RoleOrPermissionMiddleware;
use Symfony\Component\HttpKernel\Exception\HttpExceptionInterface;

return Application::configure(basePath: dirname(__DIR__))
    ->withRouting(
        web: __DIR__.'/../routes/web.php',
        api: __DIR__.'/../routes/api.php',
        commands: __DIR__.'/../routes/console.php',
        health: '/up',
    )
    ->withMiddleware(function (Middleware $middleware): void {
        $middleware->web(
            append: [EnsureActiveAccount::class],
            replace: [StartSession::class => StartWebSession::class],
        );

        $middleware->redirectGuestsTo(fn (Request $request): string => route('login', absolute: false));
        $middleware->redirectUsersTo(function (Request $request): string {
            if ($request->user()?->usesPasteurizadoraExcentricosAccessProfile()) {
                return route('pasteurizadora.analisis-pasteurizadora.excentricos.index', absolute: false);
            }

            return route('dashboard', absolute: false);
        });

        $middleware->alias([
            'role' => RoleMiddleware::class,
            'permission' => PermissionMiddleware::class,
            'role_or_permission' => RoleOrPermissionMiddleware::class,
            'technician.access' => EnsureTechnicianAccess::class,
            'pasteurizadora.access' => EnsurePasteurizadoraAccess::class,
            'pasteurizadora.excentricos.access' => EnsurePasteurizadoraExcentricosCaptureAccess::class,
            'custom.permission.access' => EnsureCustomPermissionAccess::class,
        ]);
    })
    ->withExceptions(function (Exceptions $exceptions): void {
        $exceptions->render(function (HttpExceptionInterface $exception, Request $request) {
            if ($exception->getStatusCode() === 419) {
                $message = 'Tu sesion expiro. Vuelve a iniciar sesion para continuar.';

                if ($request->expectsJson()) {
                    return response()->json([
                        'message' => $message,
                    ], 419);
                }

                if ($request->hasSession()) {
                    Auth::guard('web')->logout();
                    $request->session()->invalidate();
                    $request->session()->regenerateToken();
                }

                return redirect()
                    ->to(route('login', absolute: false))
                    ->with('status', $message);
            }

            if ($exception->getStatusCode() !== 403 || $request->expectsJson()) {
                return null;
            }

            return response()->view('errors.403', [
                'message' => $exception->getMessage(),
            ], 403);
        });
    })->create();
