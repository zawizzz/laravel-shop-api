<?php

declare(strict_types=1);

namespace App\Http\Controllers;

use Illuminate\Foundation\Auth\Access\AuthorizesRequests;

abstract class Controller
{
    // Laravel's skeleton leaves this trait out. Controllers here lean on
    // authorizeResource() and authorize() to defer every access decision to a
    // policy, so it is pulled back in.
    use AuthorizesRequests;
}
