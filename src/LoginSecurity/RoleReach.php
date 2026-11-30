<?php

namespace Durabl\Plugin\LoginSecurity;

use Durabl\Plugin\Access\Scope;
use Durabl\Plugin\Lifecycle\NetworkSites;

defined( 'ABSPATH' ) || exit;

/**
 * The blogs whose capability rows decide who holds a role, for anything that counts or
 * contacts "the members of a role": the setup reminder and the To do card.
 *
 * A role policy is enforced against an account's role on **any** blog of the network
 * ({@see MethodPolicy::roles_of()}, what the sign-in gate reads), because one auth cookie
 * is valid network-wide. A membership read on the blog a request runs on — the main site,
 * for a network-admin route — answers for that blog alone and misses every account whose
 * only matching role lives elsewhere, which is exactly the account the gate still holds.
 */
final class RoleReach {

	/**
	 * Every blog a role query has to read: this one on single-site, every blog of this
	 * network otherwise, or null past {@see NetworkSites::too_large()}, where a
	 * synchronous request does not walk the network. Each caller decides what null means
	 * for it; none may read it as "this blog is the whole answer" without saying so.
	 *
	 * @return int[]|null
	 */
	public static function blog_ids(): ?array {
		if ( ! Scope::network_installation() ) {
			return array( (int) get_current_blog_id() );
		}

		if ( NetworkSites::too_large() ) {
			return null;
		}

		$ids = array();

		foreach (
			(array) get_sites(
				array(
					'network_id' => get_current_network_id(),
					'number'     => 0,
					'orderby'    => 'id',
					'order'      => 'ASC',
					'fields'     => 'ids',
					// Spam and archived blogs still hold accounts a role policy applies to;
					// a `deleted` one has had its tables dropped (though not its users'
					// capability meta, which is why this is belt-and-braces).
					'deleted'    => 0,
				)
			) as $id
		) {
			$ids[] = (int) $id;
		}

		return array() === $ids ? array( (int) get_current_blog_id() ) : $ids;
	}
}
