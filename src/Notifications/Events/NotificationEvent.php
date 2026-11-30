<?php

namespace Durabl\Plugin\Notifications\Events;

use Durabl\Plugin\Notifications\InstallationLocale;

defined( 'ABSPATH' ) || exit;

/**
 * One notification, as the delivery layer sees it: which event happened and the
 * facts the email is built from. Immutable.
 *
 * The `data` fields are the contract {@see EventCatalogue::data_contract()} names for
 * the event. They are shared with the Trafficmind panel — its connected transport
 * receives `{event, data, test?}` and renders its own template from them — and with the
 * template author, so a producer fills exactly those fields: no secrets, no markup, no
 * finding detail.
 */
final class NotificationEvent {

	/** @var string */
	private $id;

	/** @var array<string,mixed> */
	private $data;

	/** @var bool */
	private $test;

	/**
	 * Build an event.
	 *
	 * @param string              $id   An {@see EventCatalogue} event id.
	 * @param array<string,mixed> $data The event's fields.
	 * @param bool                $test Whether this is a delivery test, not a real event.
	 */
	public function __construct( string $id, array $data = array(), bool $test = false ) {
		$this->id   = $id;
		$this->data = $data;
		$this->test = $test;
	}

	public function id(): string {
		return $this->id;
	}

	/**
	 * The event's fields.
	 *
	 * @return array<string,mixed>
	 */
	public function data(): array {
		return $this->data;
	}

	public function is_test(): bool {
		return $this->test;
	}

	/**
	 * A copy carrying more fields; an existing field of the same name is kept.
	 *
	 * @param array<string,mixed> $defaults
	 */
	public function with_defaults( array $defaults ): self {
		return new self( $this->id, $this->data + $defaults, $this->test );
	}

	/**
	 * A copy with other fields.
	 *
	 * @param array<string,mixed> $data
	 */
	public function with_data( array $data ): self {
		return new self( $this->id, $data, $this->test );
	}

	/**
	 * The wire form the connected transport sends, with the installation's locale: the language the
	 * local copy is worded in ({@see InstallationLocale}), not that of the blog or account that raised it.
	 *
	 * A test is the panel's test shape: no event id and the site identity only. Every other
	 * field goes as it is: the data is the shared contract (spec D2), except an empty link
	 * ({@see self::without_empty_links()}).
	 *
	 * @return array{event:string,data:array<string,mixed>,locale:string,test?:bool}
	 */
	public function to_wire(): array {
		if ( $this->test ) {
			$data = array(
				'site_name' => (string) ( $this->data['site_name'] ?? '' ),
				'site_url'  => (string) ( $this->data['site_url'] ?? '' ),
			);
			if ( '' !== (string) ( $this->data['report_url'] ?? '' ) ) {
				$data['report_url'] = (string) $this->data['report_url'];
			}

			return array(
				'event'  => '',
				'data'   => $data,
				'locale' => InstallationLocale::locale(),
				'test'   => true,
			);
		}

		return array(
			'event'  => $this->id,
			'data'   => self::without_empty_links( $this->data ),
			'locale' => InstallationLocale::locale(),
		);
	}

	/**
	 * The data without its empty links, at any depth.
	 *
	 * A link field is named `*_url` and is a `uri` in the contract, which has no null and
	 * refuses an empty string. A producer or the dispatcher leaves a link empty when its host is
	 * not the site's saved one ({@see \Durabl\Plugin\Tools\OriginAuth::url_has_saved_host()}),
	 * and an empty link means "no link" to both copies of the email. So an empty `*_url` field is
	 * left off the wire rather than sent as ''. Every other value goes as it is.
	 *
	 * @param array<mixed> $data
	 * @return array<mixed>
	 */
	private static function without_empty_links( array $data ): array {
		$list = array_keys( $data ) === range( 0, count( $data ) - 1 );
		foreach ( $data as $key => $value ) {
			if ( is_array( $value ) ) {
				$data[ $key ] = self::without_empty_links( $value );
			} elseif ( '' === $value && is_string( $key ) && '_url' === substr( $key, -4 ) ) {
				unset( $data[ $key ] );
			}
		}

		return $list ? array_values( $data ) : $data;
	}
}
