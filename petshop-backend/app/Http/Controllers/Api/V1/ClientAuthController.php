<?php

namespace App\Http\Controllers\Api\V1;

use App\Http\Controllers\Controller;
use App\Models\Order;
use App\Models\User;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Hash;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Facades\Mail;
use Illuminate\Support\Str;
use Spatie\Permission\Models\Role;

class ClientAuthController extends Controller
{
    private const STAFF_ROLES = ['ADMIN', 'CAISSIER', 'MAGASINIER'];
    private const ALLOWED_PROVIDERS = ['google', 'facebook', 'apple'];
    private const RESET_TTL_MINUTES = 15;

    private function ensureClientRole(): Role
    {
        return Role::firstOrCreate(['name' => 'CLIENT', 'guard_name' => 'web']);
    }

    private function isStaffUser(User $user): bool
    {
        return $user->hasAnyRole(self::STAFF_ROLES);
    }

    private function isClientOnly(User $user): bool
    {
        return $user->hasRole('CLIENT') && ! $this->isStaffUser($user);
    }

    private function formatClientPayload(User $user): array
    {
        $provider = $user->provider_name ?: $user->oauth_provider;
        $avatar = $user->avatar ?: $user->avatar_url;

        return [
            'id'                 => $user->id,
            'name'               => $user->name,
            'email'              => $user->email,
            'phone'              => $user->phone,
            'city'               => $user->city,
            'address'            => $user->address,
            'avatar'             => $avatar,
            'avatar_url'         => $avatar,
            'provider_name'      => $provider,
            'provider_id'        => $user->provider_id ?: $user->oauth_provider_id,
            'oauth_provider'     => $provider,
            'has_local_password' => (bool) ($user->has_local_password ?? true),
            'roles'              => $user->getRoleNames(),
            'created_at'         => $user->created_at,
        ];
    }

    /**
     * Public Customer Registration (always assigns CLIENT role only)
     */
    public function register(Request $request): JsonResponse
    {
        $validated = $request->validate([
            'name'     => ['required', 'string', 'max:255'],
            'email'    => ['required', 'string', 'email', 'max:255', 'unique:users,email'],
            'password' => ['required', 'string', 'min:6', 'confirmed'],
            'phone'    => ['nullable', 'string', 'max:50'],
            'city'     => ['nullable', 'string', 'max:100'],
            'address'  => ['nullable', 'string', 'max:500'],
        ], [
            'name.required'      => 'Le nom complet est obligatoire.',
            'email.required'     => 'L’adresse email est obligatoire.',
            'email.email'        => 'Veuillez saisir une adresse email valide.',
            'email.unique'       => 'Cette adresse email est déjà utilisée.',
            'password.required'  => 'Le mot de passe est obligatoire.',
            'password.min'       => 'Le mot de passe doit contenir au moins 6 caractères.',
            'password.confirmed' => 'La confirmation du mot de passe ne correspond pas.',
        ]);

        $clientRole = $this->ensureClientRole();

        $user = User::create([
            'name'               => trim($validated['name']),
            'email'              => strtolower(trim($validated['email'])),
            'password'           => Hash::make($validated['password']),
            'has_local_password' => true,
            'phone'              => $validated['phone'] ?? null,
            'city'               => $validated['city'] ?? null,
            'address'            => $validated['address'] ?? null,
        ]);

        $user->assignRole($clientRole);

        $token = $user->createToken('client_auth_token')->plainTextToken;

        return response()->json([
            'status'  => 'success',
            'message' => 'Compte client créé avec succès !',
            'data'    => [
                'user'       => $this->formatClientPayload($user),
                'token'      => $token,
                'token_type' => 'Bearer',
            ],
        ], 201);
    }

    /**
     * Public Customer Login (CLIENT accounts only)
     */
    public function login(Request $request): JsonResponse
    {
        $credentials = $request->validate([
            'email'    => ['required', 'email'],
            'password' => ['required', 'string'],
        ]);

        $user = User::where('email', strtolower(trim($credentials['email'])))->first();

        if (! $user || ! Hash::check($credentials['password'], $user->password)) {
            return response()->json([
                'status'  => 'error',
                'message' => 'Email ou mot de passe incorrect.',
            ], 401);
        }

        if (! $this->isClientOnly($user)) {
            return response()->json([
                'status'  => 'error',
                'message' => 'Ce compte appartient au personnel. Veuillez utiliser le portail Admin / POS.',
            ], 403);
        }

        $token = $user->createToken('client_auth_token')->plainTextToken;

        return response()->json([
            'status'  => 'success',
            'message' => 'Connexion réussie !',
            'data'    => [
                'user'       => $this->formatClientPayload($user),
                'token'      => $token,
                'token_type' => 'Bearer',
            ],
        ]);
    }

