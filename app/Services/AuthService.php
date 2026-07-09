<?php

namespace App\Services;

use App\Models\Role;
use App\Models\User;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\Hash;
use Laravel\Sanctum\Sanctum;

class AuthService
{
    /**
     * @param  array{name: string, email: string, password: string}  $data
     * @return array{user: User, token: string, token_type: string}
     */
    public function register(array $data): array
    {
        $role = Role::query()->firstOrCreate(
            ['slug' => 'user'],
            ['name' => 'User'],
        );

        $user = User::query()->create([
            'role_id' => $role->id,
            'name' => $data['name'],
            'email' => $data['email'],
            'password' => $data['password'],
        ]);
        $user->load('role');

        return $this->tokenResponse($user);
    }

    /**
     * @param  array{email: string, password: string}  $credentials
     * @return array{user: User, token: string, token_type: string}|null
     */
    public function login(array $credentials): ?array
    {
        $user = User::query()
            ->with('role')
            ->where('email', $credentials['email'])
            ->first();

        if (! $user || ! Hash::check($credentials['password'], $user->password)) {
            return null;
        }

        return $this->tokenResponse($user);
    }

    public function logout(User $user, ?string $bearerToken = null): void
    {
        if ($bearerToken) {
            $model = Sanctum::$personalAccessTokenModel;
            $accessToken = $model::findToken($bearerToken);

            if ($accessToken?->tokenable?->is($user)) {
                $accessToken->delete();
            }
        }

        $token = $user->currentAccessToken();

        if ($token && method_exists($token, 'delete')) {
            $token->delete();
        }

        Auth::guard('web')->logout();
        Auth::forgetGuards();
    }

    /**
     * @return array{user: User, token: string, token_type: string}
     */
    private function tokenResponse(User $user): array
    {
        return [
            'user' => $user,
            'token' => $user->createToken('api-token')->plainTextToken,
            'token_type' => 'Bearer',
        ];
    }
}
