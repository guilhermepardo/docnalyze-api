<?php

namespace App\Http\Controllers\Api;

use App\Entities\FileShare;
use App\Entities\User;
use App\Http\Controllers\Controller;
use App\Http\Requests\Users\SearchUsersRequest;
use Doctrine\ORM\EntityManagerInterface;
use Illuminate\Http\JsonResponse;

/**
 * Finds users to share a file with: those the user already shares files with (by name or part of
 * their email), or anyone else by their exact email. Only the fields needed to pick a user are returned.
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
     * Users to share a file with. People the user already shares files with are matched by any part
     * of their first name, last name, full name ("Jane Doe") or email; anyone else only by their exact
     * email, so the search never reveals who else is registered. Case-insensitive. People already
     * shared with come first, then by name. The authenticated user is left out, since files cannot
     * be shared with oneself.
     */
    public function search(SearchUsersRequest $request): JsonResponse
    {
        // `!` escapes LIKE wildcards typed by the user, so "%" or "_" match literally.
        $pattern = '%'.str_replace(['!', '%', '_'], ['!!', '!%', '!_'], $request->term()).'%';

        /** @var list<User> $users */
        $users = $this->em->createQueryBuilder()
            ->select('u', "CASE WHEN ({$this->sharesWithUserDql('s1', 'f1')}) > 0 THEN 0 ELSE 1 END AS HIDDEN notSharedWith")
            ->from(User::class, 'u')
            ->where("(({$this->sharesWithUserDql('s2', 'f2')}) > 0 AND (LOWER(CONCAT(u.firstName, ' ', u.lastName)) LIKE :pattern ESCAPE '!' OR LOWER(u.email) LIKE :pattern ESCAPE '!')) OR LOWER(u.email) = :email")
            ->andWhere('u.id != :me')
            ->setParameter('pattern', $pattern)
            ->setParameter('email', $request->term())
            ->setParameter('me', $this->user()->getId())
            ->orderBy('notSharedWith', 'ASC')
            ->addOrderBy('u.firstName', 'ASC')
            ->addOrderBy('u.lastName', 'ASC')
            ->addOrderBy('u.email', 'ASC')
            ->setMaxResults($request->limit())
            ->getQuery()
            ->getResult();

        return response()->json(['users' => array_map($this->summary(...), $users)]);
    }

    /**
     * DQL counting the authenticated user's shares with the outer query's user `u` (bound as `:me`).
     * Each use in one query needs its own aliases, which DQL requires to be unique.
     */
    private function sharesWithUserDql(string $shareAlias, string $fileAlias): string
    {
        return $this->em->createQueryBuilder()
            ->select("COUNT({$shareAlias}.id)")
            ->from(FileShare::class, $shareAlias)
            ->join("{$shareAlias}.file", $fileAlias)
            ->where("{$shareAlias}.user = u")
            ->andWhere("{$fileAlias}.user = :me")
            ->getDQL();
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
