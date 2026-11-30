/**
 * The write gate for the Email Notifications tab, kept out of the business hook
 * so the one decision worth getting right here is testable without rendering:
 * whether the screen may edit and save at all.
 *
 * A query that failed settles with `data` undefined and `isLoading` false, so
 * "not loading" is not "read" — the draft would still hold empty defaults, and a
 * save from it would name the recipients it never read.
 */

/**
 * @param {Object} snapshot      Query data, as react-query hands it over.
 * @param {*}      snapshot.data `/notification-settings` data — `undefined` until a read lands.
 * @return {boolean} True once the settings have a snapshot behind them.
 */
export const notificationsReady = ( { data } ) => undefined !== data;
