<?php

namespace Durabl\Plugin\Vendor\PragmaRX\Google2FA\Exceptions;

use Durabl\Plugin\Vendor\PragmaRX\Google2FA\Exceptions\Contracts\Google2FA as Google2FAExceptionContract;
use Durabl\Plugin\Vendor\PragmaRX\Google2FA\Exceptions\Contracts\InvalidCharacters as InvalidCharactersExceptionContract;

class InvalidCharactersException extends Google2FAException implements Google2FAExceptionContract, InvalidCharactersExceptionContract
{
    protected $message = 'Invalid characters in the base32 string.';
}