    /**
     * Authenticated Client Profile
     */
    public function me(Request $request): JsonResponse
    {
        $user = $request->user();
        if (! $this->isClientOnly($user)) {
            return response()->json([
                'status'  => 'error',
                'message' => 'Accès réservé aux comptes clients.',
            ], 403);
        }

        return response()->json([
            'status' => 'success',
            'data'   => $this->formatClientPayload($user),
        ]);
    }

    /**
     * Authenticated Client Logout
     */
    public function logout(Request $request): JsonResponse
    {
        $request->user()->currentAccessToken()?->delete();

        return response()->json([
            'status'  => 'success',
            'message' => 'Déconnexion réussie.',
        ]);
    }

    /**
     * Authenticated Client Dashboard Summary + Recent Orders
     */
    public function dashboard(Request $request): JsonResponse
    {
        $user = $request->user();
        if (! $this->isClientOnly($user)) {
            return response()->json([
                'status'  => 'error',
                'message' => 'Accès réservé aux comptes clients.',
            ], 403);
        }

        $orders = Order::with(['store:id,name,code,address,phone', 'orderItems.product:id,title,image,unit_type,barcode'])
            ->where('user_id', $user->id)
            ->latest()
            ->get();

        $totalOrders = $orders->count();
        $pendingOrders = $orders->whereIn('status', ['PENDING', 'PROCESSING'])->count();
        $completedOrders = $orders->whereIn('status', ['COMPLETED', 'DELIVERED'])->count();
        $totalSpent = round((float) $orders->where('status', '!=', 'CANCELLED')->sum('total_amount'), 2);

        return response()->json([
            'status' => 'success',
            'data'   => [
                'user'  => $this->formatClientPayload($user),
                'stats' => [
                    'total_orders'     => $totalOrders,
                    'pending_orders'   => $pendingOrders,
                    'completed_orders' => $completedOrders,
                    'total_spent'      => $totalSpent,
                ],
                'orders' => $orders->map(function ($order) {
                    return [
                        'id'             => $order->id,
                        'reference'      => 'OR' . (1872980 + $order->id),
                        'status'         => $order->status,
                        'delivery_type'  => $order->delivery_type,
                        'payment_method' => $order->payment_method,
                        'shipping_fee'   => (float) $order->shipping_fee,
                        'total_amount'   => (float) $order->total_amount,
                        'customer_name'  => $order->customer_name,
                        'phone'          => $order->phone ?? $order->customer_phone,
                        'city'           => $order->city ?? $order->customer_city,
                        'address'        => $order->address ?? $order->customer_address,
                        'notes'          => $order->notes,
                        'store'          => $order->store,
                        'created_at'     => $order->created_at,
                        'items'          => $order->orderItems->map(fn ($item) => [
                            'id'         => $item->id,
                            'product_id' => $item->product_id,
                            'title'      => $item->product?->title ?? 'Produit',
                            'image'      => $item->product?->image,
                            'unit_type'  => $item->product?->unit_type ?? 'PIECE',
                            'quantity'   => (float) $item->quantity,
                            'unit_price' => (float) $item->unit_price,
                            'total'      => (float) ($item->total ?? ($item->quantity * $item->unit_price)),
                        ]),
                    ];
                })->values(),
            ],
        ]);
    }

    /**
     * Update Authenticated Client Profile (name, phone, city, address)
     */
    public function updateProfile(Request $request): JsonResponse
    {
        $user = $request->user();
        if (! $this->isClientOnly($user)) {
            return response()->json([
                'status'  => 'error',
                'message' => 'Accès réservé aux comptes clients.',
            ], 403);
        }

        $validated = $request->validate([
            'name'    => ['required', 'string', 'max:255'],
            'phone'   => ['nullable', 'string', 'max:50'],
            'city'    => ['nullable', 'string', 'max:100'],
            'address' => ['nullable', 'string', 'max:500'],
        ], [
            'name.required' => 'Le nom complet est obligatoire.',
        ]);

        $user->update([
            'name'    => trim($validated['name']),
            'phone'   => $validated['phone'] ?? null,
            'city'    => $validated['city'] ?? null,
            'address' => $validated['address'] ?? null,
        ]);

        return response()->json([
            'status'  => 'success',
            'message' => 'Profil mis à jour avec succès !',
            'data'    => $this->formatClientPayload($user->fresh()),
        ]);
    }

