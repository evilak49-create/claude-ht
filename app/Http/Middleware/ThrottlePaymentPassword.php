<?php

namespace App\Http\Middleware;

use Closure;
use Illuminate\Http\Request;
use Illuminate\Routing\Middleware\ThrottleRequests;
use Symfony\Component\HttpFoundation\Response;

class ThrottlePaymentPassword
{
    public function __construct(private readonly ThrottleRequests $throttle) {}

    public function handle(Request $request, Closure $next): Response
    {
        // The member middleware resolves the account before this route-specific throttle runs.
        return $this->throttle->handle($request, $next, 8, 1, 'member-payment-password:');
    }
}
