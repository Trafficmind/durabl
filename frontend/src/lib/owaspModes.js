import { __ } from './i18n';

// The OWASP engine's modes — `OWASPSettingsService::OWASP_MODE_*`, the same on the
// local option and the panel.
export const OWASP_PROTECTION_MODES = {
	OFF: 'off',
	LOG: 'log',
	BLOCK: 'block',
};

// One label per mode: the WAF mode select and the WAF status line's settings
// review.
export const OWASP_PROTECTION_MODE_LABELS = {
	[ OWASP_PROTECTION_MODES.OFF ]: __( 'Off' ),
	[ OWASP_PROTECTION_MODES.LOG ]: __( 'Detection Only' ),
	[ OWASP_PROTECTION_MODES.BLOCK ]: __( 'Blocking' ),
};

// The Security Level (paranoia level) and Anomaly Threshold values, labelled.
export const PARANOIA_LEVELS = {
	1: __( 'Low' ),
	2: __( 'Medium' ),
	3: __( 'High' ),
	4: __( 'Under attack' ),
};

export const ANOMALY_THRESHOLDS = {
	60: '60+',
	40: '40+',
	25: '25+',
	5: '5+',
};
