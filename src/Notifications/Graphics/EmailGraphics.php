<?php

namespace Durabl\Plugin\Notifications\Graphics;

use Durabl\Plugin\Logging\Logger;

defined( 'ABSPATH' ) || exit;

/**
 * The graphics facade of the emails: validates the input (S1), draws the image and answers
 * the slot array an email template embeds, or null for no image.
 *
 * No exception leaves this class (S2): invalid input, a missing base map, missing zlib or any
 * error means null, and the email goes out without the image. The specification is
 * `contract/email-graphics/README.md`; the panel builds the same images from the same facts.
 *
 * @phpstan-type Image array{cid: string, content: string, filename: string, type: string, width: int, height: int}
 */
class EmailGraphics {

	/** The slots an email may carry, a closed list (section 7). */
	public const SLOTS = array(
		'map',
		'sparkline_blocked_requests',
		'sparkline_blocked_ips',
		'sparkline_failed_sign_ins',
		'sparkline_requests',
		'sparkline_visitors',
		'sparkline_bytes',
		'sparkline_cache',
		'sparkline_blocked',
		'sparkline_page_load',
	);

	/** The slot of both world maps. */
	public const MAP_SLOT = 'map';

	/**
	 * The check of a content id before it goes into an email: `<slot>.<8 hex>@durabl.net`.
	 * The longest slot gives 46 characters: PHPMailer's `mail` transport RFC 2047-encodes a
	 * header value longer than 47 characters, and an encoded content id no longer matches the
	 * `cid:` reference in the HTML.
	 */
	public const CID_PATTERN = '/^[a-z_]+\.[0-9a-f]{8}@durabl\.net$/D';

	/** The type of every image. */
	public const TYPE = 'image/png';

	/** Display size of a map; the PNG is twice as large, 1096×598. */
	public const MAP_WIDTH  = 548;
	public const MAP_HEIGHT = 299;

	/** Display height of a focus map in the same slot (the PNG is 1096×596). */
	public const FOCUS_MAP_HEIGHT = 298;

	/** Corner radius of the map card, in pixels, from the design. */
	public const MAP_RADIUS = 16;

	/** Corner radius of a focus map's card (the sign-in and passkey designs), in pixels. */
	public const FOCUS_MAP_RADIUS = 12;

	/** Display size of a sparkline; the PNG is 304×74. */
	public const SPARKLINE_WIDTH  = 151;
	public const SPARKLINE_HEIGHT = 37;

	/**
	 * Memory one sparkline render may need, in bytes: four times the measured peak growth of
	 * one render, about 0.5 MiB on PHP 8.1 with zlib's level 9 state included
	 * (`EmailGraphicsTest::test_one_sparkline_render_stays_within_the_memory_budget`). With less
	 * headroom than this under `memory_limit` the sparkline is skipped.
	 */
	public const SPARKLINE_MEMORY_BUDGET = 2097152;

	private const COUNTRY_PATTERN = '/^[A-Z]{2}$/D';

	private const MIN_SERIES    = 2;
	private const MAX_SERIES    = 48;
	private const MIN_COUNTRIES = 1;
	private const MAX_COUNTRIES = 50;

	/** @var MapRenderer */
	private $maps;

	/** @var SparklineRenderer */
	private $sparklines;

	/** @var FocusMapRenderer|null */
	private $focus;

	public function __construct( MapRenderer $maps, SparklineRenderer $sparklines, ?FocusMapRenderer $focus = null ) {
		$this->maps       = $maps;
		$this->sparklines = $sparklines;
		$this->focus      = $focus;
	}

	/**
	 * The world map with each listed country filled by its value (section 4).
	 *
	 * @param mixed $entries A list of 1 to 50 `{country, value}` with distinct codes.
	 * @return Image|null
	 */
	public function choropleth_map( $entries ): ?array {
		try {
			$valid = self::country_values( $entries );
			if ( null === $valid ) {
				return null;
			}

			return self::image( self::MAP_SLOT, $this->maps->choropleth( $valid ) );
		} catch ( \Throwable $throwable ) {
			self::log_failure( self::MAP_SLOT );
			return null;
		}
	}

