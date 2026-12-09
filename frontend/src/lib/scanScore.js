import { __ } from './i18n';

export const SCAN_PRESETS = {
	limited: {
		options: {
			spamvertising: true,
			spam_check: true,
			server_state: true,
			disk_space: false,
			waf_status: true,
			outdated_versions: true,
			inactive_plugins: false,
			known_vulnerabilities: false,
			suspicious_admins: false,
			suspicious_options: false,
			weak_passwords: false,
			public_config: false,
			suspected_files: false,
			directory_listing: false,
			version_disclosure: false,
			security_headers: false,
			scan_posts: false,
			scan_comments: false,
			scan_options: false,
			domain_blocklist: false,
			core_file_hash: false,
			plugin_file_hash: false,
			theme_file_hash: false,
			file_content_malware: false,
			scan_non_code_files: false,
			remote_malware_analysis: false,
			scan_outside_wordpress: false,
		},
		performance: { low_resource: true },
	},
	standard: {
		options: {
			spamvertising: true,
			spam_check: true,
			server_state: true,
			disk_space: true,
			waf_status: true,
			outdated_versions: true,
			inactive_plugins: false,
			known_vulnerabilities: true,
			suspicious_admins: true,
			suspicious_options: true,
			weak_passwords: false,
			public_config: true,
			suspected_files: true,
			directory_listing: true,
			version_disclosure: true,
			security_headers: true,
			scan_posts: true,
			scan_comments: true,
			scan_options: true,
			domain_blocklist: true,
			core_file_hash: true,
			plugin_file_hash: false,
			theme_file_hash: false,
			file_content_malware: true,
			scan_non_code_files: false,
			remote_malware_analysis: false,
			scan_outside_wordpress: false,
		},
		performance: { low_resource: false },
	},
	high: {
		options: {
			spamvertising: true,
			spam_check: true,
			server_state: true,
			disk_space: true,
			waf_status: true,
			outdated_versions: true,
			inactive_plugins: true,
			known_vulnerabilities: true,
			suspicious_admins: true,
			suspicious_options: true,
			weak_passwords: true,
			public_config: true,
			suspected_files: true,
			directory_listing: true,
			version_disclosure: true,
			security_headers: true,
			scan_posts: true,
			scan_comments: true,
			scan_options: true,
			domain_blocklist: true,
			core_file_hash: true,
			plugin_file_hash: true,
			theme_file_hash: true,
			file_content_malware: true,
			scan_non_code_files: true,
			remote_malware_analysis: false,
			scan_outside_wordpress: true,
		},
		performance: { low_resource: false },
	},
};

// Keep only the unlocked checks of a check map. For a locked check the
// effective value is the subscription gate's mask, never something the user
// chose, so it is neither changed by a preset nor sent as `general`.
export const unlockedChecks = ( checks, lockedIds = new Set() ) =>
	Object.fromEntries(
		Object.entries( checks ?? {} ).filter(
			( [ id ] ) => ! lockedIds.has( id )
		)
	);

// Resolve a preset into the two maps the settings form keeps: `intent` (the
// stored value of every option, locked ones included) and `checks` (the
// effective value, which a preset changes for unlocked options only). Returns
// null when the preset has no defined config.
export const presetCheckOptions = ( preset, lockedIds = new Set() ) => {
	const config = SCAN_PRESETS[ preset ];
	if ( ! config ) {
		return null;
	}
	return {
		intent: { ...config.options },
		checks: unlockedChecks( config.options, lockedIds ),
	};
};

// The `intent` section of a save: the stored intent of each locked check that
// differs from the copy the form was seeded with. A locked row cannot be
// toggled, so only a preset produces an entry; a save without one leaves every
// locked option's stored value as it is.
export const lockedIntentChanges = ( intent, pristineIntent, lockedIds ) =>
	Object.fromEntries(
		[ ...( lockedIds ?? [] ) ]
			.filter(
				( id ) =>
					typeof intent?.[ id ] === 'boolean' &&
					intent[ id ] !== pristineIntent?.[ id ]
			)
			.map( ( id ) => [ id, intent[ id ] ] )
	);

