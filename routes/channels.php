<?php

use App\Models\User;
use Illuminate\Support\Facades\Broadcast;

Broadcast::channel('list.{userId}', fn (User $user, int $userId) => $user->id === $userId);
