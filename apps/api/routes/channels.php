<?php

use App\Models\User;
use Illuminate\Support\Facades\Broadcast;

/*
| Canais de tempo real (ADR-0028). Todos privados: a assinatura sai de POST /api/v1/broadcasting/auth, que passa
| pelo mesmo login da API (Bearer). Cada pessoa só assina o próprio canal.
*/
Broadcast::channel('users.{id}', fn (User $user, string $id) => (string) $user->id === $id);