    /**
     * Authenticated Client Change Password
     */
    public function changePassword(Request $request): JsonResponse
    {
        $user = $request->user();
        if (! $this->isClientOnly($user)) {
            return response()->json([
                'status'  => 'error',
                'message' => 'Accès réservé aux comptes clients.',
            ], 403);
        }

        $hasLocalPassword = (bool) ($user->has_local_password ?? true);

        $rules = [
            'new_password' => ['required', 'string', 'min:6', 'confirmed'],
        ];
        if ($hasLocalPassword) {
            $rules['current_password'] = ['required', 'string'];
            $rules['new_password'][] = 'different:current_password';
        }

        $validated = $request->validate($rules, [
            'current_password.required' => 'Le mot de passe actuel est obligatoire.',
            'new_password.required'     => 'Le nouveau mot de passe est obligatoire.',
            'new_password.min'          => 'Le nouveau mot de passe doit contenir au moins 6 caractères.',
            'new_password.confirmed'    => 'La confirmation du nouveau mot de passe ne correspond pas.',
            'new_password.different'    => 'Le nouveau mot de passe doit être différent de l’actuel.',
        ]);

        if ($hasLocalPassword && ! Hash::check($validated['current_password'], $user->password)) {
            return response()->json([
                'status'  => 'error',
                'message' => 'Le mot de passe actuel est incorrect.',
            ], 422);
        }

        $user->update([
            'password'           => Hash::make($validated['new_password']),
            'has_local_password' => true,
        ]);

        $currentTokenId = $request->user()->currentAccessToken()?->id;
        if ($currentTokenId) {
            $user->tokens()->where('id', '!=', $currentTokenId)->delete();
        }

        return response()->json([
            'status'  => 'success',
            'message' => 'Mot de passe mis à jour avec succès !',
            'data'    => $this->formatClientPayload($user->fresh()),
        ]);
    }

    /**
     * CLIENT-ONLY Forgot Password (Step 1): Generate 6-digit reset code.
     * Staff accounts (ADMIN, CAISSIER, MAGASINIER) are explicitly rejected.
     */
    public function forgotPassword(Request $request): JsonResponse
    {
        $validated = $request->validate([
            'email' => ['required', 'email'],
        ], [
            'email.required' => 'Veuillez saisir votre adresse email.',
            'email.email'    => 'Veuillez saisir une adresse email valide.',
        ]);

        $email = strtolower(trim($validated['email']));
        $user = User::where('email', $email)->first();

        if (! $user) {
            return response()->json([
                'status'  => 'error',
                'message' => 'Aucun compte client trouvé avec cette adresse email.',
            ], 404);
        }

        // Strict business rule: ONLY CLIENT accounts can use forgot-password
        if (! $this->isClientOnly($user)) {
            return response()->json([
                'status'  => 'error',
                'message' => 'La réinitialisation par mot de passe oublié est réservée uniquement aux comptes clients.',
            ], 403);
        }

        $code = str_pad((string) random_int(0, 999999), 6, '0', STR_PAD_LEFT);

        DB::table('password_reset_tokens')->updateOrInsert(
            ['email' => $email],
            [
                'token'      => Hash::make($code),
                'created_at' => now(),
            ]
        );

        try {
            Mail::raw(
                "Bonjour {$user->name},\n\nVotre code de réinitialisation Animal Market Only est : {$code}\nCe code expire dans " . self::RESET_TTL_MINUTES . " minutes.\n\nSi vous n'êtes pas à l'origine de cette demande, ignorez ce message.",
                function ($message) use ($email) {
                    $message->to($email)->subject('Code de réinitialisation de votre mot de passe — Animal Market Only');
                }
            );
        } catch (\Throwable $e) {
            Log::warning('Client forgotPassword mail warning: ' . $e->getMessage());
        }

        $responseData = [
            'email'              => $email,
            'expires_in_minutes' => self::RESET_TTL_MINUTES,
        ];

        // Expose code ONLY in local debug mode so local testing works without SMTP
        if (config('app.env') === 'local' && config('app.debug') === true) {
            $responseData['dev_reset_code'] = $code;
        }

        return response()->json([
            'status'  => 'success',
            'message' => 'Un code de réinitialisation à 6 chiffres a été envoyé à votre adresse email.',
            'data'    => $responseData,
        ]);
    }

