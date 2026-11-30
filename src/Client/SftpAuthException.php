<?php

namespace Durabl\Plugin\Client;

defined( 'ABSPATH' ) || exit;

/**
 * Raised by {@see SFTPConnection} when the storage server refuses the username or
 * password, as opposed to a connection that could not be made. The credentials may only
 * be stale (the panel rotated them), so the push re-reads them and tries again.
 */
class SftpAuthException extends SftpException {}
