<?php
/**
 * Firewall activity summary: what the firewall and sign-in protection blocked
 * over the reported day, week or month, compared with the period before.
 *
 * Expects `$data` from {@see \Durabl\Plugin\Notifications\Report\FirewallActivityReport::template()}:
 * `subject`, `heading`, `intro`, `footer_reason`, `kpis` (`blocked_requests`, `failed_sign_ins`
 * and, when known, `blocked_ips`, each `value` and, against the previous period, `change` in
 * percent and `trend` `up`/`down`), the row lists `top_ips`, `top_countries` (with its `ips`
 * column when `with_ips`), `top_rules`, `failed_sign_ins` and `recent_requests`, the `notes`
 * and the links. An empty row list drops its section. `graphics` may carry the `map` image and the
 * `sparkline_blocked_requests`, `sparkline_blocked_ips` and `sparkline_failed_sign_ins`
 * images from `Notifications\Graphics\EmailGraphics`; the renderer embeds them.
 */

defined( 'ABSPATH' ) || exit;

$durabl_count = static function ( $value ): string {
	return number_format_i18n( (int) $value );
};

$durabl_kpi = static function ( string $label, string $key, string $sparkline ) use ( $durabl_count, $data ): ?array {
	$figure = $data['kpis'][ $key ] ?? null;
	if ( ! is_array( $figure ) || ! isset( $figure['value'] ) ) {
		return null;
	}

	return array(
		'label'     => $label,
		'value'     => $durabl_count( $figure['value'] ),
		/* translators: %s: change against the previous period, in percent. */
		'change'    => isset( $figure['change'] ) ? sprintf( __( '%s%%', 'durabl' ), $durabl_count( abs( (int) $figure['change'] ) ) ) : '',
		'trend'     => (string) ( $figure['trend'] ?? '' ),
		'sparkline' => $sparkline,
	);
};

$durabl_rows = static function ( string $key, callable $row ) use ( $data ): array {
	return array_map( $row, $data[ $key ] ?? array() );
};

$durabl_with_ips = ! empty( $data['with_ips'] );

$durabl_blocks_column = array(
	'label' => __( 'Blocks', 'durabl' ),
	'align' => 'right',
	'width' => 80,
);

return array(
	'subject'       => (string) $data['subject'],
	'heading'       => (string) $data['heading'],
	'intro'         => (string) $data['intro'],
	'footer_reason' => (string) $data['footer_reason'],
	'kpis'          => array_values(
		array_filter(
			array(
				$durabl_kpi( __( 'Blocked requests', 'durabl' ), 'blocked_requests', 'sparkline_blocked_requests' ),
				$durabl_kpi( __( 'Blocked IPs', 'durabl' ), 'blocked_ips', 'sparkline_blocked_ips' ),
				$durabl_kpi( __( 'Failed sign-ins', 'durabl' ), 'failed_sign_ins', 'sparkline_failed_sign_ins' ),
			)
		)
	),
	'paragraphs'    => array_values( array_map( 'strval', (array) ( $data['notes'] ?? array() ) ) ),
	'tables'        => array(
		'top_ips'         => array(
			'columns' => array(
				array( 'label' => __( 'IP address', 'durabl' ) ),
				array( 'label' => __( 'Country', 'durabl' ) ),
				array(
					'label' => __( 'Network', 'durabl' ),
					'muted' => true,
				),
				$durabl_blocks_column,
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
						$row['network'],
						$durabl_count( $row['blocks'] ),
					);
				}
			),
		),
		'top_countries'   => array(
			'columns' => array_values(
				array_filter(
					array(
						array( 'label' => __( 'Country', 'durabl' ) ),
						$durabl_with_ips ? array(
							'label' => __( 'IPs', 'durabl' ),
							'align' => 'right',
							'muted' => true,
						) : null,
						array(
							'label' => __( 'Blocks', 'durabl' ),
							'align' => 'right',
						),
					)
				)
			),
			'rows'    => $durabl_rows(
				'top_countries',
				static function ( array $row ) use ( $durabl_count, $durabl_with_ips ): array {
					return array_values(
						array_filter(
							array(
								array(
									'text' => $row['country'],
									'flag' => $row['country_code'],
								),
								$durabl_with_ips ? $durabl_count( $row['ips'] ) : null,
								$durabl_count( $row['blocks'] ),
							),
							static function ( $cell ): bool {
								return null !== $cell;
							}
						)
					);
				}
			),
		),
		'top_rules'       => array(
			'columns' => array(
				array( 'label' => __( 'Rule', 'durabl' ) ),
				array(
					'label' => __( 'Blocks', 'durabl' ),
					'align' => 'right',
				),
			),
			'rows'    => $durabl_rows(
				'top_rules',
				static function ( array $row ) use ( $durabl_count ): array {
					return array( $row['rule'], $durabl_count( $row['blocks'] ) );
				}
			),
		),
		'failed_sign_ins' => array(
			'columns' => array(
				array( 'label' => __( 'Username', 'durabl' ) ),
				array(
					'label' => __( 'Attempts', 'durabl' ),
					'align' => 'right',
				),
				array(
					'label' => __( 'User exists', 'durabl' ),
					'align' => 'right',
					'muted' => true,
				),
				array(
					'label' => __( 'Last attempt (UTC)', 'durabl' ),
					'align' => 'right',
					'width' => 170,
				),
			),
			'rows'    => $durabl_rows(
				'failed_sign_ins',
				static function ( array $row ) use ( $durabl_count ): array {
					return array(
						$row['username'],
						$durabl_count( $row['attempts'] ),
						$row['user_exists'] ? __( 'Yes', 'durabl' ) : __( 'No', 'durabl' ),
						$row['last_attempt'],
					);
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
	'graphics'      => array(
		'map' => array(
			'alt' => __( 'Map of the countries requests were blocked from', 'durabl' ),
		),
	),
	'data'          => array(
		'top_ips_more_url'         => ! empty( $data['top_ips'] ) ? (string) ( $data['top_ips_url'] ?? '' ) : '',
		'top_countries_more_url'   => ! empty( $data['top_countries'] ) ? (string) ( $data['top_countries_url'] ?? '' ) : '',
		'top_rules_more_url'       => ! empty( $data['top_rules'] ) ? (string) ( $data['top_rules_url'] ?? '' ) : '',
		'failed_sign_ins_more_url' => ! empty( $data['failed_sign_ins'] ) ? (string) ( $data['failed_sign_ins_url'] ?? '' ) : '',
		'recent_requests_more_url' => ! empty( $data['recent_requests'] ) ? (string) ( $data['recent_requests_url'] ?? '' ) : '',
		'top_ips_title'            => __( 'Top blocked IP addresses', 'durabl' ),
		'top_countries_title'      => __( 'Top blocked countries', 'durabl' ),
		'top_rules_title'          => __( 'Top firewall rules', 'durabl' ),
		'failed_sign_ins_title'    => __( 'Failed sign-ins by username', 'durabl' ),
		'recent_requests_title'    => __( 'Recently blocked requests', 'durabl' ),
		'view_all'                 => __( 'View all', 'durabl' ),
		'settings_label'           => __( 'Change summary settings', 'durabl' ),
		'firewall_label'           => __( 'Open Web Firewall', 'durabl' ),
	),
);
