<?php

use App\Broadcasting\UserChannel;
use Illuminate\Support\Facades\Broadcast;

// Un canal por usuario dentro de su tenant. Quién entra lo decide UserChannel::join().
Broadcast::channel('tenant.{tenantId}.user.{userId}', UserChannel::class, ['guards' => ['api']]);
