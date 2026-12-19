<?php

namespace App\Http\Middleware;

use Closure;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\RateLimiter;
use Symfony\Component\HttpFoundation\Response;

/**
 * Removes the verification code from the request URI used for logs
 * and applies the same public read limit as a document verification link.
 */
class GuardEmployeeVerification
{
    /**
     * @param  Closure(Request): Response  $next
     */
    public function handle(Request $request, Closure $next): Response
    {
        $code = strtolower((string) $request->route('code'));
        $this->redact($request, (string) $request->route('code'));

        if ($this->limited($request, $code)) {
            return response()->view('errors.429', [], 429);
        }

        $response = $next($request);
        $response->headers->set('Referrer-Policy', 'no-referrer');
        $response->headers->set('Cache-Control', 'private, no-store');
        $response->headers->set('X-Robots-Tag', 'noindex, nofollow');

        return $response;
    }

    private function limited(Request $request, string $code): bool
    {
        $max = (int) config('asl.verification.read_per_minute', 30);
        $ipMax = (int) config('asl.verification.read_ip_per_minute', 60);
        $hashKey = 'employee-verification:hash:'.hash('sha256', $code);
        $ipKey = 'employee-verification:ip:'.($request->ip() ?? 'unknown');

        if (RateLimiter::tooManyAttempts($hashKey, $max) || RateLimiter::tooManyAttempts($ipKey, $ipMax)) {
            return true;
        }

        RateLimiter::hit($hashKey, 60);
        RateLimiter::hit($ipKey, 60);

        return false;
    }

    private function redact(Request $request, string $code): void
    {
        if ($code === '') {
            return;
        }

        $path = $request->getPathInfo();
        $uri = $request->getRequestUri();
        $quoted = preg_quote($code, '#');
        $redactedPath = preg_replace('#'.$quoted.'#', '[redacted]', $path, 1) ?? $path;
        $redactedUri = preg_replace('#'.$quoted.'#', '[redacted]', $uri, 1) ?? $uri;

        $this->setRequestProperty($request, 'pathInfo', $redactedPath);
        $this->setRequestProperty($request, 'requestUri', $redactedUri);
    }

    private function setRequestProperty(Request $request, string $property, string $value): void
    {
        $reflection = new \ReflectionProperty($request, $property);
        $reflection->setValue($request, $value);
    }
}
