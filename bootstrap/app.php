<?php

use Illuminate\Foundation\Application;
use Illuminate\Foundation\Configuration\Exceptions;
use Illuminate\Foundation\Configuration\Middleware;
use Illuminate\Http\Request;

return Application::configure(basePath: dirname(__DIR__))
    ->withRouting(
        web: __DIR__.'/../routes/web.php',
        commands: __DIR__.'/../routes/console.php',
        health: '/up',
    )
    ->withMiddleware(function (Middleware $middleware) {
        // Behind the Cloudflare Tunnel, cloudflared is the only thing that
        // can ever reach this app (no ports are published to the host), so
        // trusting every hop that gets this far is safe and lets Laravel
        // see the real client IP from X-Forwarded-For instead of
        // cloudflared's internal docker address.
        //
        // Only the client IP and scheme are trusted. The other forwarded
        // headers (host, port, prefix) can be set by the visitor and are
        // not needed: the tunnel already sends the right Host header.
        $middleware->trustProxies(
            at: '*',
            headers: Request::HEADER_X_FORWARDED_FOR | Request::HEADER_X_FORWARDED_PROTO,
        );
    })
    ->withExceptions(function (Exceptions $exceptions) {
        //
    })->create();
