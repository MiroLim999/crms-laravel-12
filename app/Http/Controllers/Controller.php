<?php

namespace App\Http\Controllers;

use Illuminate\Foundation\Auth\Access\AuthorizesRequests;

abstract class Controller
{
    /**
     * Laravel 12 ships a bare base controller. $this->authorize() stays available
     * (CRMS has one account and no roles, so nothing calls it today).
     */
    use AuthorizesRequests;
}
