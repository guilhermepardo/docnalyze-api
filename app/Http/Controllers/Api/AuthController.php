<?php

namespace App\Http\Controllers\Api;

use App\Entities\User;
use App\Http\Controllers\Controller;
use App\Http\Requests\Auth\LoginRequest;
use App\Http\Requests\Auth\RegisterRequest;
use Doctrine\ORM\EntityManagerInterface;
use Illuminate\Auth\Events\Registered;
use Illuminate\Http\JsonResponse;
use Illuminate\Support\Facades\Hash;
use PHPOpenSourceSaver\JWTAuth\JWTGuard;

class AuthController extends Controller
{
    public function __construct(private readonly EntityManagerInterface $em) {}

    public function register(RegisterRequest $request): JsonResponse
    {
        $user = new User(
            $request->string('first_name')->trim(),
            $request->string('last_name')->trim(),
            $request->string('email')->lower(),
            Hash::make($request->string('password')),
        );

        $this->em->persist($user);
        $this->em->flush();

        // Laravel's SendEmailVerificationNotification listener emails the verification link.
        event(new Registered($user));

        // No token until the email address is verified (see login()).
        return response()->json([
            'message' => 'Account created. Check your email to verify your address before signing in.',
            'user' => $user,
        ], 201);
    }

    public function login(LoginRequest $request): JsonResponse
    {
        $credentials = [
            'email' => $request->string('email')->lower()->toString(),
            'password' => $request->string('password')->toString(),
        ];

        if (! $this->guard()->validate($credentials)) {
            return response()->json(['message' => 'Invalid credentials.'], 401);
        }

        /** @var User $user */
        $user = $this->guard()->getLastAttempted();

        if (! $user->hasVerifiedEmail()) {
            return response()->json([
                'message' => 'Your email address is not verified.',
                'error' => 'email_not_verified',
            ], 403);
        }

        return $this->tokenResponse($this->guard()->login($user), $user);
    }

    public function me(): JsonResponse
    {
        return response()->json(['user' => $this->guard()->user()]);
    }

    public function refresh(): JsonResponse
    {
        $token = $this->guard()->refresh();

        return $this->tokenResponse($token, $this->guard()->user());
    }

    public function logout(): JsonResponse
    {
        $this->guard()->logout();

        return response()->json(status: 204);
    }

    private function tokenResponse(string $token, ?User $user, int $status = 200): JsonResponse
    {
        return response()->json([
            'access_token' => $token,
            'token_type' => 'bearer',
            'expires_in' => $this->guard()->factory()->getTTL() * 60,
            'user' => $user,
        ], $status);
    }

    private function guard(): JWTGuard
    {
        /** @var JWTGuard */
        return auth('api');
    }
}
