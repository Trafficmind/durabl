<?php

namespace Durabl\Plugin\Notifications\Events;

use Durabl\Plugin\Scanner\ScanSites;
use Durabl\Plugin\Tools\OriginAuth;

defined( 'ABSPATH' ) || exit;

/**
 * Spec D14: on a network an alert about one subsite names it. The fields are the event's data
 * (`subsite_name`, `subsite_url`), so the panel's copy names it too (D2).
 *
 * Read where the event is **raised**, before it is queued: the send runs later and on the main site
 * ({@see NotificationDispatcher}), and a role granted from Network Admin is raised inside a switch to its blog.
 * Only the events about one blog's accounts or requests carry it ({@see EventCatalogue::names_subsite()}), only
 * from a blog other than the main site (whose name is the email's `site_name` already), and not a super
 * administrator grant, which is the network's.
 */
final class EventSubsite {

	public static function attach( NotificationEvent $event ): NotificationEvent {
		if ( ! is_multisite() || ! EventCatalogue::names_subsite( $event->id() ) ) {
			return $event;
		}
		if ( get_current_blog_id() === ScanSites::main_site_id() || 'super_admin' === ( $event->data()['role'] ?? '' ) ) {
			return $event;
		}

		$site     = ScanSites::current_identity();
		$defaults = array( 'subsite_name' => $site['name'] );
		// Checked here, on the subsite itself: its saved hosts are not the main site's the send runs on.
		if ( OriginAuth::url_has_saved_host( $site['url'] ) ) {
			$defaults['subsite_url'] = $site['url'];
		}

		return $event->with_defaults( $defaults );
	}
}
