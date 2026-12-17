<?php

use App\Entities\User;
use App\Events\FileCommentChanged;
use App\Events\FileShareChanged;
use App\Events\FileUploadProcessed;
use Illuminate\Support\Facades\Broadcast;

/**
 * Each user's private channel (`private-users.{id}`): only that user can subscribe.
 * It carries the result of their uploads ({@see FileUploadProcessed}), files being shared with them or no longer
 * ({@see FileShareChanged}), and changes to the comments on files they can open ({@see FileCommentChanged}).
 */
Broadcast::channel('users.{id}', fn (User $user, string $id): bool => $user->getId() === $id);