	/**
	 * The world map with one country in the accent colour (section 5).
	 *
	 * @param mixed $country An ISO 3166-1 alpha-2 code.
	 * @return Image|null
	 */
	public function highlight_map( $country ): ?array {
		try {
			if ( ! is_string( $country ) || 1 !== preg_match( self::COUNTRY_PATTERN, $country ) ) {
				return null;
			}

			return self::image( self::MAP_SLOT, $this->maps->highlight( $country ) );
		} catch ( \Throwable $throwable ) {
			self::log_failure( self::MAP_SLOT );
			return null;
		}
	}

	/**
	 * The map zoomed to one country with a pin on the place, or on the country's default pin pixel
	 * without a usable place (section 5.2). Null for no image, a place outside the view or off the
	 * country as the map draws it included: the caller falls back to {@see self::highlight_map()}.
	 *
	 * The file comes from the image host ({@see FocusMapFiles}), so ask for it only where the email is
	 * built after the response or in cron.
	 *
	 * @param mixed $country      An ISO 3166-1 alpha-2 code.
	 * @param mixed $latitude_e4  The place's latitude in ten-thousandths of a degree.
	 * @param mixed $longitude_e4 The place's longitude in ten-thousandths of a degree.
	 * @return Image|null
	 */
	public function focus_map( $country, $latitude_e4 = null, $longitude_e4 = null ): ?array {
		try {
			if ( null === $this->focus || ! is_string( $country ) || 1 !== preg_match( self::COUNTRY_PATTERN, $country ) ) {
				return null;
			}
			$placed = is_int( $latitude_e4 ) && is_int( $longitude_e4 );

			$image = self::image( self::MAP_SLOT, $this->focus->render( $country, $placed ? $latitude_e4 : null, $placed ? $longitude_e4 : null ) );
			if ( null !== $image ) {
				$image['height'] = self::FOCUS_MAP_HEIGHT;
			}

			return $image;
		} catch ( \Throwable $throwable ) {
			self::log_failure( self::MAP_SLOT );
			return null;
		}
	}

	/**
	 * The sparkline of a series for one KPI slot (section 6).
	 *
	 * Draw it only where cron builds the email, never in a visitor's request.
	 *
	 * @param string $slot   A `sparkline_*` slot of {@see self::SLOTS}.
	 * @param mixed  $series 2 to 48 values.
	 * @return Image|null
	 */
	public function sparkline( string $slot, $series ): ?array {
		try {
			if ( ! self::is_sparkline_slot( $slot ) || ! self::is_series( $series ) ) {
				return null;
			}
			$headroom = $this->memory_headroom();
			if ( null !== $headroom && $headroom < self::SPARKLINE_MEMORY_BUDGET ) {
				return null;
			}

			return self::image( $slot, $this->sparklines->render( array_values( $series ) ) );
		} catch ( \Throwable $throwable ) {
			self::log_failure( $slot );
			return null;
		}
	}

	/**
	 * Whether `$image` is a valid image of `$slot` as this class answers it: a known slot, its
	 * file name, the PNG type, a content id that passes {@see self::CID_PATTERN} and starts with
	 * the slot, non-empty content and the slot's display size.
	 *
	 * @param mixed $image
	 * @phpstan-assert-if-true Image $image
	 */
	public static function is_image( string $slot, $image ): bool {
		if ( ! is_array( $image ) || ! in_array( $slot, self::SLOTS, true ) ) {
			return false;
		}

		list( $width, $height ) = self::size( $slot );
		$image_width            = $image['width'] ?? null;
		$image_height           = $image['height'] ?? null;

		return self::is_attachment( $image )
			&& $slot . '.png' === $image['filename']
			&& $width === $image_width
			&& ( $height === $image_height || ( self::MAP_SLOT === $slot && self::FOCUS_MAP_HEIGHT === $image_height ) );
	}