    /**
     * CLIENT-ONLY Reset Password (Step 2): Verify 6-digit code and set new password.
     */
    public function resetPassword(Request $request): JsonResponse
    {
        $validated = $request->validate([
            'email'    => ['required', 'email'],
            'code'     => ['required', 'string', 'size:6'],
            'password' => ['required', 'string', 'min:6', 'confirmed'],
        ], [
            'email.required'     => 'L’adresse email est obligatoire.',
            'code.required'      => 'Le code de vérification est obligatoire.',
            'code.size'          => 'Le code doit contenir exactement 6 chiffres.',
            'password.required'  => 'Le nouveau mot de passe est obligatoire.',
            'password.min'       => 'Le mot de passe doit contenir au moins 6 caractères.',
            'password.confirmed' => 'La confirmation du mot de passe ne correspond pas.',
        ]);

        $email = strtolower(trim($validated['email']));
        $user = User::where('email', $email)->first();

        if (! $user || ! $this->isClientOnly($user)) {
            return response()->json([
                'status'  => 'error',
                'message' => 'La réinitialisation de mot de passe est réservée uniquement aux comptes clients.',
            ], 403);
        }

        $record = DB::table('password_reset_tokens')->where('email', $email)->first();

        if (! $record) {
            return response()->json([
                'status'  => 'error',
                'message' => 'Aucune demande de réinitialisation active pour cet email.',
            ], 422);
        }

        $createdAt = Carbon::parse($record->created_at);
        if ($createdAt->addMinutes(self::RESET_TTL_MINUTES)->isPast()) {
            DB::table('password_reset_tokens')->where('email', $email)->delete();
            return response()->json([
                'status'  => 'error',
                'message' => 'Ce code a expiré. Veuillez demander un nouveau code.',
            ], 422);
        }

        if (! Hash::check($validated['code'], $record->token)) {
            return response()->json([
                'status'  => 'error',
                'message' => 'Le code de vérification est incorrect.',
            ], 422);
        }

        $user->update([
            'password'           => Hash::make($validated['password']),
            'has_local_password' => true,
        ]);

        DB::table('password_reset_tokens')->where('email', $email)->delete();
        $user->tokens()->delete();

        return response()->json([
            'status'  => 'success',
            'message' => 'Votre mot de passe a été réinitialisé avec succès. Vous pouvez maintenant vous connecter.',
        ]);
    }

    /**
     * List OAuth providers configuration status for the storefront
     */
    public function oauthProviders(): JsonResponse
    {
        $providers = [];
        foreach (self::ALLOWED_PROVIDERS as $provider) {
            $cfg = config("services.{$provider}", []);
            $configured = ! empty(trim((string) ($cfg['client_id'] ?? '')))
                && ! empty(trim((string) ($cfg['client_secret'] ?? '')));

            $providers[$provider] = [
                'configured'   => $configured,
                'redirect_url' => url("/auth/{$provider}/redirect"),
            ];
        }

        return response()->json([
            'status' => 'success',
            'data'   => [
                'providers'         => $providers,
                'demo_mode_allowed' => app()->environment('local'),
            ],
        ]);
    }

