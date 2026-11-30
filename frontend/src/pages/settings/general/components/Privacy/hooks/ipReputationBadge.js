import { __ } from 'lib/i18n';

/**
 * The badge on the IP reputation protection row: where the layer stands once the
 * consent is granted, from `GET /firewall/status`'s `ip_blacklist_state`
 * (`FirewallStatusService::ip_blacklist_state()`). A granted consent is a choice,
 * not protection — registering, downloading and the limits all come first — so
 * the row says which, and only `ready` reads as active.
 *
 * Each label is translated on its own and chosen by key, never between two `__()`
 * calls (see frontend/CLAUDE.md → i18n).
 */
const BADGES = {
	registering: __( 'Registering' ),
	registration_paused: __( 'Registration paused' ),
	refused: __( 'Registration declined' ),
	downloading: __( 'Downloading list' ),
	download_paused: __( 'Download paused' ),
	ready: __( 'Active' ),
};

/**
 * @param {*} state `ip_blacklist_state`, or undefined while the status has not
 *                  answered.
 * @return {?string} The badge text, or null for no badge: off, unknown, or a
 *                   status that never arrived — a missing read claims nothing.
 */
export const ipReputationBadge = ( state ) => BADGES[ state ] ?? null;
