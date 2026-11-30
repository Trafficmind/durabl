/**
 * How notification emails go out, and whether an event is on, on the client.
 * Read by Settings → Email notifications and by the Disconnect dialog.
 */

/**
 * Who sends the emails (spec D1/D6), the client twin of
 * `DeliveryResolver::plan()`: without an account WordPress sends everything;
 * with one the account owner gets its copy from Trafficmind and the other
 * addresses from WordPress, unless "Send through WordPress" is on.
 *
 * @param {Object}  settings
 * @param {boolean} settings.has_connected_account  Whether an installation token is stored.
 * @param {boolean} settings.send_through_wordpress The owner's copy goes through WordPress too.
 * @return {'wordpress'|'hybrid'|'allWordpress'} The page's delivery fact.
 */
export const deliveryMode = ( {
	has_connected_account,
	send_through_wordpress,
} ) => {
	if ( ! has_connected_account ) {
		return 'wordpress';
	}
	return send_through_wordpress ? 'allWordpress' : 'hybrid';
};

/**
 * Whether an event is on: its own switch and its group's master switch, the
 * client twin of `EventSettings::is_enabled()`. A surface that names where an
 * event's emails go says nothing while this is false — the dispatcher sends
 * none — so naming a destination would promise an email that never goes out.
 *
 * @param {?Object} settings The `/notification-settings` answer (`groups`, `events`).
 * @param {string}  eventId  A catalogue id such as `scan.new_issues`.
 * @return {boolean} False while the settings are unread or the event is off.
 */
export const eventEnabled = ( settings, eventId ) => {
	const event = ( settings?.events ?? [] ).find( ( e ) => eventId === e.id );
	const group = ( settings?.groups ?? [] ).find(
		( g ) => g.id === event?.group
	);

	return Boolean( event?.enabled && group?.enabled );
};
