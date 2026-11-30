<?php
/**
 * Attack rate alert for site administrators: the firewall blocked more attacks
 * in a window than the configured threshold allows.
 *
 * Expects `$data` from {@see \Durabl\Plugin\Notifications\Report\AttackRateReport::template()}:
 * `site`, `footer_reason`, `blocked` (attacks in the window),
 * `window_start` and `window_end` (UTC "H:i"), `threshold`, `window_minutes`,
 * `source_ips`, `countries`, `top_type` (`name`, `requests`), and the row lists
 * `attack_types` (`type`, `requests`), `top_ips` (`ip`, `country_code`,
 * `country`, `requests`), `top_urls` (`url`, `requests`) and `recent_requests`
 * (`time`, `lines`: address and country, rule, path), and the real links. An empty list
 * drops its section.
 */

defined( 'ABSPATH' ) || exit;

$durabl_count = static function ( $value ): string {
	return number_format_i18n( (int) $value );
};

$durabl_rows = static function ( string $key, callable $row ) use ( $data ): array {
	return array_map( $row, $data[ $key ] ?? array() );
};

$durabl_requests_column = array(
	'label' => __( 'Requests', 'durabl' ),
	'align' => 'right',
);

// One translatable sentence; the blocked count is cut out of it afterwards to be set in bold.
$durabl_intro = explode(
	"\x01",
	sprintf(
		/* translators: 1: number of blocked attacks (e.g. "4,812 attacks"), 2: window start (UTC), 3: window end (UTC), 4: attack threshold (e.g. "500 attacks"), 5: threshold window (e.g. "10 minutes"). */
		__( 'The firewall blocked %1$s between %2$s and %3$s UTC, above your threshold of %4$s per %5$s. No action is required', 'durabl' ),
		"\x01",
		$data['window_start'],
		$data['window_end'],
		sprintf(
			/* translators: %s: number of attacks. */
			_n( '%s attack', '%s attacks', (int) $data['threshold'], 'durabl' ),
			$durabl_count( $data['threshold'] )
		),
		sprintf(
			/* translators: %s: number of minutes. */
			_n( '%s minute', '%s minutes', (int) $data['window_minutes'], 'durabl' ),
			$durabl_count( $data['window_minutes'] )
		)
	),
	2
) + array( '', '' );

return array(
	'subject'       => sprintf(
		/* translators: 1: the site's host, 2: number of blocked requests. */
		_n( '[%1$s] Attack rate exceeded threshold: %2$s request blocked', '[%1$s] Attack rate exceeded threshold: %2$s requests blocked', (int) $data['blocked'], 'durabl' ),
		$data['site'],
		$durabl_count( $data['blocked'] )
	),
	'heading'       => __( 'Attack rate above threshold', 'durabl' ),
	'intro'         => $durabl_intro[0],
	'intro_strong'  => sprintf(
		/* translators: %s: number of blocked attacks. */
		_n( '%s attack', '%s attacks', (int) $data['blocked'], 'durabl' ),
		$durabl_count( $data['blocked'] )
	),
	'intro_after'   => $durabl_intro[1],
	'footer_reason' => (string) $data['footer_reason'],
	'kpis'          => array_values(
		array_filter(
			array(
				array(
					'label'   => __( 'Blocked attacks', 'durabl' ),
					'value'   => $durabl_count( $data['blocked'] ),
					/* translators: 1: window start (UTC), 2: window end (UTC). */
					'caption' => sprintf( __( '%1$s – %2$s UTC', 'durabl' ), $data['window_start'], $data['window_end'] ),
				),
				null !== ( $data['source_ips'] ?? null ) ? array(
					'label'   => __( 'Source IPs', 'durabl' ),
					'value'   => $durabl_count( $data['source_ips'] ),
					/* translators: %s: number of countries. */
					'caption' => (int) ( $data['countries'] ?? 0 ) > 0 ? sprintf( _n( 'from %s country', 'from %s countries', (int) $data['countries'], 'durabl' ), $durabl_count( $data['countries'] ) ) : '',
				) : null,
				! empty( $data['top_type'] ) ? array(
					'label'   => __( 'Top attack type', 'durabl' ),
					'value'   => $data['top_type']['name'],
					/* translators: %s: number of requests. */
					'caption' => sprintf( _n( '%s request', '%s requests', (int) $data['top_type']['requests'], 'durabl' ), $durabl_count( $data['top_type']['requests'] ) ),
				) : null,
			)
		)
	),
	'tables'        => array(
		'attack_types'    => array(
			'columns' => array(
				array( 'label' => __( 'Attack type', 'durabl' ) ),
				array_merge( $durabl_requests_column, array( 'width' => 99 ) ),
			),
			'rows'    => $durabl_rows(
				'attack_types',
				static function ( array $row ) use ( $durabl_count ): array {
					return array( $row['type'], $durabl_count( $row['requests'] ) );
				}
			),
		),
		'top_ips'         => array(
			'columns' => array(
				array(
					'label' => __( 'IP address', 'durabl' ),
					'muted' => true,
				),
				array( 'label' => __( 'Country', 'durabl' ) ),
				$durabl_requests_column,
			),
			'rows'    => $durabl_rows(
				'top_ips',
				static function ( array $row ) use ( $durabl_count ): array {
					return array(
						$row['ip'],
						array(
							'text' => $row['country'],
							'flag' => $row['country_code'],
						),
						$durabl_count( $row['requests'] ),
					);
				}
			),
		),
		'top_urls'        => array(
			'columns' => array(
				array(
					'label'    => __( 'URL', 'durabl' ),
					'truncate' => true,
				),
				$durabl_requests_column,
			),
			'rows'    => $durabl_rows(
				'top_urls',
				static function ( array $row ) use ( $durabl_count ): array {
					return array( $row['url'], $durabl_count( $row['requests'] ) );
				}
			),
		),
		'recent_requests' => array(
			'columns' => array(
				array(
					'label' => __( 'Time (UTC)', 'durabl' ),
					'width' => 137,
				),
				array(
					'label'    => __( 'Request', 'durabl' ),
					'truncate' => true,
				),
			),
			'rows'    => $durabl_rows(
				'recent_requests',
				static function ( array $row ): array {
					return array(
						array(
							'text'   => $row['time'],
							'valign' => 'top',
						),
						array( 'lines' => $row['lines'] ),
					);
				}
			),
		),
	),
	'data'          => array(
		'top_ips_more_url'         => ! empty( $data['top_ips'] ) ? (string) ( $data['top_ips_url'] ?? '' ) : '',
		'top_urls_more_url'        => ! empty( $data['top_urls'] ) ? (string) ( $data['top_urls_url'] ?? '' ) : '',
		'recent_requests_more_url' => ! empty( $data['recent_requests'] ) ? (string) ( $data['recent_requests_url'] ?? '' ) : '',
		'attack_types_title'       => __( 'Attack types', 'durabl' ),
		'top_ips_title'            => __( 'Top source IPs', 'durabl' ),
		'top_urls_title'           => __( 'Top targeted URLs', 'durabl' ),
		'recent_requests_title'    => __( 'Recently blocked requests', 'durabl' ),
		'view_all'                 => __( 'View all', 'durabl' ),
		'settings_label'           => __( 'Alert settings', 'durabl' ),
		'events_label'             => __( 'View firewall events', 'durabl' ),
	),
);
