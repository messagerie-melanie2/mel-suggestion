<?php

namespace App\Http\Middleware;

use Illuminate\Cookie\Middleware\EncryptCookies as Middleware;

class EncryptCookies extends Middleware
{
    /**
     * The names of the cookies that should not be encrypted.
     *
     * @var array<int, string>
     */
    protected $except = [
        //Cookie du Bnum , non chiffré par Laravel maintenant lu par AuthenticateSuggestionUser
        AuthenticateSuggestionUser::COOKIE,  //'roundcube_sessid'
    ];
}
