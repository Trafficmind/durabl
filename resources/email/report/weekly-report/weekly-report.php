<?php
/**
 * Weekly report: how the site was used over the reported week, compared with
 * the week before.
 *
 * Expects `$data` with `site`, `site_host`, `period` (already formatted),
 * `kpis` (`requests`, `visitors`, `bandwidth` in bytes, `cache_ratio` and
 * `response_time` in ms, `blocked_requests`, each `value`, `change` in percent,
 * `trend` `up`/`down`), `daily` (`day`, `requests`,
 * `visitors`), `hourly` (24 average request counts, 00:00 first), the row lists
 * `top_pages`, `top_countries`, `top_referrers`, `visitors_bots`, `responses`
 * and `slowest_pages`. The links `traffic_url`, `settings_url`, `top_pages_url`,
 * `top_referrers_url` and `slowest_pages_url` are optional: an empty one drops its
 * button or "View all" link.
 * An empty list drops its section. `graphics` may carry the `map` image and the
 * `sparkline_requests`, `sparkline_visitors`, `sparkline_bytes`, `sparkline_cache`,
 * `sparkline_blocked` and `sparkline_page_load` images from
 * `Notifications\Graphics\EmailGraphics`; the renderer embeds them.
 */

defined( 'ABSPATH' ) || exit;

$durabl_count = static function ( $value ): string {
	return number_format_i18n( (int) $value );
};

$durabl_compact = static function ( $value ) use ( $durabl_count ): string {
	$value = (int) $value;
	if ( $value < 1000 ) {
		return $durabl_count( $value );
	}

	/* translators: %s: a number in thousands, e.g. 6.4. */
	return sprintf( __( '%sK', 'durabl' ), number_format_i18n( $value / 1000, 1 ) );
};

$durabl_percent = static function ( $value ) use ( $durabl_count ): string {
	/* translators: %s: a share, in percent. */
	return sprintf( __( '%s%%', 'durabl' ), $durabl_count( $value ) );
};

$durabl_ms = static function ( $value ) use ( $durabl_count ): string {
	/* translators: %s: a duration in milliseconds. */
	return sprintf( __( '%s ms', 'durabl' ), $durabl_count( $value ) );
};

$durabl_kpi = static function ( string $label, string $value, array $durabl_figure, string $sparkline, bool $lower_is_better = false ) use ( $durabl_count ): ?array {
	if ( ! isset( $durabl_figure['value'] ) ) {
		return null;
	}
	$change = '';
	if ( isset( $durabl_figure['change_text'] ) ) {
		$change = (string) $durabl_figure['change_text'];
	} elseif ( isset( $durabl_figure['change'] ) ) {
		/* translators: %s: change against the previous period, in percent. */
		$change = sprintf( __( '%s%%', 'durabl' ), $durabl_count( abs( (int) $durabl_figure['change'] ) ) );
	}

	return array(
		'label'           => $label,
		'value'           => $value,
		'change'          => $change,
		'trend'           => (string) ( $durabl_figure['trend'] ?? '' ),
		'lower_is_better' => $lower_is_better,
		'sparkline'       => $sparkline,
	);
};

$durabl_rows = static function ( string $key, callable $row ) use ( $data ): array {
	return array_map( $row, $data[ $key ] ?? array() );
};

// More than a week of days (a monthly report) fits the card only with narrow, unlabelled bars,
// dated by six day-of-month marks under the groups they stand for.
$durabl_days        = $data['daily'] ?? array();
$durabl_long_period = count( $durabl_days ) > 7;
$durabl_day_axis    = array();
if ( $durabl_long_period ) {
	for ( $durabl_mark = 0; $durabl_mark < 6; $durabl_mark++ ) {
		$durabl_day_axis[] = (string) ( $durabl_days[ (int) floor( $durabl_mark * count( $durabl_days ) / 6 ) ]['date'] ?? '' );
	}
}

$durabl_figures = $data['kpis'] ?? array();
$durabl_figure  = static function ( string $key ) use ( $durabl_figures ): array {
	return $durabl_figures[ $key ] ?? array();
};

$durabl_bot_types = array(
	'people'          => __( 'People', 'durabl' ),
	'verified_bots'   => __( 'Verified bots', 'durabl' ),
	'ai_crawlers'     => __( 'AI crawlers', 'durabl' ),
	'unverified_bots' => __( 'Unverified bots', 'durabl' ),
);

$durabl_hours = array();
foreach ( array_values( $data['hourly'] ?? array() ) as $durabl_requests ) {
	$durabl_hours[] = array( 'values' => array( array( 'value' => $durabl_requests ) ) );
}

$durabl_with_visitors = false;
foreach ( $data['daily'] ?? array() as $durabl_day ) {
	$durabl_with_visitors = $durabl_with_visitors || isset( $durabl_day['visitors'] );
}

$durabl_timed_pages = false;
foreach ( $data['top_pages'] ?? array() as $durabl_top_page ) {
	$durabl_timed_pages = $durabl_timed_pages || isset( $durabl_top_page['avg_ms'] );
}

