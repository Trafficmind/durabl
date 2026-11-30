import { useQueryClient } from '@tanstack/react-query';
import { __ } from 'lib/i18n';
import { queryKeys } from 'lib/queryKeys';
import { toastBus } from 'lib/toastBus';
import { pendingEdgeNote } from 'lib/pendingEdge';
import {
	OWASP_PROTECTION_MODES,
	PARANOIA_LEVELS,
	ANOMALY_THRESHOLDS,
} from 'lib/owaspModes';
import {
	useOwaspSettingsQuery,
	useUpdateOwaspSettingsMutation,
} from 'hooks/useOwaspSettings';
import { useOwaspRulesQuery } from 'hooks/useOwaspRules';
import { useFetchWafEnforcement } from 'hooks/useWafEnforcement';

const MODE_OPTIONS = [
	{
		value: OWASP_PROTECTION_MODES.BLOCK,
		label: __( 'Blocking' ),
		description: __( 'Block matching requests' ),
	},
	{
		value: OWASP_PROTECTION_MODES.LOG,
		label: __( 'Detection Only' ),
		description: __( 'Log matches without blocking - for testing' ),
	},
	{
		value: OWASP_PROTECTION_MODES.OFF,
		label: __( 'Off' ),
		description: __( 'Firewall is disabled, nothing is checked' ),
		critical: true,
	},
];

const PARANOIA_DESCRIPTIONS = {
	1: __( 'Challenge only the most threatening visitors' ),
	2: __( 'Challenge suspicious visitors' ),
	3: __( 'Challenge anyone with recent threat activity' ),
	4: __( 'Show a check page to every visitor' ),
};

const SAVED = {
	mode: __( 'WAF mode saved' ),
	paranoia_level: __( 'Security level saved' ),
	anomaly_threshold: __( 'Anomaly threshold saved' ),
};

const PARANOIA_OPTIONS = Object.entries( PARANOIA_LEVELS ).map(
	( [ level, label ] ) => ( {
		value: Number( level ),
		label,
		description: PARANOIA_DESCRIPTIONS[ level ],
	} )
);

const THRESHOLD_OPTIONS = Object.entries( ANOMALY_THRESHOLDS ).map(
	( [ score, label ] ) => ( { value: Number( score ), label } )
);

/**
 * The row above every page title (Figma 9749:120648): the WAF summary chips —
 * OWASP mode, Security Level, rules in force, Anomaly Threshold — off the WAF
 * page's own reads (shared cache keys, so opening the WAF page after any
 * other fetches nothing twice). The mode, the Security Level and the Anomaly
 * Threshold are selects that save through the WAF page's own mutation, the
 * threshold with the WAF page's own options; the rules chip only counts the
 * rules in force.
 *
 * Each chip value is `undefined` until its read lands, so the header never
 * shows a default as if it were the configured value.
 */
export const useHeaderSummary = () => {
	const queryClient = useQueryClient();
	const settingsQuery = useOwaspSettingsQuery();
	const rulesQuery = useOwaspRulesQuery();
	const updateSettings = useUpdateOwaspSettingsMutation();
	const fetchEnforcement = useFetchWafEnforcement();

	const settings = settingsQuery.data;

	const change = ( field ) => ( value ) => {
		if (
			! settings ||
			updateSettings.isPending ||
			settings[ field ] === value
		) {
			return;
		}
		updateSettings.mutate(
			{ ...settings, [ field ]: value },
			{
				onSuccess: async () => {
					if ( 'paranoia_level' === field ) {
						queryClient.invalidateQueries( {
							queryKey: queryKeys.owaspRulesAll(),
						} );
					}
					const note = pendingEdgeNote( await fetchEnforcement() );
					toastBus.success(
						SAVED[ field ],
						note ? { description: note } : undefined
					);
				},
			}
		);
	};

	return {
		mode: settings?.mode,
		paranoiaLevel: settings?.paranoia_level,
		anomalyThreshold: settings?.anomaly_threshold,
		rulesInForce: rulesQuery.data?.filter( ( rule ) => rule.enabled )
			.length,
		modeOptions: MODE_OPTIONS,
		paranoiaOptions: PARANOIA_OPTIONS,
		thresholdOptions: THRESHOLD_OPTIONS,
		settingsLocked: ! settings,
		changeMode: change( 'mode' ),
		changeParanoiaLevel: change( 'paranoia_level' ),
		changeAnomalyThreshold: change( 'anomaly_threshold' ),
	};
};
