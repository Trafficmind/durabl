import { useEffect, useRef } from '@wordpress/element';
import { useLandingHighlight } from 'hooks/useLandingHighlight';
import { useScrollToHash } from 'hooks/useScrollToHash';
import { HeaderPolicies } from '../../headerKinds';
import { useSecurityHeadersQuery } from '../../hooks/useSecurityHeadersApi';
import { ESSENTIAL_HEADERS_SECTION_ID } from '../../../sections';

/**
 * The Security headers tab's landing on the essential headers card (each card
 * holds its own form, `HeaderPolicyCard`'s `useHeaderPolicy`).
 * `#essential-headers` and a request to open this tab on that section
 * (`landing`, see `hooks/useSettingsTabs`) scroll the card into view and
 * highlight it once its policy has been read; a `landing` also moves the
 * focus to it. The hash stays, so a reload still opens this tab: no focus
 * on that landing.
 *
 * @param {Object}  [props]
 * @param {?Object} [props.landing] `{ section, seq }` — a request to land on a section
 * @return {{essentialLanding: {id: string, ref: Object, landed: boolean}}}
 *   the essential headers card's landing
 */
export const useSettingsHeaders = ( { landing = null } = {} ) => {
	// The same read the card's form is seeded from: the card is drawn with its
	// rows once the essential policy is in it.
	const query = useSecurityHeadersQuery();
	const ready = undefined !== query.data?.[ HeaderPolicies.ESSENTIAL ];

	const hash = useScrollToHash( ESSENTIAL_HEADERS_SECTION_ID, ready );
	const { landed, highlight } = useLandingHighlight();
	const { ref } = hash;

	// A request is taken once, when the card is drawn with its policy; a tab
	// opened for it mounts before the policy is read.
	const landingSeq =
		ESSENTIAL_HEADERS_SECTION_ID === landing?.section ? landing.seq : null;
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
		essentialLanding: {
			id: ESSENTIAL_HEADERS_SECTION_ID,
			ref,
			landed: hash.landed || landed,
		},
	};
};
