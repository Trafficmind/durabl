/**
 * Notification delivery rules on the client: whether an event is on, and which
 * saved recipients are verified. Read by Email notifications and the Disconnect
 * dialog.
 */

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

/**
 * Whether a saved address waits for verification: it is among the answer's
 * `unverified_recipients`, compared without letter case.
 *
 * @param {?string[]} unverified The answer's `unverified_recipients`.
 * @return {function(string): boolean} True for an address that receives nothing yet.
 */
export const awaitsVerification = ( unverified ) => {
	const pending = new Set(
		( unverified ?? [] ).map( ( email ) => email.toLowerCase() )
	);

	return ( email ) => pending.has( String( email ).toLowerCase() );
};

/**
 * The saved addresses that receive email: the list without the ones that wait
 * for verification ({@see awaitsVerification}).
 *
 * @param {?string[]} recipients The saved list.
 * @param {?string[]} unverified The answer's `unverified_recipients`.
 * @return {string[]} The verified addresses, in the list's order.
 */
export const verifiedRecipients = ( recipients, unverified ) => {
	const pending = awaitsVerification( unverified );

	return ( recipients ?? [] ).filter( ( email ) => ! pending( email ) );
};
