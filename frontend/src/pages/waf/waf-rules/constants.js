import { __, sprintf } from 'lib/i18n';

import {
	OWASP_PROTECTION_MODES,
	OWASP_PROTECTION_MODE_LABELS,
	PARANOIA_LEVELS,
	ANOMALY_THRESHOLDS,
} from '../../../lib/owaspModes';

// Owned by `lib/owaspModes`, which surfaces outside this page read too.
export {
	OWASP_PROTECTION_MODES,
	OWASP_PROTECTION_MODE_LABELS,
	PARANOIA_LEVELS,
	ANOMALY_THRESHOLDS,
};

/**
 * The three OWASP dropdown cards (Figma 111:6523) differ only in copy, options
 * and the settings field they bind to, so they are described here and rendered
 * from one `OWASPSettingCard` each instead of a wrapper component apiece.
 *
 * `fallback` is applied with `||`, not `??`: none of these settings has a valid
 * falsy value (mode is off/log/block, the two numeric ones start at 1 and 5), so
 * a `0` or `''` off the wire is a missing setting, not a real one.
 */
export const OWASP_SETTING_CARDS = [
	{
		field: 'mode',
		title: __( 'WAF mode' ),
		tooltip: __( 'Control how the WAF handles detected threats.' ),
		options: Object.values( OWASP_PROTECTION_MODES ).map( ( mode ) => ( {
			value: mode,
			label: OWASP_PROTECTION_MODE_LABELS[ mode ],
		} ) ),
		fallback: OWASP_PROTECTION_MODES.OFF,
	},
	{
		field: 'paranoia_level',
		title: __( 'Security level' ),
		tooltip: __(
			'Higher levels add more rules but may increase false positives.'
		),
		options: Object.entries( PARANOIA_LEVELS ).map(
			( [ level, label ] ) => ( { value: Number( level ), label } )
		),
		fallback: 1,
	},
	{
		field: 'anomaly_threshold',
		title: __( 'Anomaly threshold' ),
		tooltip: __(
			'Score threshold at which requests are blocked or logged.'
		),
		options: Object.entries( ANOMALY_THRESHOLDS ).map(
			( [ score, label ] ) => ( { value: Number( score ), label } )
		),
		// The engine's own default when no threshold is stored.
		fallback: 5,
	},
];

/**
 * The card's options with the stored value among them. A threshold the panel or a
 * mirror stored outside the presets (any positive integer is valid there) would
 * otherwise show as no selection, or as a preset the engine does not use; it is
 * listed as "Custom (N)" instead, so the card says what the engine enforces.
 *
 * @param {Array} options `[{ value, label }]`
 * @param {*}     value   the stored setting
 * @return {Array} the options, the stored value's first when it is not a preset
 */
export const withCurrentOption = ( options, value ) =>
	typeof value !== 'number' ||
	options.some( ( option ) => option.value === value )
		? options
		: [
				{
					/* translators: %d: the stored anomaly threshold */
					label: sprintf( __( 'Custom (%d)' ), value ),
					value,
				},
				...options,
		  ];
