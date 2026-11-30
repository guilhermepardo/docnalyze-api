<?php

use App\Entities\User;
use App\Events\FileUploadProcessed;
use Illuminate\Support\Facades\Broadcast;

/**
 * Each user's private channel (`private-users.{id}`): only that user can subscribe.
 * It carries the result of their uploads ({@see FileUploadProcessed}).
 */
Broadcast::channel('users.{id}', fn (User $user, string $id): bool => $user->getId() === $id);
