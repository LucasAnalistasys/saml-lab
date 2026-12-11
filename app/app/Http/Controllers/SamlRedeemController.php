<?php

namespace App\Http\Controllers;

use App\Services\SamlRedeemOutcome;
use App\Services\SamlService;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Validator;

class SamlRedeemController extends Controller
{
    public function __invoke(Request $request, SamlService $saml): JsonResponse
    {
        if (! $this->credentialMatches($request)) {
            return response()->json(['message' => 'Nao autorizado.'], 401);
        }

        $validator = Validator::make($request->all(), [
            'code' => ['required', 'string', 'regex:/\A[a-f0-9]{64}\z/'],
            'state' => ['required', 'string', 'regex:/\A[A-Za-z0-9]{32,64}\z/'],
            'client' => ['required', 'string', 'regex:/\A[A-Za-z0-9][A-Za-z0-9_-]{0,63}\z/'],
        ]);
        if ($validator->fails()) {
            return response()->json([
                'message' => 'Parametros invalidos.',
                'errors' => $validator->errors(),
            ], 422);
        }

        $client = $validator->validated()['client'];
        $configuredClient = config('saml.redeem_client');
        if (
            ! is_string($configuredClient)
            || $configuredClient === ''
            || ! hash_equals($configuredClient, $client)
        ) {
            return response()->json(['error' => 'client_rejected'], 422);
        }

        $outcome = $saml->redeem(
            $validator->validated()['code'],
            $validator->validated()['state'],
            $client,
        );

        if ($outcome->successful()) {
            return response()->json(['attributes' => $outcome->attributes]);
        }

        $status = match ($outcome->status) {
            SamlRedeemOutcome::NOT_FOUND, SamlRedeemOutcome::EXPIRED => 404,
            default => 409,
        };

        return response()->json(['error' => $outcome->status], $status);
    }

    private function credentialMatches(Request $request): bool
    {
        $configured = config('saml.redeem_secret');
        $provided = $request->bearerToken();
        if (
            ! is_string($configured)
            || $configured === ''
            || ! is_string($provided)
            || $provided === ''
        ) {
            return false;
        }

        return hash_equals($configured, $provided);
    }
}
