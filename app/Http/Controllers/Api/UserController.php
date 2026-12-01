<?php

namespace App\Http\Controllers\Api;

use App\Entities\FileShare;
use App\Entities\User;
use App\Http\Controllers\Controller;
use App\Http\Requests\Users\LookupUserRequest;
use Doctrine\ORM\EntityManagerInterface;
use Illuminate\Http\JsonResponse;

/**
 * Finds users to share a file with: those the user already shares files with, or a new one by
 * their exact email. Only the fields needed to pick a user are returned.
 */
class UserController extends Controller
{
    public function __construct(private readonly EntityManagerInterface $em) {}

    /**
     * Users the authenticated user currently shares at least one of their files with, most recently
     * shared with first. Users whose shares were all revoked are no longer listed.
     */
    public function sharedWith(): JsonResponse
    {
        /** @var list<User> $users */
        $users = $this->em->createQueryBuilder()
            ->select('u', 'MAX(s.createdAt) AS HIDDEN lastSharedAt')
            ->from(User::class, 'u')
            ->join(FileShare::class, 's', 'WITH', 's.user = u')
            ->join('s.file', 'f')
            ->where('f.user = :me')
            ->setParameter('me', $this->user()->getId())
            ->groupBy('u.id')
            ->orderBy('lastSharedAt', 'DESC')
            ->addOrderBy('u.email', 'ASC')
            ->getQuery()
            ->getResult();

        return response()->json(['users' => array_map($this->summary(...), $users)]);
    }

    /**
     * The user registered under exactly the given email.
     */
    public function lookup(LookupUserRequest $request): JsonResponse
    {
        $user = $this->em->getRepository(User::class)->findOneBy(['email' => $request->email()]);

        if ($user === null) {
            return response()->json(['message' => 'No user is registered with this email.'], 404);
        }

        if ($user->getId() === $this->user()->getId()) {
            return response()->json(['message' => 'You cannot share a file with yourself.'], 422);
        }

        return response()->json(['user' => $this->summary($user)]);
    }

    /**
     * @return array{id: string, first_name: string, last_name: string, email: string}
     */
    private function summary(User $user): array
    {
        return [
            'id' => $user->getId(),
            'first_name' => $user->getFirstName(),
            'last_name' => $user->getLastName(),
            'email' => $user->getEmail(),
        ];
    }

    private function user(): User
    {
        /** @var User */
        return auth('api')->user();
    }
}
