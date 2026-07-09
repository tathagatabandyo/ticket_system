<?php

namespace App\Http\Controllers;

use App\Http\Requests\LoginRequest;
use App\Http\Requests\RegisterRequest;
use App\Http\Resources\UserResource;
use App\Services\AuthService;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;

class AuthController extends Controller
{
    public function __construct(private readonly AuthService $authService) {}

    public function register(RegisterRequest $request): JsonResponse
    {
        $data = $this->authService->register($request->validated());

        return $this->success('User registered successfully.', [
            'user' => new UserResource($data['user']),
            'token' => $data['token'],
            'token_type' => $data['token_type'],
        ], 201);
    }

    public function login(LoginRequest $request): JsonResponse
    {
        $data = $this->authService->login($request->validated());

        if (! $data) {
            return $this->error('Invalid credentials.', (object) [], 401);
        }

        return $this->success('Login successful.', [
            'user' => new UserResource($data['user']),
            'token' => $data['token'],
            'token_type' => $data['token_type'],
        ]);
    }

    public function logout(Request $request): JsonResponse
    {
        $this->authService->logout($request->user(), $request->bearerToken());

        return $this->success('Logged out successfully.');
    }
}