export const CHECK_WEIGHTS = {
	// AI / remote malware analysis.
	remote_malware_analysis: 15,
	// Core malware & file-integrity detection.
	file_content_malware: 9,
	core_file_hash: 6,
	plugin_file_hash: 4,
	theme_file_hash: 3,
	// Vulnerability surface.
	known_vulnerabilities: 8,
	outdated_versions: 6,
	inactive_plugins: 1,
	// Direct compromise indicators & hardening.
	suspicious_admins: 6,
	public_config: 6,
	weak_passwords: 5,
	suspicious_options: 4,
	suspected_files: 4,
	directory_listing: 2,
	version_disclosure: 1,
	security_headers: 2,
	// Content & URL safety.
	scan_posts: 3,
	scan_options: 3,
	domain_blocklist: 3,
	scan_comments: 2,
	// Firewall & reputation signals.
	waf_status: 3,
	spam_check: 2,
	spamvertising: 2,
	// Server & resource monitoring.
	server_state: 2,
	disk_space: 1,
	// Supplementary coverage (refine scope, lowest impact).
	scan_non_code_files: 1,
	scan_outside_wordpress: 1,
};

export const TOTAL_WEIGHT = Object.values( CHECK_WEIGHTS ).reduce(
	( a, b ) => a + b,
	0
);

export const computeScanTypePercent = ( checks ) =>
	Math.round(
		( Object.entries( checks ?? {} ).reduce(
			( total, [ id, enabled ] ) =>
				enabled ? total + ( CHECK_WEIGHTS[ id ] ?? 0 ) : total,
			0
		) /
			TOTAL_WEIGHT ) *
			1000
	) / 10;

// Match a check map against the presets. Pass stored intent, not the
// effective values: on a site without a subscription the locked checks read
// as off, so no preset that enables one could otherwise be recognised.
export const detectPreset = ( checks ) => {
	for ( const [ id, config ] of Object.entries( SCAN_PRESETS ) ) {
		if (
			Object.entries( config.options ).every(
				( [ k, v ] ) => checks?.[ k ] === v
			)
		) {
			return id;
		}
	}
	return 'custom';
};

// The scan type of the run a status payload describes: detected from the
// stored intent the backend froze at scan start (`scan_intent`), falling back
// to the live settings preset only when no run has recorded one yet. Not
// `scan_options`: those are the effective values, with the locked options
// masked off, so on a site without a subscription they match no preset.
export const runPreset = ( scanStatus, fallback ) => {
	const intent = scanStatus?.scan_intent;
	return intent && Object.keys( intent ).length > 0
		? detectPreset( intent )
		: fallback;
};

// Split the `general` section of the settings payload into the effective
// values (`checks`, what runs and what the score is computed from) and the
// stored intent (`intent`, what the administrator chose). They differ for a
// locked option and for one waiting for its consent, which checks nothing
// until it is granted. A payload without `intent` falls back to `enabled`.
export const normalizeScanOptions = ( data ) => {
	const entries = Object.entries( data?.general ?? {} );
	const checks = Object.fromEntries(
		entries.map( ( [ id, opt ] ) => [
			id,
			! opt.needs_consent && !! opt.enabled,
		] )
	);
	const intent = Object.fromEntries(
		entries.map( ( [ id, opt ] ) => [
			id,
			typeof opt.intent === 'boolean' ? opt.intent : !! opt.enabled,
		] )
	);
	const generalOptions = entries.map( ( [ id, opt ] ) => ( {
		id,
		label: opt.label,
		check_id: opt.check_id,
		locked: !! opt.locked,
		capability: opt.capability ?? null,
		needsConsent: !! opt.needs_consent,
		consent: opt.consent ?? null,
		// Runs, but covers less until the site connects or the consent is granted
		// (`ScanGeneral::CONSENT_WIDENED`); the row stays editable.
		limitedWithoutConsent: !! opt.limited_without_consent,
	} ) );
	return { preset: detectPreset( intent ), checks, intent, generalOptions };
};

// The check ids the next run includes, as the backend decides it: an unlocked
// option that is on. A check waiting for its consent still runs and reports
// that it could not be completed, so its stored intent counts here.
export const nextRunCheckIds = ( generalOptions, checks, intent ) =>
	new Set(
		( generalOptions ?? [] )
			.filter(
				( opt ) =>
					checks?.[ opt.id ] ||
					( opt.needsConsent && ! opt.locked && intent?.[ opt.id ] )
			)
			.map( ( opt ) => opt.check_id )
	);

const PRESET_LABELS = {
	limited: __( 'Limited' ),
	standard: __( 'Standard' ),
	high: __( 'High Sensitivity' ),
	custom: __( 'Custom' ),
};

export const presetLabel = ( preset ) =>
	PRESET_LABELS[ preset ] ?? PRESET_LABELS.standard;