$durabl_page_columns = array(
	array( 'label' => __( 'Page', 'durabl' ) ),
	array(
		'label' => __( 'Requests', 'durabl' ),
		'align' => 'right',
		'muted' => true,
	),
);
if ( $durabl_timed_pages ) {
	$durabl_page_columns[] = array(
		'label' => __( 'Avg. page load', 'durabl' ),
		'align' => 'right',
	);
}

$durabl_share_column = array(
	'label' => __( 'Share', 'durabl' ),
	'align' => 'right',
	'width' => 74,
);

return array(
	'subject'       => (string) ( $data['subject'] ?? sprintf(
		/* translators: 1: the site's host, 2: the reported week. */
		__( '[%1$s] Weekly traffic report — %2$s', 'durabl' ),
		$data['site_host'] ?? $data['site'],
		$data['period']
	) ),
	'heading'       => (string) ( $data['heading'] ?? sprintf(
		/* translators: %s: the reported week. */
		__( 'Weekly report for %s', 'durabl' ),
		$data['period']
	) ),
	'intro'         => (string) ( $data['intro'] ?? sprintf(
		/* translators: %s: the site's host name. */
		__( 'How %s was used last week, compared with the week before.', 'durabl' ),
		$data['site_host']
	) ),
	'footer_reason' => (string) ( $data['footer_reason'] ?? sprintf(
		/* translators: %s: the site's host name. */
		__( 'you are an administrator of %s', 'durabl' ),
		$data['site_host']
	) ),
	'kpis'          => array_values(
		array_filter(
			array(
				$durabl_kpi( __( 'Requests', 'durabl' ), $durabl_count( $durabl_figure( 'requests' )['value'] ?? 0 ), $durabl_figure( 'requests' ), 'sparkline_requests' ),
				$durabl_kpi( __( 'Visitors', 'durabl' ), $durabl_count( $durabl_figure( 'visitors' )['value'] ?? 0 ), $durabl_figure( 'visitors' ), 'sparkline_visitors' ),
				$durabl_kpi( __( 'Bandwidth', 'durabl' ), (string) size_format( (int) ( $durabl_figure( 'bandwidth' )['value'] ?? 0 ), 1 ), $durabl_figure( 'bandwidth' ), 'sparkline_bytes' ),
				$durabl_kpi( __( 'Served from cache', 'durabl' ), $durabl_percent( $durabl_figure( 'cache_ratio' )['value'] ?? 0 ), $durabl_figure( 'cache_ratio' ), 'sparkline_cache' ),
				$durabl_kpi( __( 'Blocked requests', 'durabl' ), $durabl_count( $durabl_figure( 'blocked_requests' )['value'] ?? 0 ), $durabl_figure( 'blocked_requests' ), 'sparkline_blocked' ),
				$durabl_kpi( __( 'Avg. response time', 'durabl' ), $durabl_ms( $durabl_figure( 'response_time' )['value'] ?? 0 ), $durabl_figure( 'response_time' ), 'sparkline_page_load', true ),
			)
		)
	),
	'charts'        => array(
		'daily_chart'  => array(
			'max_height' => 162,
			'series'     => $durabl_with_visitors ? array( 'accent', 'muted' ) : array( 'accent' ),
			'bar_width'  => $durabl_long_period ? 6 : 16,
			'axis'       => $durabl_day_axis,
			'groups'     => $durabl_rows(
				'daily',
				static function ( array $durabl_day ) use ( $durabl_compact, $durabl_with_visitors, $durabl_long_period ): array {
					// A month's bars are too narrow for a figure and a weekday each: the axis dates them.
					$values = array(
						array(
							'value' => $durabl_day['requests'],
							'label' => $durabl_long_period ? '' : $durabl_compact( $durabl_day['requests'] ),
						),
					);
					if ( $durabl_with_visitors ) {
						$values[] = array(
							'value' => $durabl_day['visitors'] ?? 0,
							'label' => $durabl_long_period || ! isset( $durabl_day['visitors'] ) ? '' : $durabl_compact( $durabl_day['visitors'] ),
						);
					}

					return array(
						'label'  => $durabl_long_period ? '' : $durabl_day['day'],
						'values' => $values,
					);
				}
			),
		),
		'hourly_chart' => array(
			'max_height' => 192,
			'series'     => array( 'accent' ),
			'groups'     => $durabl_hours,
			'axis'       => array( '00:00', '03:00', '06:00', '09:00', '12:00', '15:00', '18:00', '21:00' ),
		),
	),
	'tables'        => array(
		'top_pages'     => array(
			'columns' => $durabl_page_columns,
			'rows'    => $durabl_rows(
				'top_pages',
				static function ( array $row ) use ( $durabl_count, $durabl_ms, $durabl_timed_pages ): array {
					$result = array( $row['path'], $durabl_count( $row['requests'] ) );
					if ( $durabl_timed_pages ) {
						$result[] = isset( $row['avg_ms'] ) ? $durabl_ms( $row['avg_ms'] ) : '—';
					}

					return $result;
				}
			),
		),
		'top_countries' => array(
			'columns' => array(
				array( 'label' => __( 'Country', 'durabl' ) ),
				array(
					'label' => __( 'Requests', 'durabl' ),
					'align' => 'right',
					'muted' => true,
				),
				$durabl_share_column,
			),
			'rows'    => $durabl_rows(
				'top_countries',
				static function ( array $row ) use ( $durabl_count, $durabl_percent ): array {
					return array(
						array(
							'text' => '' !== $row['country_code'] ? $row['country'] : __( 'Other', 'durabl' ),
							'flag' => '' !== $row['country_code'] ? $row['country_code'] : 'other',
						),
						$durabl_count( $row['requests'] ),
						$durabl_percent( $row['share'] ),
					);
				}
			),
		),
		'top_referrers' => array(
			'columns' => array(
				array( 'label' => __( 'Referrer', 'durabl' ) ),
				array(
					'label' => __( 'Visits', 'durabl' ),
					'align' => 'right',
				),
			),
			'rows'    => $durabl_rows(
				'top_referrers',
				static function ( array $row ) use ( $durabl_count ): array {
					return array( $row['host'], $durabl_count( $row['visits'] ) );
				}
			),
		),
		'visitors_bots' => array(
			'columns' => array(
				array( 'label' => __( 'Type', 'durabl' ) ),
				array(
					'label' => __( 'Requests', 'durabl' ),
					'align' => 'right',
					'muted' => true,
				),
				$durabl_share_column,
			),
			'rows'    => $durabl_rows(
				'visitors_bots',
				static function ( array $row ) use ( $durabl_count, $durabl_percent, $durabl_bot_types ): array {
					return array( $durabl_bot_types[ $row['type'] ] ?? $row['type'], $durabl_count( $row['requests'] ), $durabl_percent( $row['share'] ) );
				}
			),
		),
		'responses'     => array(
			'columns' => array(
				array( 'label' => __( 'Status', 'durabl' ) ),
				array(
					'label' => __( 'Requests', 'durabl' ),
					'align' => 'right',
				),
			),
			'rows'    => $durabl_rows(
				'responses',
				static function ( array $row ) use ( $durabl_count ): array {
					return array( $row['status'], $durabl_count( $row['requests'] ) );
				}
			),
		),
		'slowest_pages' => array(
			'columns' => array(
				array( 'label' => __( 'Page', 'durabl' ) ),
				array(
					'label' => __( 'Avg. page load', 'durabl' ),
					'align' => 'right',
					'muted' => true,
				),
			),
			'rows'    => $durabl_rows(
				'slowest_pages',
				static function ( array $row ) use ( $durabl_ms ): array {
					return array( $row['path'], $durabl_ms( $row['avg_ms'] ) );
				}
			),
		),
	),
	'graphics'      => array(
		'map' => array(
			'alt' => __( 'Map of the countries requests came from', 'durabl' ),
		),
	),
	'data'          => array(
		'top_pages_more_url'     => ! empty( $data['top_pages'] ) ? (string) ( $data['top_pages_url'] ?? '' ) : '',
		'top_referrers_more_url' => ! empty( $data['top_referrers'] ) ? (string) ( $data['top_referrers_url'] ?? '' ) : '',
		'slowest_pages_more_url' => ! empty( $data['slowest_pages'] ) ? (string) ( $data['slowest_pages_url'] ?? '' ) : '',
		'daily_chart_title'      => __( 'Requests by day', 'durabl' ),
		'legend_requests'        => sprintf(
			/* translators: %s: number of requests in the week. */
			__( 'Requests (%s)', 'durabl' ),
			$durabl_count( $durabl_figure( 'requests' )['value'] )
		),
		'legend_visitors'        => $durabl_with_visitors ? sprintf(
			/* translators: %s: number of visitors in the week. */
			__( 'Visitors (%s)', 'durabl' ),
			$durabl_count( $durabl_figure( 'visitors' )['value'] ?? 0 )
		) : '',
		'hourly_chart_title'     => __( 'Requests by hour (UTC)', 'durabl' ),
		'hourly_chart_subtitle'  => (string) ( $data['hourly_chart_subtitle'] ?? __( 'Average per day across the week, UTC', 'durabl' ) ),
		'top_pages_title'        => __( 'Top pages', 'durabl' ),
		'top_countries_title'    => __( 'Top countries', 'durabl' ),
		'top_referrers_title'    => __( 'Top referrers', 'durabl' ),
		'visitors_bots_title'    => __( 'Visitors and bots', 'durabl' ),
		'responses_title'        => __( 'Responses', 'durabl' ),
		'slowest_pages_title'    => __( 'Slowest pages', 'durabl' ),
		'view_all'               => __( 'View all', 'durabl' ),
		'settings_label'         => __( 'Change report frequency', 'durabl' ),
		'traffic_label'          => __( 'Open HTTP Traffic', 'durabl' ),
	),
);
