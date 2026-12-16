<?php

namespace App\Http\Controllers\Api;

use App\Entities\User;
use App\Entities\UserContact;
use App\Http\Controllers\Controller;
use App\Http\Requests\Users\SearchUsersRequest;
use Doctrine\ORM\EntityManagerInterface;
use Illuminate\Http\JsonResponse;

/**
 * Finds users to share a file with: the user's contacts (by name or part of their email), or anyone
 * else by their exact email. Only the fields needed to pick a user are returned.
 */
class UserController extends Controller
{
    public function __construct(private readonly EntityManagerInterface $em) {}

    /**
     * The authenticated user's contacts (see {@see UserContact}), most recent interaction first.
     */
    public function contacts(): JsonResponse
    {
        /** @var list<User> $users */
        $users = $this->em->createQueryBuilder()
            ->select('u')
            ->from(User::class, 'u')
            ->join(UserContact::class, 'c', 'WITH', 'c.contact = u')
            ->where('c.owner = :me')
            ->setParameter('me', $this->user()->getId())
            ->orderBy('c.lastInteractionAt', 'DESC')
            ->addOrderBy('u.email', 'ASC')
            ->getQuery()
            ->getResult();

        return response()->json(['users' => array_map($this->summary(...), $users)]);
    }

    /**
     * Users to share a file with. The user's contacts (see {@see self::contacts()}) are matched by any
     * part of their first name, last name, full name ("Jane Doe") or email; anyone else only by their
     * exact email, so the search never reveals who else is registered. Case-insensitive. Contacts come
     * first, then by name. The authenticated user is left out, since files cannot be shared with oneself.
     */
    public function search(SearchUsersRequest $request): JsonResponse
    {
        // `!` escapes LIKE wildcards typed by the user, so "%" or "_" match literally.
        $pattern = '%'.str_replace(['!', '%', '_'], ['!!', '!%', '!_'], $request->term()).'%';

        /** @var list<User> $users */
        $users = $this->em->createQueryBuilder()
            ->select('u', "CASE WHEN EXISTS({$this->contactDql('c1')}) THEN 0 ELSE 1 END AS HIDDEN notContact")
            ->from(User::class, 'u')
            ->where("(EXISTS({$this->contactDql('c2')}) AND (LOWER(CONCAT(u.firstName, ' ', u.lastName)) LIKE :pattern ESCAPE '!' OR LOWER(u.email) LIKE :pattern ESCAPE '!')) OR LOWER(u.email) = :email")
            ->andWhere('u.id != :me')
            ->setParameter('pattern', $pattern)
            ->setParameter('email', $request->term())
            ->setParameter('me', $this->user()->getId())
            ->orderBy('notContact', 'ASC')
            ->addOrderBy('u.firstName', 'ASC')
            ->addOrderBy('u.lastName', 'ASC')
            ->addOrderBy('u.email', 'ASC')
            ->setMaxResults($request->limit())
            ->getQuery()
            ->getResult();

        return response()->json(['users' => array_map($this->summary(...), $users)]);
    }

    /**
     * DQL selecting the authenticated user's (`:me`) contact entry for the outer query's user `u`.
     * Each use in one query needs its own alias, which DQL requires to be unique.
     */
    private function contactDql(string $alias): string
    {
        return $this->em->createQueryBuilder()
            ->select("{$alias}.id")
            ->from(UserContact::class, $alias)
            ->where("{$alias}.owner = :me")
            ->andWhere("{$alias}.contact = u")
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
