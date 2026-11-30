import { useEffect, useRef } from '@wordpress/element';
import { useLandingHighlight } from 'hooks/useLandingHighlight';
import { useScrollToHash } from 'hooks/useScrollToHash';
import { useNotificationSettingsApi } from '../../hooks/useNotificationSettingsApi';
import {
	EMAIL_NOTIFICATIONS_SECTION_ID,
	SCAN_REPORTS_SECTION_ID,
} from '../../../sections';

/**
 * The Email notifications tab's landings, each taken once the settings are
 * drawn: `#email-notifications` (the retired Tools tab,
 * `pages/tools/movedTab.js`) on the whole card, and `#scan-reports` and Getting
 * started opening this tab on that section (`landing`, see
 * `hooks/useSettingsTabs`) on the Vulnerability Scanner card, which is scrolled into
 * view and highlighted, and focused on a `landing`.
 *
 * @param {Object}  [props]
 * @param {?Object} [props.landing] `{ section, seq }` — a request to land on a section
 * @return {{ref: Object, landed: boolean, scanReports: {ref: Object, landed: boolean}}}
 *   the card's landing, and the Vulnerability Scanner card's
 */
export const useSettingsNotifications = ( { landing = null } = {} ) => {
	const { query } = useNotificationSettingsApi();
	const ready = ! query.isLoading;

	const page = useScrollToHash( EMAIL_NOTIFICATIONS_SECTION_ID, ready );
	// The hash stays, so a reload still opens this tab: no focus on that landing.
	const scanReports = useScrollToHash( SCAN_REPORTS_SECTION_ID, ready );
	const { landed, highlight } = useLandingHighlight();
	const { ref } = scanReports;

	// A request is taken once, when the settings are drawn; a tab opened for it
	// mounts before they are.
	const landingSeq =
		SCAN_REPORTS_SECTION_ID === landing?.section ? landing.seq : null;
	const taken = useRef( null );
	useEffect( () => {
		const card = ref.current;
		if ( null === landingSeq || taken.current === landingSeq ) {
			return;
		}
		if ( ! ready || ! card ) {
			return;
		}
		taken.current = landingSeq;
		card.scrollIntoView( { behavior: 'smooth', block: 'start' } );
		card.focus( { preventScroll: true } );
		highlight();
	}, [ landingSeq, ready, ref, highlight ] );

	return {
		ref: page.ref,
		landed: page.landed,
		scanReports: {
			ref,
			landed: scanReports.landed || landed,
		},
	};
};
