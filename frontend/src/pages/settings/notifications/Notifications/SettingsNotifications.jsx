import classNames from 'classnames';
import { EmailNotifications } from '../components/EmailNotifications';
import { EMAIL_NOTIFICATIONS_SECTION_ID } from '../../sections';
import { useSettingsNotifications } from './hooks/useSettingsNotifications';
import styles from './styles.module.css';

/**
 * Settings → Email notifications (Settings · Tabs · Email notifications): who
 * receives the security emails, how they are delivered, and which alerts and
 * reports are sent — as cards of their own under the tab's title.
 *
 * @param {Object}  props
 * @param {?Object} [props.landing] a request to land on a section (`useSettingsTabs`)
 */
export const SettingsNotifications = ( { landing: request } ) => {
	const landing = useSettingsNotifications( { landing: request } );

	return (
		<div
			id={ EMAIL_NOTIFICATIONS_SECTION_ID }
			ref={ landing.ref }
			tabIndex={ -1 }
			className={ classNames(
				styles.section,
				landing.landed && styles.landed
			) }
		>
			<EmailNotifications scanReports={ landing.scanReports } />
		</div>
	);
};
