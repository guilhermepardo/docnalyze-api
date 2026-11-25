<?php

namespace App\Http\Controllers\Api;

use App\Entities\User;
use App\Http\Controllers\Controller;
use App\Http\Requests\Auth\ResendVerificationEmailRequest;
use Doctrine\ORM\EntityManagerInterface;
use Illuminate\Auth\Events\Verified;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\URL;

class EmailVerificationController extends Controller
{
    public function __construct(private readonly EntityManagerInterface $em) {}

    /**
     * Target of the link in the verification email. The user opens it in a browser,
     * so it redirects to the web client's sign-in page with ?verification=success|expired|invalid.
     */
    public function verify(Request $request, string $id, string $hash): RedirectResponse
    {
        if (! URL::hasCorrectSignature($request)) {
            return $this->redirectToFrontend('invalid');
        }

        if (! URL::signatureHasNotExpired($request)) {
            return $this->redirectToFrontend('expired');
        }

        $user = $this->em->find(User::class, $id);

        if ($user === null || ! hash_equals(sha1($user->getEmailForVerification()), $hash)) {
            return $this->redirectToFrontend('invalid');
        }

        if ($user->markEmailAsVerified()) {
            $this->em->flush();

            event(new Verified($user));
        }

        return $this->redirectToFrontend('success');
    }

    /**
     * Sends a new verification link. The response is the same whether or not the
     * address belongs to an unverified account, so it cannot be used to discover accounts.
     */
    public function resend(ResendVerificationEmailRequest $request): JsonResponse
    {
        $user = $this->em->getRepository(User::class)->findOneBy([
            'email' => $request->string('email')->lower()->toString(),
        ]);

        if ($user !== null && ! $user->hasVerifiedEmail()) {
            $user->sendEmailVerificationNotification();
        }

        return response()->json([
            'message' => 'If that address belongs to an unverified account, a new verification link has been sent.',
        ], 202);
    }

    private function redirectToFrontend(string $verificationStatus): RedirectResponse
    {
        $signInUrl = rtrim((string) config('app.frontend_url'), '/').'/sign-in';

        return redirect()->away($signInUrl.'?'.http_build_query(['verification' => $verificationStatus]));
    }
}
