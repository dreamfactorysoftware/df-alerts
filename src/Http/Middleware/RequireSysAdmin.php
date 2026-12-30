<?php

namespace DreamFactory\Core\Alerts\Http\Middleware;

use Closure;
use DreamFactory\Core\Exceptions\ForbiddenException;
use DreamFactory\Core\Exceptions\RestException;
use DreamFactory\Core\Exceptions\UnauthorizedException;
use DreamFactory\Core\Utility\AccessStatusCodes;
use DreamFactory\Core\Utility\ResponseFactory;
use DreamFactory\Core\Utility\Session;
use Illuminate\Http\Request;

/**
 * Lets only system administrators use the alerts API, like the other admin
 * endpoints under /_internal. Runs after df.auth_check, which reads the
 * session token from the request.
 */
class RequireSysAdmin
{
    const SIGN_IN = 'Alerts are available to system administrators. Sign in as an administrator and send the '
        . 'session token in the X-DreamFactory-Session-Token header.';

    const ADMINS_ONLY = 'Alerts are available to system administrators only.';

    public function handle(Request $request, Closure $next)
    {
        if ($refusal = static::refusal()) {
            return ResponseFactory::sendException($refusal);
        }

        return $next($request);
    }

    /** Why the current session may not use the alerts API, or null when it may. */
    public static function refusal(): ?RestException
    {
        // A session token that was sent but not accepted is reported first, as everywhere else in the API.
        if (Session::getBool('token_expired')) {
            return new UnauthorizedException(Session::get('token_expired_msg'));
        }
        if (Session::getBool('token_blacklisted')) {
            $e = new ForbiddenException(Session::get('token_blacklisted_msg'));

            return class_exists(AccessStatusCodes::class) ? AccessStatusCodes::refused($e) : $e;
        }
        if (Session::getBool('token_invalid')) {
            return new UnauthorizedException(Session::get('token_invalid_msg'));
        }
        if (!Session::isAuthenticated()) {
            return new UnauthorizedException(self::SIGN_IN);
        }
        if (!Session::isSysAdmin()) {
            return new ForbiddenException(self::ADMINS_ONLY);
        }

        return null;
    }
}
