import ErrorBanner from 'components/ErrorBanner';

import {
	requirementNoticeText,
	requirementNoticeVariant,
} from './requirementNoticeText';

/**
 * What the account's roles demand of it and by when — the self-service half of
 * `Admin\MethodRequirementNotice`. The deadline is an absolute date, never "N days
 * left", which is wrong the moment the page is read again. A standing state, not a
 * failure: red only where the next sign-in is refused.
 *
 * @param {Object}  props
 * @param {?Object} props.panel from `requirementPanel()`; nothing renders for null
 */
export const RequirementNotice = ( { panel } ) =>
	panel ? (
		<ErrorBanner
			flush
			variant={ requirementNoticeVariant( panel ) }
			message={ requirementNoticeText( panel ) }
		/>
	) : null;