    /**
     * OAuth Step 1: Redirect client to Google (Gmail), Facebook, or Apple (iCloud)
     */
    public function oauthRedirect(string $provider): RedirectResponse|JsonResponse
    {
        $provider = strtolower($provider);
        if (! in_array($provider, self::ALLOWED_PROVIDERS, true)) {
            return response()->json(['status' => 'error', 'message' => 'Fournisseur OAuth non supporté.'], 404);
        }

        $cfg = config("services.{$provider}", []);
        $clientId = trim((string) ($cfg['client_id'] ?? ''));
        $clientSecret = trim((string) ($cfg['client_secret'] ?? ''));
        $redirectUri = trim((string) ($cfg['redirect'] ?? '')) ?: url("/auth/{$provider}/callback");

        if ($clientId === '' || $clientSecret === '') {
            $storefrontUrl = rtrim((string) config('services.storefront.url', 'http://localhost:3000'), '/');
            if (request()->expectsJson()) {
                return response()->json([
                    'status'  => 'error',
                    'message' => "L’authentification {$provider} n’est pas encore configurée dans le fichier .env.",
                ], 503);
            }
            return redirect()->away(
                "{$storefrontUrl}/login?oauth_error=" . urlencode("La connexion via {$provider} n'est pas encore configurée (.env).")
            );
        }

        // Stateless CSRF state persisted in cache (safe for Apple cross-site POST form_post)
        $state = Str::random(48);
        Cache::put("oauth_state:{$provider}:{$state}", [
            'redirect_uri' => $redirectUri,
            'issued_at'    => now()->timestamp,
        ], now()->addMinutes(10));

        if ($provider === 'google') {
            $url = 'https://accounts.google.com/o/oauth2/v2/auth?' . http_build_query([
                'client_id'     => $clientId,
                'redirect_uri'  => $redirectUri,
                'response_type' => 'code',
                'scope'         => 'openid email profile',
                'access_type'   => 'online',
                'state'         => $state,
                'prompt'        => 'select_account',
            ]);
            return redirect()->away($url);
        }

        if ($provider === 'facebook') {
            $url = 'https://www.facebook.com/v19.0/dialog/oauth?' . http_build_query([
                'client_id'     => $clientId,
                'redirect_uri'  => $redirectUri,
                'response_type' => 'code',
                'scope'         => 'email,public_profile',
                'state'         => $state,
            ]);
            return redirect()->away($url);
        }

        // Apple (iCloud) — stateless OpenID Connect form_post flow
        $url = 'https://appleid.apple.com/auth/authorize?' . http_build_query([
            'client_id'     => $clientId,
            'redirect_uri'  => $redirectUri,
            'response_type' => 'code',
            'response_mode' => 'form_post',
            'scope'         => 'name email',
            'state'         => $state,
        ]);

        return redirect()->away($url);
    }

    /**
     * OAuth Step 2: Handle provider callback (GET & POST), create/link CLIENT account,
     * and redirect back to storefront with a single-use short-lived exchange code.
     */
    public function oauthCallback(string $provider, Request $request): RedirectResponse
    {
        $provider = strtolower($provider);
        $storefrontUrl = rtrim((string) config('services.storefront.url', 'http://localhost:3000'), '/');

        if (! in_array($provider, self::ALLOWED_PROVIDERS, true)) {
            return redirect()->away("{$storefrontUrl}/login?oauth_error=" . urlencode('Fournisseur non supporté.'));
        }

        $state = (string) $request->input('state', '');
        $code = (string) $request->input('code', '');
        $cachedState = $state !== '' ? Cache::pull("oauth_state:{$provider}:{$state}") : null;

        if ($request->filled('error') || $state === '' || $code === '' || ! $cachedState) {
            return redirect()->away("{$storefrontUrl}/login?oauth_error=" . urlencode('Authentification annulée ou session OAuth expirée.'));
        }

        $cfg = config("services.{$provider}", []);
        if (is_array($cachedState) && ! empty($cachedState['redirect_uri'])) {
            $cfg['redirect'] = $cachedState['redirect_uri'];
        }

        try {
            $profile = $this->fetchOAuthProfile($provider, $code, $cfg, $request);
            if (! $profile || empty($profile['provider_id'])) {
                return redirect()->away("{$storefrontUrl}/login?oauth_error=" . urlencode('Impossible de vérifier votre identité auprès du fournisseur.'));
            }

            $result = $this->findOrCreateOAuthClient(
                $provider,
                $profile['provider_id'],
                $profile['email'] ?? null,
                $profile['name'] ?? null,
                $profile['avatar_url'] ?? null
            );

            if (isset($result['error'])) {
                return redirect()->away("{$storefrontUrl}/login?oauth_error=" . urlencode($result['error']));
            }

            $exchangeCode = Str::random(48);
            Cache::put("oauth_exchange:{$exchangeCode}", [
                'user_id' => $result['user']->id,
                'token'   => $result['token'],
            ], now()->addMinutes(2));

            return redirect()->away("{$storefrontUrl}/account?oauth_exchange=" . urlencode($exchangeCode));
        } catch (\Throwable $e) {
            Log::error("OAuth {$provider} callback failed: " . $e->getMessage());
            return redirect()->away("{$storefrontUrl}/login?oauth_error=" . urlencode('Erreur lors de la connexion sociale. Veuillez réessayer.'));
        }
    }

