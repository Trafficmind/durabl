<?php

namespace Durabl\Plugin\Notifications\Events\Firewall;

use Durabl\Plugin\Notifications\Events\EventCatalogue;
use Durabl\Plugin\Notifications\Events\Login\LoginEventFacts;
use Durabl\Plugin\Notifications\Events\NotificationEvent;

defined( 'ABSPATH' ) || exit;

/**
 * The firewall alerts the panel sees at the edge (spec D18): `firewall.attack_threshold` (#4) and `firewall.ip_blocked` (#6)
 * for traffic the local pipeline never sees. The panel notices the event and sends its facts in a signed webhook
 * ({@see \Durabl\Plugin\Service\WebhookService}); this class turns them into the events, and the plugin sends both copies
 * through its own dispatcher (switches, availability, alert limit, summary, channels), so the panel mails nothing itself.
 *
 * The payload is authenticated but still read field by field: only the event's contract fields
 * ({@see EventCatalogue::data_contract()}) of the expected types and bounds are kept, anything else is dropped, and a
 * payload without its required facts is refused as a whole (`null`), so a panel change can never put an unknown or
 * secret-shaped value on either copy.
 */
final class EdgeFirewallEvents {

	/** Webhook event type: one attack window over the threshold. `data` is the event's data. */
	public const WEBHOOK_ATTACK_THRESHOLD = 'notification.attack_threshold';

	/** Webhook event type: the new AI Bot Detection bans of the last five minutes. `data` is `{bans: [...]}`. */
	public const WEBHOOK_IP_BLOCKED = 'notification.ip_blocked';

	/** Bans one webhook may carry. */
	public const MAX_BANS = 50;

	/** Rows a top list may carry. */
	private const MAX_ROWS = 50;

	/** Longest plain-text value kept. */
	private const MAX_TEXT = 200;

	/**
	 * The webhook event types this class reads.
	 *
	 * @return string[]
	 */
	public static function types(): array {
		return array( self::WEBHOOK_ATTACK_THRESHOLD, self::WEBHOOK_IP_BLOCKED );
	}

	/**
	 * The events a webhook carries, or null when its payload is malformed.
	 *
	 * @param array<string,mixed> $data
	 * @return NotificationEvent[]|null
	 */
	public static function from_webhook( string $type, array $data ): ?array {
		if ( self::WEBHOOK_ATTACK_THRESHOLD === $type ) {
			$event = self::attack( $data );

			return null === $event ? null : array( $event );
		}
		if ( self::WEBHOOK_IP_BLOCKED !== $type ) {
			return null;
		}

		$bans = $data['bans'] ?? null;
		if ( ! is_array( $bans ) || array() === $bans || count( $bans ) > self::MAX_BANS ) {
			return null;
		}
		$events = array();
		foreach ( $bans as $ban ) {
			$event = is_array( $ban ) ? self::ban( $ban ) : null;
			if ( null === $event ) {
				return null;
			}
			$events[] = $event;
		}

		return $events;
	}

	/**
	 * One attack-threshold event from its payload, or null.
	 *
	 * @param array<string,mixed> $data
	 */
	private static function attack( array $data ): ?NotificationEvent {
		$attacks   = self::int( $data['attacks'] ?? null, 1, PHP_INT_MAX );
		$threshold = self::int( $data['threshold'] ?? null, EventCatalogue::ATTACKS_MIN, EventCatalogue::ATTACKS_MAX );
		$minutes   = self::int( $data['window_minutes'] ?? null, EventCatalogue::MINUTES_MIN, EventCatalogue::MINUTES_MAX );
		$at        = self::time( $data['occurred_at'] ?? null );
		if ( null === $attacks || null === $threshold || null === $minutes || null === $at ) {
			return null;
		}

		$out = array(
			'attacks'        => $attacks,
			'threshold'      => $threshold,
			'window_minutes' => $minutes,
			'top_layers'     => self::rows(
				$data['top_layers'] ?? array(),
				static function ( array $row ): ?array {
					$layer = self::text( $row['layer'] ?? null, 64 );
					$count = self::int( $row['count'] ?? null, 0, PHP_INT_MAX );

					return '' === $layer || null === $count ? null : array(
						'layer' => $layer,
						'count' => $count,
					);
				}
			),
			'top_ips'        => self::rows(
				$data['top_ips'] ?? array(),
				static function ( array $row ): ?array {
					$ip    = self::ip( $row['ip'] ?? null );
					$count = self::int( $row['count'] ?? null, 0, PHP_INT_MAX );
					if ( '' === $ip || null === $count ) {
						return null;
					}
					$out     = array( 'ip' => $ip );
					$country = self::country( $row['country'] ?? null );
					if ( '' !== $country ) {
						$out['country'] = $country;
					}
					$out['count'] = $count;

					return $out;
				}
			),
			'top_urls'       => self::rows(
				$data['top_urls'] ?? array(),
				static function ( array $row ): ?array {
					$path  = self::path( $row['path'] ?? null );
					$count = self::int( $row['count'] ?? null, 0, PHP_INT_MAX );

					return '' === $path || null === $count ? null : array(
						'path'  => $path,
						'count' => $count,
					);
				}
			),
			'recent_blocked' => self::rows(
				array_slice( (array) ( $data['recent_blocked'] ?? array() ), 0, 5 ),
				static function ( array $row ): ?array {
					$at     = self::time( $row['at'] ?? null );
					$ip     = self::ip( $row['ip'] ?? null );
					$reason = self::text( $row['reason'] ?? null, 64 );
					if ( null === $at || '' === $ip || '' === $reason ) {
						return null;
					}
					$out     = array(
						'at'     => $at,
						'ip'     => $ip,
						'reason' => $reason,
					);
					$country = self::country( $row['country'] ?? null );
					$detail  = self::text( $row['detail'] ?? null, 500 );
					$path    = self::path( $row['path'] ?? null );
					if ( '' !== $country ) {
						$out['country'] = $country;
					}
					if ( '' !== $detail ) {
						$out['detail'] = $detail;
					}
					if ( '' !== $path ) {
						$out['path'] = $path;
					}

					return $out;
				}
			),
		);
		foreach ( array( 'source_ips', 'countries' ) as $field ) {
			$value = self::int( $data[ $field ] ?? null, 0, PHP_INT_MAX );
			if ( null !== $value ) {
				$out[ $field ] = $value;
			}
		}
		$out['occurred_at'] = $at;

		return new NotificationEvent( EventCatalogue::FIREWALL_ATTACK_LIMIT, $out );
	}

