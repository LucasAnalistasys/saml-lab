<?php

namespace App\Http\Controllers;

use App\Models\User;
use App\Services\SamlService;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Str;

class SamlController extends Controller
{
    public function login(SamlService $saml): RedirectResponse
    {
        return redirect()->away($saml->loginUrl($saml->issueState()));
    }

    public function callback(Request $request, SamlService $saml): RedirectResponse
    {
        $payload = $saml->pull((string) $request->query('code', ''));
        $expected = $request->session()->get(SamlService::STATE_KEY);
        $state = is_array($payload) ? $payload['state'] : '';
        if (
            $payload === null
            || ! is_string($expected)
            || strlen($expected) !== strlen($state)
            || ! hash_equals($expected, $state)
        ) {
            abort(403);
        }

        $attributes = $payload['attributes'];
        $email = $this->first($attributes, 'email');
        if ($email === null) {
            abort(422, 'O IdP não devolveu o atributo email.');
        }

        $name = trim(implode(' ', array_filter([
            $this->first($attributes, 'firstName'),
            $this->first($attributes, 'lastName'),
        ])));

        $user = User::query()->firstOrCreate(
            ['email' => $email],
            [
                'name' => $name !== '' ? $name : $email,
                'password' => Str::password(32),
            ],
        );

        Auth::login($user);
        $request->session()->regenerate();
        $request->session()->forget(SamlService::STATE_KEY);

        return redirect('/');
    }

    public function logout(Request $request, SamlService $saml): RedirectResponse
    {
        Auth::logout();
        $request->session()->invalidate();
        $request->session()->regenerateToken();

        return redirect()->away($saml->logoutUrl());
    }

    public function me(): JsonResponse
    {
        $user = Auth::user();
        if ($user === null) {
            abort(401);
        }

        return response()->json([
            'id' => $user->getAuthIdentifier(),
            'name' => $user->name,
            'email' => $user->email,
        ]);
    }

    /**
     * @param  array<string, list<string>>  $attributes
     */
    private function first(array $attributes, string $name): ?string
    {
        $value = $attributes[$name][0] ?? null;

        return is_string($value) && $value !== '' ? $value : null;
    }
}
