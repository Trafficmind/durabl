<?php
namespace Durabl\Plugin\Api;

use Durabl\Plugin\Access\Scope;
use Durabl\Plugin\Access\SubsiteAccessPolicy;
use Durabl\Plugin\Client\PanelScope;

defined( 'ABSPATH' ) || exit;

abstract class RestController extends \WP_REST_Controller {

	/**
	 * Narrowed from the parent's `string`: register_rest_route() refuses an empty namespace.
	 *
	 * @var non-falsy-string
	 */
	protected $namespace = 'durabl/v1'; // @phpstan-ignore property.phpDocType (narrowed on purpose; core never writes the property, and every controller sets a non-empty namespace.)

	public function __construct() {
		$this->namespace = 'durabl/v1';
	}

	/** The role baseline every route starts from: may this user administer this site. */
	public function permission_callback(): bool {
		return Scope::permitted( Scope::SITE );
	}

	/**
	 * The `permission_callback` every route registers: the role baseline plus each
	 * condition, in order, short-circuiting on the first failure.
	 *
	 *     $this->require_all()
	 *     $this->require_all( Scope::requires( Scope::NETWORK ) )
	 *     $this->require_all( AccessGate::require_feature( FeaturesState::CACHING ) )
	 *
	 * A condition is any 0-arg callable returning `true` (pass), `false` (generic
	 * 403) or a `WP_Error` (that error). Anything else denies — a condition that
	 * forgets its `return true;` fails closed rather than granting access.
	 *
	 * A service that writes only *part* of its payload to network scope has no route
	 * to hang a condition on and asks `Scope::permitted( Scope::NETWORK )` directly
	 * ({@see \Durabl\Plugin\Service\LiveTrafficSettingsService::update()}).
	 *
	 * The one check that is **not** a condition is the network's subsite visibility
	 * policy ({@see SubsiteAccessPolicy}): it applies to every route in the plugin
	 * rather than to a chosen few, and a hidden page has to close its routes here or
	 * not at all — the blog administrator whose menu entry was withheld still holds a
	 * valid nonce, and every site-scoped route would go on answering them. Declaring
	 * it per route would mean 37 controllers remembering to.
	 *
	 * Conditions are how this extends; there is deliberately no second method per
	 * baseline. See `Api/CLAUDE.md`.
	 *
	 * @param callable(): (bool|\WP_Error) ...$conditions
	 * @return callable(): (bool|\WP_Error)
	 */
	protected function require_all( callable ...$conditions ): callable {
		return function () use ( $conditions ) {
			if ( ! $this->permission_callback() ) {
				return false;
			}

			// A no-op for anyone with network reach, and therefore on single-site.
			$refused = SubsiteAccessPolicy::denied( get_class( $this ) );
			if ( null !== $refused ) {
				return $refused;
			}

			// Before any route condition: the scope the caller claims to be acting at,
			// which travels on `X-TM-Scope` and ends up labelling the panel call this
			// request makes ({@see PanelScope}). Refused when it claims the network
			// without the capability to act at that scope, or when the value is not one
			// we recognise. Checked *after* the role baseline, so a stranger gets the
			// plain refusal and learns nothing about the header.
			$scope_denial = PanelScope::denied();
			if ( null !== $scope_denial ) {
				return $scope_denial;
			}

			foreach ( $conditions as $condition ) {
				$result = $condition();
				if ( true !== $result ) {
					return ( $result instanceof \WP_Error ) ? $result : false;
				}
			}

			return true;
		};
	}
}