    /**
     * Exchange short-lived one-time OAuth code for Sanctum token + client payload
     */
    public function oauthExchange(Request $request): JsonResponse
    {
        $validated = $request->validate([
            'exchange_code' => ['required', 'string'],
        ]);

        $payload = Cache::pull("oauth_exchange:{$validated['exchange_code']}");
        if (! $payload || empty($payload['user_id']) || empty($payload['token'])) {
            return response()->json([
                'status'  => 'error',
                'message' => 'Session OAuth expirée ou invalide.',
            ], 422);
        }

        $user = User::find($payload['user_id']);
        if (! $user || ! $this->isClientOnly($user)) {
            return response()->json([
                'status'  => 'error',
                'message' => 'Compte client introuvable.',
            ], 404);
        }

        return response()->json([
            'status'  => 'success',
            'message' => 'Connexion sociale réussie !',
            'data'    => [
                'user'       => $this->formatClientPayload($user),
                'token'      => $payload['token'],
                'token_type' => 'Bearer',
            ],
        ]);
    }

    /**
     * Local Development OAuth Sandbox (strictly disabled outside APP_ENV=local)
     * Allows testing Gmail, Facebook, and iCloud login before adding production OAuth credentials.
     */
    public function oauthDemoLogin(string $provider, Request $request): JsonResponse
    {
        if (! app()->environment('local')) {
            return response()->json([
                'status'  => 'error',
                'message' => 'Le mode démo OAuth est désactivé en production.',
            ], 403);
        }

        $provider = strtolower($provider);
        if (! in_array($provider, self::ALLOWED_PROVIDERS, true)) {
            return response()->json([
                'status'  => 'error',
                'message' => 'Fournisseur OAuth non supporté.',
            ], 404);
        }

        $validated = $request->validate([
            'email' => ['required', 'email', 'max:255'],
            'name'  => ['required', 'string', 'max:255'],
        ], [
            'email.required' => 'Veuillez saisir votre email.',
            'email.email'    => 'Veuillez saisir un email valide.',
            'name.required'  => 'Veuillez saisir votre nom.',
        ]);

        $email = strtolower(trim($validated['email']));
        $providerId = 'local_' . $provider . '_' . hash('sha256', $email);

        $result = $this->findOrCreateOAuthClient(
            $provider,
            $providerId,
            $email,
            trim($validated['name']),
            null
        );

        if (isset($result['error'])) {
            return response()->json([
                'status'  => 'error',
                'message' => $result['error'],
            ], 403);
        }

        return response()->json([
            'status'  => 'success',
            'message' => 'Connexion réussie !',
            'data'    => [
                'user'       => $this->formatClientPayload($result['user']),
                'token'      => $result['token'],
                'token_type' => 'Bearer',
            ],
        ]);
    }

