<?php

namespace Durabl\Plugin\Vendor\PragmaRX\Google2FA\Exceptions;

use Durabl\Plugin\Vendor\PragmaRX\Google2FA\Exceptions\Contracts\Google2FA as Google2FAExceptionContract;
use Durabl\Plugin\Vendor\PragmaRX\Google2FA\Exceptions\Contracts\IncompatibleWithGoogleAuthenticator as IncompatibleWithGoogleAuthenticatorExceptionContract;

class IncompatibleWithGoogleAuthenticatorException extends Google2FAException implements Google2FAExceptionContract, IncompatibleWithGoogleAuthenticatorExceptionContract
{
    protected $message = 'This secret key is not compatible with Google Authenticator.';
}
