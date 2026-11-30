import { useState } from '@wordpress/element';
import { _n, __, sprintf } from 'lib/i18n';
import { formatCount } from 'lib/format';
import { useScrollToHash } from 'hooks/useScrollToHash';
import { useInstallationStatusQuery } from 'hooks/useInstallationStatusQuery';
import { useUnsavedForm } from 'components/UnsavedChanges';
import { useOptions, LIMITS } from './useOptions';
import {
	useClearLiveTrafficMutation,
	useLiveTrafficUsageQuery,
} from '../../../../hooks/useLiveTrafficApi';

export const MODE_SECURITY_ONLY = 'security_only';
export const MODE_ALL_TRAFFIC = 'all_traffic';

// The Dashboard checklist's "Enable live traffic monitoring" link lands on the
// All traffic tile — the choice that completes the step.
export const ALL_TRAFFIC_ANCHOR = 'all-traffic';

// The periods the Retention period menu offers, within the backend's 1–30 days.
const RETENTION_DAYS = [ 1, 7, 14, 30 ];

// Switches that act beyond the local recorder: IP anonymization and personal
// data exclusion also apply to the Audit Log (`ActionLogsService`) and to the
// privacy policy text (`PrivacyPolicyContent`), so they stay editable on a
// proxied site.
const EDGE_INDEPENDENT = [ 'anonymize_ip', 'exclude_personal_data' ];

const dayLabel = ( days ) =>
	sprintf(
		/* translators: %d: a number of days. */
		_n( '%d day', '%d days', days ),
		days
	);

/**
 * The Retention period options: the standard periods, plus a stored one that
 * is not among them, so the menu never shows a value it cannot name.
 *
 * @param {number|string} current the stored `max_age_days`
 * @return {Array<{value: number, label: string}>} the options, shortest first
 */
export const retentionOptions = ( current ) => {
	const days = Number( current );
	const values =
		Number.isInteger( days ) && ! RETENTION_DAYS.includes( days )
			? [ ...RETENTION_DAYS, days ].sort( ( a, b ) => a - b )
			: RETENTION_DAYS;
	return values.map( ( value ) => ( { value, label: dayLabel( value ) } ) );
};

/**
 * Business hook for the Live Traffic card of Tools → Settings: the settings
 * draft (`useOptions`), saved through the page's "Unsaved changes" bar.
 *
 * On a proxied site the edge records the requests and the local recorder is
 * not registered (`installationStatus.edge_logging`), so what it alone reads —
 * the logging mode, the switches and the exclusion rules — is inert there.
 * Max entries, retention and Clear log still act on the rows already stored.
 */