    private function findOrCreateOAuthClient(
        string $provider,
        string $providerId,
        ?string $email,
        ?string $name,
        ?string $avatarUrl
    ): array {
        $normalizedEmail = $email ? strtolower(trim($email)) : null;

        // 1. Primary lookup by (provider_name, provider_id) — handles Apple repeat logins where email is omitted
        $user = User::where('provider_name', $provider)
            ->where('provider_id', $providerId)
            ->first()
            ?? User::where('oauth_provider', $provider)
                ->where('oauth_provider_id', $providerId)
                ->first();

        // 2. Secondary lookup by verified email (safe linking for existing CLIENT accounts)
        if (! $user && $normalizedEmail) {
            $user = User::where('email', $normalizedEmail)->first();
        }

        if ($user) {
            if ($this->isStaffUser($user)) {
                return [
                    'error' => 'Cet email appartient à un compte personnel (Admin/Caissier/Magasinier). La connexion sociale est réservée aux clients.',
                ];
            }

            $resolvedProvider = $user->provider_name ?: ($user->oauth_provider ?: $provider);
            $resolvedProviderId = $user->provider_id ?: ($user->oauth_provider_id ?: $providerId);
            $resolvedAvatar = $avatarUrl ?: ($user->avatar ?: $user->avatar_url);

            $user->update([
                'provider_name'     => $resolvedProvider,
                'provider_id'       => $resolvedProviderId,
                'avatar'            => $resolvedAvatar,
                'oauth_provider'    => $resolvedProvider,
                'oauth_provider_id' => $resolvedProviderId,
                'avatar_url'        => $resolvedAvatar,
            ]);

            if (! $user->hasRole('CLIENT')) {
                $user->assignRole($this->ensureClientRole());
            }
        } else {
            // Fallback email & display name when Apple/Facebook omits email or name
            $defaultLabels = [
                'google'   => 'Client Google',
                'facebook' => 'Client Facebook',
                'apple'    => 'Client iCloud',
            ];
            $fallbackEmail = $normalizedEmail ?: sprintf(
                '%s_%s@%s.local',
                $provider,
                substr(hash('sha256', $providerId), 0, 16),
                $provider === 'apple' ? 'privaterelay.appleid' : $provider
            );
            $cleanName = trim((string) $name);
            $resolvedName = $cleanName !== ''
                ? $cleanName
                : ($normalizedEmail ? explode('@', $normalizedEmail)[0] : ($defaultLabels[$provider] ?? 'Client'));

            $clientRole = $this->ensureClientRole();
            $user = User::create([
                'name'               => $resolvedName,
                'email'              => $fallbackEmail,
                'password'           => Hash::make(Str::random(32)),
                'has_local_password' => false,
                'avatar'             => $avatarUrl,
                'avatar_url'         => $avatarUrl,
                'provider_name'      => $provider,
                'provider_id'        => $providerId,
                'oauth_provider'     => $provider,
                'oauth_provider_id'  => $providerId,
                'email_verified_at'  => now(),
            ]);
            $user->assignRole($clientRole);
        }

        $token = $user->createToken("client_oauth_{$provider}")->plainTextToken;

        return [
            'user'  => $user->fresh(),
            'token' => $token,
        ];
    }

    private function fetchOAuthProfile(string $provider, string $code, array $cfg, Request $request): ?array
    {
        $redirectUri = trim((string) ($cfg['redirect'] ?? '')) ?: url("/auth/{$provider}/callback");

        if ($provider === 'google') {
            $tokenRes = Http::asForm()->post('https://oauth2.googleapis.com/token', [
                'code'          => $code,
                'client_id'     => $cfg['client_id'],
                'client_secret' => $cfg['client_secret'],
                'redirect_uri'  => $redirectUri,
                'grant_type'    => 'authorization_code',
            ])->throw()->json();

            $profile = Http::withToken($tokenRes['access_token'])
                ->get('https://openidconnect.googleapis.com/v1/userinfo')
                ->throw()->json();

            return [
                'provider_id' => (string) ($profile['sub'] ?? ''),
                'email'       => ! empty($profile['email']) ? (string) $profile['email'] : null,
                'name'        => ! empty($profile['name']) ? (string) $profile['name'] : null,
                'avatar_url'  => $profile['picture'] ?? null,
            ];
        }

        if ($provider === 'facebook') {
            $tokenRes = Http::get('https://graph.facebook.com/v19.0/oauth/access_token', [
                'client_id'     => $cfg['client_id'],
                'client_secret' => $cfg['client_secret'],
                'redirect_uri'  => $redirectUri,
                'code'          => $code,
            ])->throw()->json();

            $profile = Http::get('https://graph.facebook.com/me', [
                'fields'       => 'id,name,email,picture.type(large)',
                'access_token' => $tokenRes['access_token'],
            ])->throw()->json();

            return [
                'provider_id' => (string) ($profile['id'] ?? ''),
                'email'       => ! empty($profile['email']) ? (string) $profile['email'] : null,
                'name'        => ! empty($profile['name']) ? (string) $profile['name'] : null,
                'avatar_url'  => $profile['picture']['data']['url'] ?? null,
            ];
        }

        // Apple (iCloud) — exchange code for id_token, verify issuer/audience/expiry & parse optional first-login `user` JSON
        $tokenRes = Http::asForm()->post('https://appleid.apple.com/auth/token', [
            'client_id'     => $cfg['client_id'],
            'client_secret' => $cfg['client_secret'],
            'code'          => $code,
            'grant_type'    => 'authorization_code',
            'redirect_uri'  => $redirectUri,
        ])->throw()->json();

        $idToken = (string) ($tokenRes['id_token'] ?? '');
        $claims = $this->decodeAndValidateAppleIdToken($idToken, (string) $cfg['client_id']);
        if (! $claims || empty($claims['sub'])) {
            return null;
        }

        // Apple only sends `user` JSON (firstName/lastName) on the very first sign-in
        $appleName = null;
        if ($request->filled('user')) {
            $rawUserInput = $request->input('user');
            $rawUser = is_array($rawUserInput)
                ? $rawUserInput
                : json_decode((string) $rawUserInput, true);
            if (is_array($rawUser)) {
                $first = trim((string) ($rawUser['name']['firstName'] ?? ''));
                $last = trim((string) ($rawUser['name']['lastName'] ?? ''));
                $combined = trim("{$first} {$last}");
                if ($combined !== '') {
                    $appleName = $combined;
                }
            }
        }

        return [
            'provider_id' => (string) $claims['sub'],
            'email'       => ! empty($claims['email']) ? (string) $claims['email'] : null,
            'name'        => $appleName,
            'avatar_url'  => null,
        ];
    }

