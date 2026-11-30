<?php

namespace Durabl\Plugin\Tools\Database;

defined( 'ABSPATH' ) || exit;

/**
 * Why {@see SerializedText} leaves a value alone, carried out of its walk; the message is
 * the reason code.
 */
final class SerializedRefusal extends \RuntimeException {
}
