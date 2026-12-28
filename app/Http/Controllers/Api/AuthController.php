<?php

namespace App\Http\Controllers\Api;

use App\Entities\User;
use App\Http\Controllers\Controller;
use App\Http\Requests\Auth\GoogleSignInRequest;
use App\Http\Requests\Auth\LoginRequest;
use App\Http\Requests\Auth\RegisterRequest;
use App\Services\Google\GoogleIdTokenVerifier;
use App\Services\Google\InvalidGoogleTokenException;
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

    /**
     * Signs the user in with a Google ID token, creating the account on first use. An existing account
     * with the same email is linked to the Google account, so both sign-in methods keep working.
     */
    public function google(GoogleSignInRequest $request, GoogleIdTokenVerifier $verifier): JsonResponse
    {
        try {
            $identity = $verifier->verify($request->string('id_token')->toString());
        } catch (InvalidGoogleTokenException) {
            return response()->json(['message' => 'Invalid Google credential.'], 401);
        }

        // Without this, anyone controlling an unverified Google email could take over our account for it.
        if (! $identity->emailVerified) {
            return response()->json([
                'message' => 'Your Google account email address is not verified.',
                'error' => 'google_email_not_verified',
            ], 403);
        }

        $users = $this->em->getRepository(User::class);
        $user = $users->findOneBy(['googleId' => $identity->googleId]);
        $created = false;

        if ($user === null) {
            $user = $users->findOneBy(['email' => $identity->email]);

            if ($user === null) {
                $user = User::registerWithGoogle($identity->googleId, $identity->firstName(), $identity->lastName(), $identity->email);
                $this->em->persist($user);
                $created = true;
            } elseif ($user->getGoogleId() !== null) {
                // The email belongs to an account already linked to a different Google account.
                return response()->json([
                    'message' => 'This email address is linked to another Google account.',
                    'error' => 'google_account_mismatch',
                ], 409);
            } else {
                if (! $user->hasVerifiedEmail()) {
                    // Whoever registered this email never proved they own it; Google just did, so their password goes.
                    $user->setPassword(null);
                    $user->markEmailAsVerified();
                }

                $user->linkGoogleAccount($identity->googleId);
            }

            $this->em->flush();

            if ($created) {
                // No verification email is sent: the address is already verified.
                event(new Registered($user));
            }
        }

        return $this->tokenResponse($this->guard()->login($user), $user, $created ? 201 : 200);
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
        // Forever, so that the blacklist's grace period, meant for refreshes, does not apply.
        $this->guard()->logout(true);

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
