<?php

namespace Durabl\Plugin\Tools\UserAgent;

defined( 'ABSPATH' ) || exit;

class ParsedUserAgent {

	/** @var string */
	public $browser;
	/** @var string */
	public $os;
	/** @var string */
	public $device_type;
	/** @var string|null */
	public $crawler_code;

	public function __construct(
		string $browser,
		string $os,
		string $device_type,
		?string $crawler_code
	) {
		$this->browser      = $browser;
		$this->os           = $os;
		$this->device_type  = $device_type;
		$this->crawler_code = $crawler_code;
	}
}
