<?php

namespace App\Http\Middleware;

use Closure;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Log;

/**
 * Blocks automated signups on the register endpoint.
 *
 * Checks, in order:
 *  1. Honeypot  — hidden "website" field must be empty (bots fill every field).
 *  2. Timing    — form must have been open at least 3 seconds ("form_started_at", ms epoch).
 *  3. Name      — rejects random-case strings like "mPV4VifTGI" / "heYUcnqBqUyUbIuwC"
 *                 (the exact pattern of the 886 bot accounts). Real single names
 *                 like "Aisha" or "Ahmed" still pass.
 *  4. Email     — rejects Gmail addresses padded with dots ("y.el.alubu.na.x69@gmail.com").
 *  5. Turnstile — Cloudflare CAPTCHA token, ONLY enforced when TURNSTILE_SECRET is set in .env.
 *
 * Blocked attempts are logged (reason + IP only — no passwords).
 */
class BlockSignupBots
{
    public function handle(Request $request, Closure $next)
    {
        // 1. Honeypot
        if (filled($request->input('website'))) {
            return $this->block($request, 'honeypot');
        }

        // 2. Timing — direct API posts from scripts don't send this field at all
        $started = (int) $request->input('form_started_at', 0);
        $elapsedMs = (int) round(microtime(true) * 1000) - $started;
        if ($started <= 0 || $elapsedMs < 3000 || $elapsedMs > 6 * 60 * 60 * 1000) {
            return $this->block($request, 'timing');
        }

        // 3. Random-looking name
        if ($this->looksRandom((string) $request->input('name', ''))) {
            return $this->block($request, 'random_name');
        }

        // 4. Dot-padded Gmail
        $email = strtolower(trim((string) $request->input('email', '')));
        if (preg_match('/^([^@]+)@(gmail|googlemail)\.com$/', $email, $m) && substr_count($m[1], '.') >= 3) {
            return $this->block($request, 'dotted_gmail');
        }

        // 5. Cloudflare Turnstile (optional until configured)
        $secret = config('services.turnstile.secret');
        if (!empty($secret)) {
            $token = (string) $request->input('cf_turnstile_token', '');
            if ($token === '' || !$this->turnstileOk($secret, $token, $request->ip())) {
                return $this->block($request, 'captcha', 'Please complete the security check and try again.');
            }
        }

        return $next($request);
    }

    private function looksRandom(string $name): bool
    {
        $name = trim($name);
        if ($name === '' || str_contains($name, ' ')) return false;   // "Ada Obi" is fine
        if (mb_strlen($name) < 6) return false;                       // short single names fine

        // lowercase→uppercase switches inside one word, e.g. "mPV4VifTGI" has several
        preg_match_all('/[a-z][A-Z]/', $name, $m);
        $caseSwitches = count($m[0]);

        $hasDigit = (bool) preg_match('/\d/', $name);
        $upper    = preg_match_all('/[A-Z]/', $name);

        if ($caseSwitches >= 2) return true;                 // heYUcnqBqUyUbIuwC
        if ($hasDigit && preg_match('/[A-Za-z]/', $name)) return true; // K83fq84s1c, rHi91w00u1
        if ($upper >= 4 && mb_strlen($name) <= 12 && $upper < mb_strlen($name)) return true; // HAsiFIRBia
        return false;
    }

    private function turnstileOk(string $secret, string $token, ?string $ip): bool
    {
        try {
            $res = Http::asForm()->timeout(8)->post('https://challenges.cloudflare.com/turnstile/v0/siteverify', [
                'secret'   => $secret,
                'response' => $token,
                'remoteip' => $ip,
            ]);
            return (bool) ($res->json('success') ?? false);
        } catch (\Throwable $e) {
            Log::warning('Turnstile verify failed: ' . $e->getMessage());
            return false; // fail closed
        }
    }

    private function block(Request $request, string $reason, string $message = 'We could not create your account. Please check your details and try again.')
    {
        Log::notice('Signup blocked', ['reason' => $reason, 'ip' => $request->ip(), 'email_domain' => substr(strrchr((string) $request->input('email'), '@') ?: '', 1)]);
        return response()->json(['success' => false, 'message' => $message], 422);
    }
}