    /**
     * Validate Apple OIDC id_token claims (issuer, audience, expiry) and RS256 JWKS signature.
     */
    private function decodeAndValidateAppleIdToken(string $idToken, string $expectedClientId): ?array
    {
        $parts = explode('.', $idToken);
        if (count($parts) !== 3) {
            return null;
        }

        $base64UrlDecode = static function (string $input): string {
            $padded = str_pad(strtr($input, '-_', '+/'), strlen($input) + (4 - strlen($input) % 4) % 4, '=');
            return (string) base64_decode($padded);
        };

        $header = json_decode($base64UrlDecode($parts[0]), true);
        $claims = json_decode($base64UrlDecode($parts[1]), true);
        $signature = $base64UrlDecode($parts[2]);

        if (! is_array($header) || ! is_array($claims)) {
            return null;
        }

        if (($claims['iss'] ?? '') !== 'https://appleid.apple.com') {
            return null;
        }
        if (($claims['aud'] ?? '') !== $expectedClientId) {
            return null;
        }
        if (isset($claims['exp']) && (int) $claims['exp'] < time() - 60) {
            return null;
        }

        // Verify RS256 signature against Apple's published JWKS keys
        if (($header['alg'] ?? '') === 'RS256' && ! empty($header['kid'])) {
            $jwks = Cache::remember('apple_oidc_jwks', now()->addHour(), function () {
                return Http::timeout(10)->get('https://appleid.apple.com/auth/keys')->throw()->json();
            });
            $matchingKey = collect($jwks['keys'] ?? [])->firstWhere('kid', $header['kid']);
            if (! $matchingKey || empty($matchingKey['n']) || empty($matchingKey['e'])) {
                return null;
            }
            $pem = $this->jwkRsaToPem($base64UrlDecode($matchingKey['n']), $base64UrlDecode($matchingKey['e']));
            $verified = openssl_verify("{$parts[0]}.{$parts[1]}", $signature, $pem, OPENSSL_ALGO_SHA256);
            if ($verified !== 1) {
                return null;
            }
        }

        return $claims;
    }

    /**
     * Convert raw RSA modulus (n) and exponent (e) from JWKS into PEM SubjectPublicKeyInfo.
     */
    private function jwkRsaToPem(string $modulus, string $exponent): string
    {
        $encodeLength = static function (int $len): string {
            if ($len <= 0x7F) {
                return chr($len);
            }
            $temp = ltrim(pack('N', $len), "\x00");
            return chr(0x80 | strlen($temp)) . $temp;
        };
        $encodeInteger = static function (string $bytes) use ($encodeLength): string {
            if (ord($bytes[0]) > 0x7F) {
                $bytes = "\x00" . $bytes;
            }
            return "\x02" . $encodeLength(strlen($bytes)) . $bytes;
        };

        $rsaPubKey = "\x30" . $encodeLength(strlen($encodeInteger($modulus) . $encodeInteger($exponent)))
            . $encodeInteger($modulus) . $encodeInteger($exponent);
        $bitString = "\x03" . $encodeLength(strlen($rsaPubKey) + 1) . "\x00" . $rsaPubKey;
        $algoId = "\x30\x0d\x06\x09\x2a\x86\x48\x86\xf7\x0d\x01\x01\x01\x05\x00";
        $spki = "\x30" . $encodeLength(strlen($algoId . $bitString)) . $algoId . $bitString;

        return "-----BEGIN PUBLIC KEY-----\n" . chunk_split(base64_encode($spki), 64, "\n") . "-----END PUBLIC KEY-----\n";
    }
}
