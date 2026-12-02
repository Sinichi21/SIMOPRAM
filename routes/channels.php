<?php

use App\Models\User;
use Illuminate\Support\Facades\Broadcast;

Broadcast::channel('inbox.{userId}', fn (User $user, int $userId): bool => $user->is_active && $user->id === $userId);
