import { useQuery } from '@tanstack/react-query';
import { getNotificationSettings } from '@api';
import { queryKeys } from 'lib/queryKeys';

/**
 * The notification settings (`GET /notification-settings`): the delivery
 * settings and the event switches. Read by Email notifications and by the
 * Disconnect account dialog's note on where reports go next — one query per
 * key, so either screen's answer serves the other.
 *
 * @param {Object}  [options]
 * @param {boolean} [options.enabled] whether to read them now
 * @param {Object}  [options.meta]    the query's meta, e.g. `skipErrorBanner`
 */
export const useNotificationSettingsQuery = ( { enabled = true, meta } = {} ) =>
	useQuery( {
		queryKey: queryKeys.notificationSettings(),
		queryFn: getNotificationSettings,
		enabled,
		meta,
	} );