	/**
	 * Whether an email attachment is a valid inline image (S4): a content id that passes
	 * {@see self::CID_PATTERN}, the file name `<slot>.png` of a known slot named by the
	 * content id, the PNG type and non-empty content.
	 *
	 * @param array<string, mixed> $attachment
	 */
	public static function is_attachment( array $attachment ): bool {
		$cid      = $attachment['cid'] ?? null;
		$filename = $attachment['filename'] ?? null;
		$content  = $attachment['content'] ?? null;
		if ( ! is_string( $cid ) || ! is_string( $filename ) || ! is_string( $content ) || '' === $content ) {
			return false;
		}
		if ( 1 !== preg_match( self::CID_PATTERN, $cid ) || self::TYPE !== ( $attachment['type'] ?? null ) ) {
			return false;
		}

		$slot = substr( $cid, 0, (int) strpos( $cid, '.' ) );

		return in_array( $slot, self::SLOTS, true ) && $slot . '.png' === $filename;
	}

	/** Whether `$slot` is one of the sparkline slots. */
	public static function is_sparkline_slot( string $slot ): bool {
		return self::MAP_SLOT !== $slot && in_array( $slot, self::SLOTS, true );
	}

	/**
	 * The memory left under `memory_limit` in bytes, or null when there is no limit. The
	 * usage is what PHP has taken from the system, which is what the limit is checked against.
	 * A test overrides it.
	 */
	protected function memory_headroom(): ?int {
		$limit = (int) wp_convert_hr_to_bytes( (string) ini_get( 'memory_limit' ) );
		if ( $limit < 0 ) {
			return null;
		}

		return $limit - memory_get_usage( true );
	}

	/**
	 * The slot array of an image, or null without one.
	 *
	 * @return Image|null
	 */
	private static function image( string $slot, ?string $png ): ?array {
		if ( null === $png || '' === $png ) {
			return null;
		}

		$cid = $slot . '.' . bin2hex( random_bytes( 4 ) ) . '@durabl.net';
		if ( 1 !== preg_match( self::CID_PATTERN, $cid ) ) {
			return null;
		}

		list( $width, $height ) = self::size( $slot );

		return array(
			'cid'      => $cid,
			'content'  => $png,
			'filename' => $slot . '.png',
			'type'     => self::TYPE,
			'width'    => $width,
			'height'   => $height,
		);
	}

	/**
	 * The display size of a slot's image.
	 *
	 * @return array{0: int, 1: int}
	 */
	private static function size( string $slot ): array {
		return self::MAP_SLOT === $slot
			? array( self::MAP_WIDTH, self::MAP_HEIGHT )
			: array( self::SPARKLINE_WIDTH, self::SPARKLINE_HEIGHT );
	}

	/**
	 * The entries as `{country, value}` when they are valid (section 2), else null.
	 *
	 * @param mixed $entries
	 * @return array<int, array{country: string, value: int|float}>|null
	 */
	private static function country_values( $entries ): ?array {
		if ( ! is_array( $entries ) || count( $entries ) < self::MIN_COUNTRIES || count( $entries ) > self::MAX_COUNTRIES ) {
			return null;
		}

		$valid = array();
		$seen  = array();
		foreach ( $entries as $entry ) {
			$country = is_array( $entry ) ? ( $entry['country'] ?? null ) : null;
			$value   = is_array( $entry ) ? ( $entry['value'] ?? null ) : null;
			if ( ! is_string( $country ) || 1 !== preg_match( self::COUNTRY_PATTERN, $country ) || ! Values::is_value( $value ) || isset( $seen[ $country ] ) ) {
				return null;
			}
			$seen[ $country ] = true;
			$valid[]          = array(
				'country' => $country,
				'value'   => $value,
			);
		}

		return $valid;
	}

	/**
	 * Whether `$series` is 2 to 48 valid values.
	 *
	 * @param mixed $series
	 * @phpstan-assert-if-true array<int|float> $series
	 */
	private static function is_series( $series ): bool {
		if ( ! is_array( $series ) || count( $series ) < self::MIN_SERIES || count( $series ) > self::MAX_SERIES ) {
			return false;
		}
		foreach ( $series as $value ) {
			if ( ! Values::is_value( $value ) ) {
				return false;
			}
		}

		return true;
	}

	/** Log a drawing error by slot only: the input may hold visitor data. */
	private static function log_failure( string $slot ): void {
		try {
			Logger::log_warning( 'An email image could not be drawn.', array( 'kind' => $slot ) );
		} catch ( \Throwable $throwable ) {
			// The email goes out without the image either way.
			unset( $throwable );
		}
	}
}
