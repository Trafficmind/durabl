import { http } from './http';

const BASE = '/notification-settings';

// Everything the Email notifications tab shows and saves: the recipients, the
// delivery settings, the alert limit and the event catalogue's switches. A save
// names only what changed.
export const getNotificationSettings = () => http.get( BASE );
export const updateNotificationSettings = ( data ) => http.post( BASE, data );

// Sends a test email through the configured delivery path to the saved settings.
export const sendNotificationTest = () => http.post( `${ BASE }/test` );
