/**
 * The closed state of a card's confirmation: nothing to ask.
 *
 * @param {Function} onCancel
 * @return {Object} the `OperationConfirm` view
 */
export const closedConfirm = ( onCancel ) => ( {
	open: false,
	title: '',
	body: [],
	confirmLabel: '',
	busy: false,
	onConfirm: () => {},
	onCancel,
} );

/**
 * A pause between two downloads, so the browser takes them one after another.
 *
 * @param {number} ms
 * @return {Promise<void>} resolves after the pause
 */
export const pause = ( ms ) =>
	new Promise( ( resolve ) => setTimeout( resolve, ms ) );

/**
 * A log's events as `LogDialog` lists them.
 *
 * @param {Object[]} events   `{ at, event, details[] }`
 * @param {Function} formatAt the time formatter
 * @return {Object[]} `{ key, at, time, event, details[] }`
 */
export const logEvents = ( events, formatAt ) =>
	( events ?? [] ).map( ( item, index ) => ( {
		key: `${ item.at }.${ index }`,
		at: item.at,
		time: formatAt( item.at ),
		event: item.event,
		details: item.details ?? [],
	} ) );
