<?php

namespace Durabl\Plugin\Client;

defined( 'ABSPATH' ) || exit;

/**
 * Raised by {@see SFTPConnection} when no session could be opened: the server did not
 * answer, its host key failed the check, or no credentials are stored. Unlike a failed
 * transfer it is not the file's fault, and every file after it would fail the same way,
 * so the push ends its run instead of spending an attempt of each file. A refused login
 * is {@see SftpAuthException}.
 */
class SftpConnectException extends SftpException {}
