<?php

namespace App\Http\Controllers\Api\V1;

use App\Http\Controllers\Controller;
use App\Models\User;
use Illuminate\Http\Request;
use Illuminate\Http\JsonResponse;
use Illuminate\Support\Facades\Hash;
use Illuminate\Support\Facades\Auth;
use Illuminate\Validation\ValidationException;

class AuthController extends Controller
{
    /**
     * User Login API Endpoint
     * Supports: ADMIN, CAISSIER, MAGASINIER
     */
    public function login(Request $request): JsonResponse
    {
        // 1. Validation dyal Input
        $credentials = $request->validate([
            'email'    => ['required', 'email'],
            'password' => ['required', 'string'],
        ]);

        // 2. Vérification dyal User & Password
        $user = User::where('email', $credentials['email'])->first();

        if (! $user || ! Hash::check($credentials['password'], $user->password)) {
            return response()->json([
                'status'  => 'error',
                'message' => 'Les identifiants sont incorrects.',
            ], 401);
        }

        // Block CLIENT-only accounts from accessing the staff Admin/POS interface
        if ($user->hasRole('CLIENT') && ! $user->hasAnyRole(['ADMIN', 'CAISSIER', 'MAGASINIER'])) {
            return response()->json([
                'status'  => 'error',
                'message' => 'Cet espace est réservé au personnel. Veuillez vous connecter depuis la boutique client.',
            ], 403);
        }

        // 3. Delete old tokens (Optionnel: Max 1 active session per user)
        $user->tokens()->delete();

        // 4. Generate Sanctum Token
        // Token name incorporates user role for clarity
        $roleName = $user->getRoleNames()->first() ?? 'USER';
        $token = $user->createToken("auth_token_{$roleName}")->plainTextToken;

        // 5. Response payload with User details, Roles & Token
        $user->load('store:id,name,code,address');

        return response()->json([
            'status'  => 'success',
            'message' => 'Connexion réussie',
            'data'    => [
                'user' => [
                    'id'          => $user->id,
                    'name'        => $user->name,
                    'email'       => $user->email,
                    'store_id'    => $user->store_id,
                    'store'       => $user->store,
                    'roles'       => $user->getRoleNames(), // Spatie helper -> Array d les roles
                    'permissions' => $user->getAllPermissions()->pluck('name'),
                ],
                'token' => $token,
                'token_type' => 'Bearer',
            ]
        ], 200);
    }

    /**
     * Get Current Authenticated User Profile
     */
    public function me(Request $request): JsonResponse
    {
        $user = $request->user();
        $user->load('store:id,name,code,address');

        return response()->json([
            'status' => 'success',
            'data'   => [
                'id'          => $user->id,
                'name'        => $user->name,
                'email'       => $user->email,
                'store_id'    => $user->store_id,
                'store'       => $user->store,
                'roles'       => $user->getRoleNames(),
                'permissions' => $user->getAllPermissions()->pluck('name'),
            ]
        ]);
    }

    /**
     * Change Password for the Current Authenticated User
     * Accessible by all authenticated roles (ADMIN, CAISSIER, MAGASINIER)
     */
    public function changePassword(Request $request): JsonResponse
    {
        $validated = $request->validate([
            'current_password' => ['required', 'string'],
            'new_password'     => ['required', 'string', 'min:6', 'confirmed', 'different:current_password'],
        ], [
            'current_password.required' => 'Le mot de passe actuel est obligatoire.',
            'new_password.required'     => 'Le nouveau mot de passe est obligatoire.',
            'new_password.min'          => 'Le nouveau mot de passe doit contenir au moins 6 caractères.',
            'new_password.confirmed'    => 'La confirmation du nouveau mot de passe ne correspond pas.',
            'new_password.different'    => 'Le nouveau mot de passe doit être différent de l’actuel.',
        ]);

        $user = $request->user();

        if (! Hash::check($validated['current_password'], $user->password)) {
            return response()->json([
                'status'  => 'error',
                'message' => 'Le mot de passe actuel est incorrect.',
            ], 422);
        }

        $user->update([
            'password' => Hash::make($validated['new_password']),
        ]);

        // Revoke any other active tokens while keeping the current session
        $currentTokenId = $request->user()->currentAccessToken()?->id;
        if ($currentTokenId) {
            $user->tokens()->where('id', '!=', $currentTokenId)->delete();
        }

        return response()->json([
            'status'  => 'success',
            'message' => 'Mot de passe modifié avec succès !',
        ], 200);
    }

    /**
     * Logout / Revoke Token
     */
    public function logout(Request $request): JsonResponse
    {
        // Revoke current user token
        $request->user()->currentAccessToken()->delete();

        return response()->json([
            'status'  => 'success',
            'message' => 'Déconnexion réussie',
        ]);
    }
}