	/**
	 * One ban event from its payload row, or null.
	 *
	 * @param array<string,mixed> $ban
	 */
	private static function ban( array $ban ): ?NotificationEvent {
		$ip    = self::ip( $ban['ip'] ?? null );
		$layer = self::text( $ban['layer'] ?? null, 64 );
		$at    = self::time( $ban['occurred_at'] ?? null );
		if ( '' === $ip || '' === $layer || null === $at ) {
			return null;
		}

		$duration = self::int( $ban['duration'] ?? null, 0, PHP_INT_MAX );

		return ( new NotificationEvent(
			EventCatalogue::FIREWALL_IP_BLOCKED,
			array(
				'ip'          => $ip,
				'layer'       => $layer,
				'rule'        => self::text( $ban['rule'] ?? null, self::MAX_TEXT ),
				'duration'    => null === $duration ? 0 : $duration,
				'path'        => self::path( $ban['path'] ?? null ),
				'country'     => self::country( $ban['country'] ?? null ),
				'network'     => self::text( $ban['network'] ?? null, self::MAX_TEXT ),
				'occurred_at' => $at,
			)
		) )->with_addresses( array( '' => $ip ) );
	}

	/**
	 * A list of rows, each read by `$read`; a row it refuses is left out.
	 *
	 * @param mixed                                       $rows
	 * @param callable(array<string,mixed>): (array<string,mixed>|null) $read
	 * @return array<int,array<string,mixed>>
	 */
	private static function rows( $rows, callable $read ): array {
		$out = array();
		foreach ( is_array( $rows ) ? array_slice( $rows, 0, self::MAX_ROWS ) : array() as $row ) {
			$kept = is_array( $row ) ? $read( $row ) : null;
			if ( null !== $kept ) {
				$out[] = $kept;
			}
		}

		return $out;
	}

	/**
	 * An integer within bounds, or null (a numeric string is not one).
	 *
	 * @param mixed $value
	 */
	private static function int( $value, int $min, int $max ): ?int {
		if ( ! is_int( $value ) || $value < $min || $value > $max ) {
			return null;
		}

		return $value;
	}

	/**
	 * A UTC mysql timestamp, or null.
	 *
	 * @param mixed $value
	 */
	private static function time( $value ): ?string {
		return is_string( $value ) && 1 === preg_match( '/^\d{4}-\d{2}-\d{2} \d{2}:\d{2}:\d{2}$/', $value ) ? $value : null;
	}

	/**
	 * One line of plain text, control characters and markup out, cut to `$max` characters.
	 *
	 * @param mixed $value
	 */
	private static function text( $value, int $max ): string {
		if ( ! is_string( $value ) ) {
			return '';
		}
		$text = trim( (string) preg_replace( '/[\x00-\x1F\x7F<>\s]+/', ' ', $value ) );

		return function_exists( 'mb_substr' ) ? mb_substr( $text, 0, $max, 'UTF-8' ) : (string) substr( $text, 0, $max );
	}

	/**
	 * A valid IP address, or ''.
	 *
	 * @param mixed $value
	 */
	private static function ip( $value ): string {
		if ( ! is_string( $value ) || false === filter_var( $value, FILTER_VALIDATE_IP ) ) {
			return '';
		}

		// Shortened while Anonymize IP is on, as the local alerts print an address.
		return LoginEventFacts::ip( $value );
	}

	/**
	 * An ISO country code, or ''.
	 *
	 * @param mixed $value
	 */
	private static function country( $value ): string {
		return is_string( $value ) && 1 === preg_match( '/^[A-Z]{2}$/', $value ) ? $value : '';
	}

	/**
	 * A request path without its query (spec D8), or ''.
	 *
	 * @param mixed $value
	 */
	private static function path( $value ): string {
		$path = self::text( $value, self::MAX_TEXT );
		if ( '' === $path || '/' !== $path[0] ) {
			return '';
		}
		$query = strpos( $path, '?' );

		return false === $query ? $path : (string) substr( $path, 0, $query );
	}
}
