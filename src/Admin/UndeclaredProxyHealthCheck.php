<?php

namespace Durabl\Plugin\Admin;

use Durabl\Plugin\Access\Scope;
use Durabl\Plugin\Waf\LoginLimit\UndeclaredProxySignal;

defined( 'ABSPATH' ) || exit;

/**
 * Site Health test: has a failed sign-in arrived from a CDN whose preset is not selected
 * ({@see UndeclaredProxySignal})? The same record {@see UndeclaredProxyNotice} raises,
 * on the screen an operator reviews when something seems off rather than on every
 * admin page.
 *
 * A **direct** test: it reads one option and makes no request, so it costs the Site
 * Health screen nothing. It answers what it saw and nothing more — `good` means no
 * failed sign-in has come through an undeclared CDN (or the operator dismissed the
 * one that did), not that the site has none.
 *
 * No {@see Scope} gate on the registration, for the reason
 * {@see PrivateStorageHealthCheck} has none: Site Health is a site-admin screen with no
 * Network Admin counterpart. The link it carries resolves to the network admin, where
 * IP detection is configured.
 */
class UndeclaredProxyHealthCheck {

	/** Key of the test in core's `site_status_tests` list. */
	public const TEST = 'durabl_undeclared_proxy';

	public function register(): void {
		add_filter( 'site_status_tests', array( $this, 'add_test' ) );
	}

	/**
	 * List the test with core's direct tests.
	 *
	 * @param array<string, mixed> $tests
	 * @return array<string, mixed>
	 */
	public function add_test( $tests ): array {
		$tests = is_array( $tests ) ? $tests : array();

		$tests['direct'][ self::TEST ] = array(
			'label' => __( 'Durabl proxy declaration', 'durabl' ),
			'test'  => array( $this, 'run' ),
		);

		return $tests;
	}

	/**
	 * The result: `recommended` while an undeclared proxy is on record, `good` otherwise.
	 * The label names the first CDN on record; the description has one paragraph per CDN,
	 * since each preset is recorded and answered on its own.
	 *
	 * @return array{label: string, status: string, badge: array{label: string, color: string}, description: string, actions: string, test: string}
	 */
	public function run(): array {
		$pending = UndeclaredProxySignal::pending();
		$badge   = array(
			'label' => __( 'Security', 'durabl' ),
			'color' => 'blue',
		);

		if ( array() === $pending ) {
			return array(
				'label'       => __( 'No failed sign-in has come through an undeclared CDN', 'durabl' ),
				'status'      => 'good',
				'badge'       => $badge,
				'description' => sprintf(
					'<p>%s</p>',
					esc_html__( 'Durabl has not seen a failed sign-in forwarded from the published ranges of a CDN whose IP detection preset is not selected', 'durabl' )
				),
				'actions'     => '',
				'test'        => self::TEST,
			);
		}

		$description = '';
		foreach ( $pending as $record ) {
			$description .= sprintf(
				'<p>%s</p>',
				esc_html(
					sprintf(
						/* translators: 1: IP address failed sign-ins arrived from, 2: CDN name, e.g. "Cloudflare" */
						__( 'Failed sign-ins are reaching this site from %1$s, an address in %2$s\'s published ranges, but the %2$s preset is not selected in IP detection. If the site is behind %2$s, every visitor behind it shares that address until the preset is selected, so brute force protection counts its failures per username, and IP-based rules see the proxy instead of the visitor. If it is not, dismiss the notice in wp-admin: requests from %2$s\'s addresses are then counted per address, since anyone can relay a request through %2$s.', 'durabl' ),
						$record['peer'],
						$record['label']
					)
				)
			);
		}

		return array(
			/* translators: %s: CDN name, e.g. "Cloudflare" */
			'label'       => sprintf( __( 'Is this site behind %s? Its IP detection preset is not selected', 'durabl' ), $pending[0]['label'] ),
			'status'      => 'recommended',
			'badge'       => $badge,
			'description' => $description,
			'actions'     => sprintf(
				'<p><a href="%1$s">%2$s</a></p>',
				esc_url( Scope::admin_url( Scope::NETWORK, UndeclaredProxyNotice::IP_DETECTION_PATH ) ),
				esc_html__( 'Review Tools → IP Detection', 'durabl' )
			),
			'test'        => self::TEST,
		);
	}
}