export const useLiveTrafficCard = () => {
	const options = useOptions();
	const landing = useScrollToHash( ALL_TRAFFIC_ANCHOR, options.ready );
	const status = useInstallationStatusQuery();

	const usageQuery = useLiveTrafficUsageQuery();
	const clearMutation = useClearLiveTrafficMutation();
	const [ confirmingClear, setConfirmingClear ] = useState( false );

	useUnsavedForm( 'tools-live-traffic', {
		dirty: options.isDirty,
		saving: options.saving,
		canSave: options.ready && options.valid,
		onSave: options.handleSave,
		onDiscard: options.handleCancel,
	} );

	const { form, ready, patch } = options;
	const maxRows = Number( form.max_rows );
	const capacity = Number.isFinite( maxRows ) && maxRows > 0 ? maxRows : 0;
	const stored = usageQuery.data?.used ?? 0;

	const recordingOnEdge = true === status.data?.edge_logging;

	return {
		options,
		landing,
		recordingOnEdge,
		mode: form.logging_mode,
		setMode: ( mode ) => patch( 'logging_mode', mode ),
		maxRows: form.max_rows,
		maxRowsLimits: LIMITS.max_rows,
		maxRowsInvalid: Boolean( options.fieldErrors.max_rows ),
		setMaxRows: ( value ) => patch( 'max_rows', value ),
		retention: Number( form.max_age_days ),
		retentionOptions: retentionOptions( form.max_age_days ),
		setRetention: ( value ) => patch( 'max_age_days', value ),
		usageText: sprintf(
			/* translators: 1: entries stored now, 2: the most the log keeps. */
			__( '%1$s of %2$s entries' ),
			formatCount( stored ),
			formatCount( capacity )
		),
		usage: { value: stored, capacity },
		// Clear log asks first.
		confirmingClear,
		clearing: clearMutation.isPending,
		clearLog: () => setConfirmingClear( true ),
		cancelClear: () => setConfirmingClear( false ),
		confirmClear: () =>
			clearMutation.mutate( undefined, {
				onSettled: () => setConfirmingClear( false ),
			} ),
		clearText: sprintf(
			/* translators: %s: how many entries the log holds. */
			__(
				'Permanently delete %s Live Traffic entries? Logging settings and exclusions will remain unchanged. This cannot be undone.'
			),
			formatCount( stored )
		),
		switches: [
			{
				key: 'crawl_collection_enabled',
				title: __( 'Identify bots and crawlers' ),
				description: __(
					'Identify crawlers, AI referrals and bots that ignore robots.txt'
				),
				icon: 'bot',
				active: form.crawl_collection_enabled,
				unknown: ! ready,
				onToggle: () =>
					patch(
						'crawl_collection_enabled',
						! form.crawl_collection_enabled
					),
			},
			{
				key: 'static_proxy_enabled',
				title: __( 'Log static assets' ),
				description: __(
					'Log requests for images, scripts, stylesheets, fonts and media served from origin'
				),
				icon: 'image',
				active: form.static_proxy_enabled,
				unknown: ! ready,
				onToggle: () =>
					patch(
						'static_proxy_enabled',
						! form.static_proxy_enabled
					),
			},
			{
				key: 'static_proxy_admin_enabled',
				title: __( 'Log static WordPress admin assets' ),
				description: __(
					'Log requests for images, scripts and stylesheets served from /wp-admin'
				),
				icon: 'adminAssets',
				active: form.static_proxy_admin_enabled,
				unknown: ! ready,
				onToggle: () =>
					patch(
						'static_proxy_admin_enabled',
						! form.static_proxy_admin_enabled
					),
			},
			{
				key: 'log_admin_requests',
				title: __( 'Log WordPress admin requests' ),
				description: __(
					'Logging /wp-admin requests can increase log volume significantly'
				),
				icon: 'admin',
				active: form.log_admin_requests,
				unknown: ! ready,
				onToggle: () =>
					patch( 'log_admin_requests', ! form.log_admin_requests ),
			},
			{
				key: 'anonymize_ip',
				title: __( 'Anonymize IP addresses' ),
				description: __(
					'Mask part of each stored visitor IP address, for example 203.0.113.0'
				),
				icon: 'anonymize',
				active: form.anonymize_ip,
				unknown: ! ready,
				onToggle: () => patch( 'anonymize_ip', ! form.anonymize_ip ),
			},
			{
				key: 'exclude_personal_data',
				title: __( 'Exclude personal data' ),
				description: __(
					'Exclude referrers and query strings for signed-out visitors'
				),
				icon: 'personal',
				active: form.exclude_personal_data,
				unknown: ! ready,
				onToggle: () =>
					patch(
						'exclude_personal_data',
						! form.exclude_personal_data
					),
			},
			{
				key: 'ignore_local_cron',
				title: __( 'System cron' ),
				description: __(
					'Path equals /wp-cron.php and Source is internal (loopback)'
				),
				icon: 'cron',
				active: form.ignore_local_cron,
				unknown: ! ready,
				onToggle: () =>
					patch( 'ignore_local_cron', ! form.ignore_local_cron ),
			},
			{
				key: 'ignore_publishers',
				title: __( 'Publishing users' ),
				description: __(
					'Role is one of Administrator, Editor, Author'
				),
				icon: 'publishers',
				active: form.ignore_publishers,
				unknown: ! ready,
				onToggle: () =>
					patch( 'ignore_publishers', ! form.ignore_publishers ),
			},
		].map( ( row ) => ( {
			...row,
			// Proxied, the local recorder is gone, but the two privacy switches
			// still shape the Audit Log and the privacy policy text.
			inert: recordingOnEdge && ! EDGE_INDEPENDENT.includes( row.key ),
		} ) ),
		staticProxy: {
			check: options.staticProxyCheck,
			compatSuffix: form.static_proxy_compat_suffix,
			proxyOn:
				form.static_proxy_enabled || form.static_proxy_admin_enabled,
			securityOnly: form.logging_mode === MODE_SECURITY_ONLY,
			accessRulesVisible: form.static_proxy_access_rules_visible,
		},
	};
};
