<?php

use Illuminate\Foundation\Application;
use Illuminate\Foundation\Configuration\Exceptions;
use Illuminate\Foundation\Configuration\Middleware;

return Application::configure(basePath: dirname(__DIR__))
    ->withRouting(
        web: __DIR__.'/../routes/web.php',
        commands: __DIR__.'/../routes/console.php',
        health: '/up',
    )
    ->withMiddleware(function (Middleware $middleware) {
        $middleware->alias([
            'active'       => \App\Http\Middleware\EnsureUserIsActive::class,
            'role'         => \Spatie\Permission\Middleware\RoleMiddleware::class,
            'permission'   => \Spatie\Permission\Middleware\PermissionMiddleware::class,
            'role_or_permission' => \Spatie\Permission\Middleware\RoleOrPermissionMiddleware::class,
        ]);

        // Production (ungasan-medical.wirasa-solutions.com) lewat reverse proxy:
        // Cloudflare -> Nginx (port 80/443, vhost domain) -> proxy_pass ke
        // Nginx lama di 127.0.0.1:8080 (vhost emr-klinik, tidak disentuh --
        // lihat domain.sh). Tanpa trustProxies ini, Laravel mengira SETIAP
        // request datang dari 127.0.0.1 lewat HTTP biasa (loncatan proxy
        // internal), bukan dari IP pengunjung asli lewat HTTPS -- akibatnya
        // request()->ip() di audit log salah catat 127.0.0.1, dan deteksi
        // HTTPS (url()->secure(), redirect paksa HTTPS) bisa salah/muter
        // terus. Cuma percaya proxy di loopback (mesin sendiri) -- vhost
        // domain & vhost lama sama-sama di server yang sama, bukan trust
        // proxy sembarang jaringan luar.
        $middleware->trustProxies(at: ['127.0.0.1', '::1']);
    })
    ->withExceptions(function (Exceptions $exceptions) {
        //
    })->create();
