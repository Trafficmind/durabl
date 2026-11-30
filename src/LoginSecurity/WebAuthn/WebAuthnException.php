<?php

namespace Durabl\Plugin\LoginSecurity\WebAuthn;

defined( 'ABSPATH' ) || exit;

/**
 * Every refusal this namespace issues.
 *
 * One type, deliberately: the classes here parse bytes an attacker chose, so the
 * distinctions that matter to them ("truncated" vs "unsupported curve") are exactly the
 * distinctions that must not reach the browser. The caller catches this, logs
 * `getMessage()` and answers with one of its own fixed sentences — see `Api\ApiError`.
 *
 * The message is therefore written for the log, not for a user, and is never translated.
 */
class WebAuthnException extends \RuntimeException {}
