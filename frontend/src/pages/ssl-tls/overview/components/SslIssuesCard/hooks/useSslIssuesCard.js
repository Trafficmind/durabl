import { __, _n, sprintf } from 'lib/i18n';
import { useFeatureGate } from 'hooks/useFeatureGate';
import { FeatureKeys } from 'lib/featureKeys';
import { useSslLabsQuery } from '../../../../hooks/useSslLabsApi';
import { useSslSettings } from '../../../../hooks/useSslSettings';
import { ISSUE_ACTIONS, buildIssues } from '../../../sslHealth';

const { adminUrls = {} } = window.durabl ?? {};

const LEGACY_MINIMUMS = [ 'TLSv1.0', 'TLSv1.1' ];

// An empty list says "none found" only once a check has run. Each label is
// translated once and looked up, never chosen between two `__()` calls.
const EMPTY_LABELS = {
	checked: __( 'No issues found in the last check' ),
	unchecked: __( 'Not checked by SSL Labs yet' ),
};

export const useSslIssuesCard = () => {
	const { data, isLoading, isError } = useSslLabsQuery();
	const checked = Boolean( data?.report );
	const { unlocked } = useFeatureGate( FeatureKeys.SSL_TLS );
	const { settings, updateSetting, writesDisabled } =
		useSslSettings( unlocked );

	// The edge setting is what the button changes, so it is offered only while that
	// setting still lets an old protocol through. Where the edge already refuses
	// them, the assessment saw the origin server, which this screen cannot change.
	const canDisableLegacyTls =
		! writesDisabled &&
		LEGACY_MINIMUMS.includes( settings.minimum_tls_version );

	const issues = buildIssues( data?.report ).map( ( issue ) => ( {
		...issue,
		showsDisable: ISSUE_ACTIONS.DISABLE_LEGACY_TLS === issue.action,
		canDisable:
			ISSUE_ACTIONS.DISABLE_LEGACY_TLS === issue.action &&
			canDisableLegacyTls,
		addRecordUrl:
			ISSUE_ACTIONS.ADD_CAA === issue.action ? adminUrls.dns ?? '' : '',
	} ) );

	return {
		issues,
		isLoading,
		// A failed read with no report to fall back on; one with a report keeps
		// showing it.
		unavailable: isError && ! checked,
		checked,
		// No count before a check, nor while the first read is in flight.
		countLabel: checked
			? sprintf(
					/* translators: %d: number of issues */
					_n( '%d issue', '%d issues', issues.length ),
					issues.length
			  )
			: '—',
		emptyLabel: checked ? EMPTY_LABELS.checked : EMPTY_LABELS.unchecked,
		reportUrl: data?.report_url ?? '',
		handleDisableLegacyTls: () =>
			updateSetting( 'minimum_tls_version', 'TLSv1.2' ),
	};
};
