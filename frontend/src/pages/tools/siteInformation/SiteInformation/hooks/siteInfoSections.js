import { __, _n, formatDate, sprintf } from 'lib/i18n';
import { EM_DASH, formatSourceClockStamp } from 'lib/dates';
import { formatBytes, formatCount } from 'lib/format';
import {
	cronRunText,
	tableSize,
	utcStamp,
	wpConfigValue,
} from '../../siteInfo';

/*
 * The Site Information cards (Tools design, "Tools · Site information ·
 * Compact" board) as the tab draws them and Copy report writes them. Pure: the
 * site-info answer and the two checks in, a view model out — every text
 * already translated and formatted, so the components only lay it out. The
 * contract is `src/Tools/SiteInformation/CLAUDE.md`.
 *
 * Shapes: a fact is `{ key, label, text, note?, tone?, muted? }` (the strips
 * and the label/value rows), a status item `{ key, label, detail?, text, ok,
 * neutral?, error? }`, a table `{ rows, report }` where `report` is its rows as
 * plain lines.
 */

// Each sentence translated on its own (frontend CLAUDE.md → i18n).
const YES_NO = { true: __( 'Yes' ), false: __( 'No' ) };
const ON_OFF = { true: __( 'On' ), false: __( 'Off' ) };
const WRITABLE = { true: __( 'Writable' ), false: __( 'Not writable' ) };
const ACTIVE = { true: __( 'Active' ), false: __( 'Inactive' ) };
const INSTALLED = { true: __( 'Installed' ), false: __( 'Not installed' ) };
const NETWORK_ACTIVE = __( 'Network active' );
const ALL_PRESENT = __( 'All present' );
const ALL_GRANTED = __( 'All granted' );
const SOME_MISSING = __( 'Some missing' );
const GRANTED_VIA_ROLE = __( 'Unknown' );
const GRANTED_VIA_ROLE_NOTE = __( 'Granted through a role' );
const NOT_SET = __( 'Not set' );
const NOT_SENT = __( 'Not sent' );
const NOT_CREATED = __( 'Not created yet' );
const NOT_TESTED = __( 'Not tested' );
const CHECKING = __( 'Checking…' );
const NO_THREAT_DATA = __( 'Not downloaded yet' );
const CHECK_FAILED = __( 'Could not check' );
const DEFAULT = __( 'Default' );
const NONE = __( 'None' );
const UNLIMITED = __( 'Unlimited' );

const VERSION_NOTE = {
	current: __( 'Up to date' ),
	outdated: __( 'Update available' ),
};

const DROPIN_STATUS = {
	active: __( 'Active' ),
	disabled: __( 'Disabled' ),
	inactive: __( 'Inactive' ),
};

const LOGS_SUBTITLE = {
	newest: __( 'The newest log files on this server' ),
	all: __( 'Log files found on this server' ),
};

const THEME_STATUS = {
	active: __( 'Active' ),
	parent: __( 'Parent theme' ),
	inactive: __( 'Inactive' ),
};

// The OWASP mode this server enforces (`FirewallStatusService::owasp_mode()`),
// or `disabled` when the emergency switch turns the firewall off
// (`FirewallOverride`: DURABL_FIREWALL_DISABLED or WP-CLI).
const FIREWALL_MODE = {
	block: __( 'Blocking' ),
	log: __( 'Log only' ),
	off: __( 'Off' ),
	disabled: __( 'Turned off by the emergency switch' ),
};

const FIREWALL_LOADS = {
	plugins: __( 'With WordPress plugins' ),
	prepend: __( 'Before WordPress' ),
};

const RULE_STORAGE = {
	database: __( 'Database' ),
	files: __( 'Files' ),
};

const PREPEND_LABEL = {
	php_ini: __( 'php.ini auto_prepend_file' ),
	htaccess: __( '.htaccess auto_prepend_file' ),
	user_ini: __( '.user.ini auto_prepend_file' ),
};

const ACCESS = {
	writable: __( 'Writable' ),
	read_only: __( 'Read only' ),
	missing: __( 'Missing' ),
};

const FILE_LABEL = {
	plugin_dir: __( 'Plugin folder' ),
	data_dir: __( 'Data folder' ),
	wp_config: 'wp-config.php',
	user_ini: '.user.ini',
};

// A file most sites do not have: its absence is not a problem.
const OPTIONAL_FILES = [ 'user_ini' ];

const HOOK_SOURCE = {
	core: __( 'WordPress core' ),
	other: __( 'Other' ),
	plugin: ( slug ) =>
		sprintf(
			/* translators: %s: a plugin's slug. */
			__( 'Plugin: %s' ),
			slug
		),
	'mu-plugin': ( slug ) =>
		sprintf(
			/* translators: %s: a must-use plugin's slug. */
			__( 'Must-use plugin: %s' ),
			slug
		),
	theme: ( slug ) =>
		sprintf(
			/* translators: %s: a theme's slug. */
			__( 'Theme: %s' ),
			slug
		),
};

const CONNECTED = { true: __( 'Connected' ), false: __( 'Not connected' ) };
const LOOPBACK = { true: __( 'OK' ), false: __( 'Failed' ) };

const CONSTANT_GROUP = {
	debugging: __( 'Debugging' ),
	paths: __( 'Addresses and folders' ),
	database: __( 'Database' ),
	memory: __( 'Memory and caching' ),
	updates: __( 'Updates and files' ),
	security: __( 'Security and requests' ),
	cron: __( 'Cron' ),
	content: __( 'Content' ),
	cookies: __( 'Cookies' ),
	multisite: __( 'Multisite' ),
};

// How a boolean constant reads: a switch On/Off, revisions Unlimited/No, the
// rest Yes/No (`siteInfo.js` → `wpConfigValue`).
const CONSTANT_KIND = {
	WP_DEBUG: 'switch',
	WP_DEBUG_LOG: 'switch',
	WP_DEBUG_DISPLAY: 'switch',
	SCRIPT_DEBUG: 'switch',
	SAVEQUERIES: 'switch',
	WP_ALLOW_REPAIR: 'switch',
	WP_CACHE: 'switch',
	ALTERNATE_WP_CRON: 'switch',
	WP_POST_REVISIONS: 'revisions',
	// Yes/No flags, so one written as 0 or 1 reads Yes/No too.
	WP_DISABLE_FATAL_ERROR_HANDLER: 'flag',
	DO_NOT_UPGRADE_GLOBAL_TABLES: 'flag',
	CONCATENATE_SCRIPTS: 'flag',
	AUTOMATIC_UPDATER_DISABLED: 'flag',
	DISALLOW_FILE_EDIT: 'flag',
	DISALLOW_FILE_MODS: 'flag',
	IMAGE_EDIT_OVERWRITE: 'flag',
	FORCE_SSL_ADMIN: 'flag',
	WP_HTTP_BLOCK_EXTERNAL: 'flag',
	DISABLE_WP_CRON: 'flag',
	MULTISITE: 'flag',
	WP_ALLOW_MULTISITE: 'flag',
	SUBDOMAIN_INSTALL: 'flag',
};

const EXTENSION_LABEL = {
	curl: __( 'cURL' ),
	openssl: __( 'OpenSSL' ),
	zip_archive: __( 'ZipArchive' ),
	zip_command: __( 'zip command' ),
	mcrypt: __( 'MCrypt' ),
};

// A database the Database tab has not measured yet: said so, never a 0 B.
const NOT_MEASURED = __( 'Not measured yet' );
const measured = ( value, format ) =>
	null == value ? NOT_MEASURED : format( value );

const seconds = ( value ) =>
	sprintf(
		/* translators: %d: a number of seconds. */
		_n( '%d second', '%d seconds', value ),
		value
	);

// The time check's offset: positive when this server is ahead.
const offsetText = ( value ) => {
	if ( 0 === value ) {
		return seconds( 0 );
	}
	const duration = seconds( Math.abs( value ) );
	const texts = {
		/* translators: %s: a duration, e.g. 3 seconds. */
		ahead: sprintf( __( '%s ahead' ), duration ),
		/* translators: %s: a duration, e.g. 3 seconds. */
		behind: sprintf( __( '%s behind' ), duration ),
	};
	return texts[ value > 0 ? 'ahead' : 'behind' ];
};

const list = ( values ) => ( values?.length ? values.join( ', ' ) : null );

// The server's clock as the server reads it, labelled with its own offset.
const serverClock = ( server ) =>
	sprintf(
		/* translators: 1: a date and time, 2: a UTC offset such as +02:00 (empty for UTC itself). */
		__( '%1$s UTC%2$s' ),
		formatSourceClockStamp( server.time ),
		! server.utc_offset || '+00:00' === server.utc_offset
			? ''
			: server.utc_offset
	);

const OFFSET_PATTERN = /^([+-])(\d{2}):(\d{2})$/;

// The time check's `server_time` (UTC) on the server's own offset, as
// `server.time` is written, or `null` while the check has no answer.
const checkedServerTime = ( server, time ) => {
	const at = ! time.isPending && time.data?.ok && time.data.server_time;
	const instant = at ? new Date( at ).getTime() : NaN;
	if ( Number.isNaN( instant ) ) {
		return null;
	}
	const offset = OFFSET_PATTERN.exec( server.utc_offset ?? '' );
	if ( ! offset ) {
		return new Date( instant ).toISOString().replace( '.000Z', '+00:00' );
	}
	const minutes =
		( '-' === offset[ 1 ] ? -1 : 1 ) *
		( Number( offset[ 2 ] ) * 60 + Number( offset[ 3 ] ) );
	return `${ new Date( instant + minutes * 60000 )
		.toISOString()
		.slice( 0, 19 ) }${ server.utc_offset }`;
};

// WordPress's own zone: its name, or "UTC+2" when only an offset is set.
const wpTimezone = ( server ) => {
	if ( server.wp_timezone ) {
		return server.wp_timezone;
	}
	const offset = Number( server.wp_gmt_offset );
	if ( ! Number.isFinite( offset ) ) {
		return null;
	}
	if ( 0 === offset ) {
		return 'UTC';
	}
	const hours = Math.trunc( Math.abs( offset ) );
	const minutes = Math.round( ( Math.abs( offset ) - hours ) * 60 );
	return `UTC${ offset > 0 ? '+' : '-' }${ hours }${
		minutes ? `:${ String( minutes ).padStart( 2, '0' ) }` : ''
	}`;
};

const blank = ( value ) => null == value || '' === value;

// A route key's label, the key itself when it has none.
const labelOf = ( labels, value ) => labels[ value ] ?? value;

const fact = ( key, label, text, extra = {} ) => ( {
	key,
	label,
	text: blank( text ) ? EM_DASH : text,
	...extra,
} );

// A fact whose value is a placeholder ("Not set", "Not sent") reads muted.
const optionalFact = ( key, label, value, placeholder ) =>
	blank( value )
		? fact( key, label, placeholder, { muted: true } )
		: fact( key, label, value );

// A fact a check fills: "Checking…" while it runs, "Could not check" when the
// request itself failed, otherwise what `read( answer, key, label )` makes of
// the answer.
const checkFact = ( key, label, check, read ) => {
	if ( check.isPending ) {
		return fact( key, label, CHECKING, { muted: true } );
	}
	if ( ! check.data ) {
		return fact( key, label, CHECK_FAILED, { muted: true } );
	}
	return read( check.data, key, label );
};

const shortDate = ( value ) =>
	value
		? formatDate( value, {
				month: 'short',
				day: 'numeric',
				year: 'numeric',
		  } )
		: EM_DASH;

// A table's rows as report lines: the first cell labels the rest.
const tableReport = ( rows, cells ) =>
	rows.map( ( row, i ) => {
		const [ label, ...rest ] = cells( row );
		return {
			label: label ?? String( i + 1 ),
			text: rest.filter( Boolean ).join( ' · ' ) || EM_DASH,
		};
	} );

// `latest_version` is set only when WordPress offers a newer version; with no
// offer the plugin is current once WordPress has checked (`update_checked`),
// and unknown before that.
const versionState = ( durabl ) => {
	if ( durabl.latest_version && durabl.latest_version !== durabl.version ) {
		return { note: VERSION_NOTE.outdated, tone: 'caution' };
	}
	if ( durabl.latest_version || durabl.update_checked ) {
		return { note: VERSION_NOTE.current, tone: 'success' };
	}
	return {};
};

const durablCard = ( durabl ) => ( {
	facts: [
		fact(
			'version',
			__( 'Plugin version' ),
			durabl.version,
			versionState( durabl )
		),
		// Both stay empty until the threat data is first downloaded.
		optionalFact(
			'threat_updated',
			__( 'Threat data updated' ),
			durabl.threat_data_updated_at &&
				utcStamp( durabl.threat_data_updated_at, { seconds: false } ),
			NO_THREAT_DATA
		),
		optionalFact(
			'threat_next',
			__( 'Next threat data update' ),
			durabl.threat_data_next_update_at &&
				utcStamp( durabl.threat_data_next_update_at, {
					seconds: false,
				} ),
			NO_THREAT_DATA
		),
		fact(
			'cron_events',
			__( 'Durabl cron events' ),
			formatCount( durabl.cron_events )
		),
		fact(
			'settings_table',
			__( 'Settings table' ),
			WRITABLE[ Boolean( durabl.settings_writable ) ]
		),
		fact(
			'serialized_settings',
			__( 'Serialized settings' ),
			WRITABLE[ Boolean( durabl.serialized_settings_writable ) ]
		),
	],
} );

const serverCard = ( server ) => ( {
	rows: [
		fact( 'software', __( 'Web server' ), server.software ),
		fact( 'php', __( 'PHP version' ), server.php_version ),
		fact( 'owner', __( 'Process owner' ), server.process_owner ),
		fact(
			'display_errors',
			__( 'Error display' ),
			ON_OFF[ Boolean( server.display_errors ) ]
		),
		fact(
			'memory_limit',
			__( 'Memory limit' ),
			// SiteInformation::memory_limit() answers -1 when PHP sets no limit.
			server.memory_limit < 0
				? UNLIMITED
				: formatBytes( server.memory_limit )
		),
		fact(
			'memory_usage',
			__( 'Memory usage' ),
			formatBytes(
				Math.round( server.memory_peak / ( 1024 * 1024 ) ) * 1024 * 1024
			)
		),
		fact(
			'os',
			__( 'Operating system' ),
			[ server.os, server.kernel ].filter( Boolean ).join( ' ' ),
			{
				note: server.os_bits
					? sprintf(
							/* translators: %d: 32 or 64. */
							__( '%d-bit' ),
							server.os_bits
					  )
					: undefined,
			}
		),
	],
} );

const timeCard = ( server, time ) => ( {
	rows: [
		// Once the check answered, the server's clock as the check read it, so
		// it matches the network time beside it; "Check again" renews both.
		fact(
			'server_time',
			__( 'Server time' ),
			serverClock( {
				...server,
				time: checkedServerTime( server, time ) ?? server.time,
			} )
		),
		fact(
			'wp_timezone',
			__( 'WordPress time zone' ),
			wpTimezone( server ),
			{
				note:
					false === server.timezone_matches
						? __( 'Differs from the PHP time zone' )
						: undefined,
			}
		),
		checkFact(
			'network_time',
			__( 'Trafficmind network time' ),
			time,
			( answer, ...id ) =>
				answer.ok
					? fact( ...id, utcStamp( answer.network_time ) )
					: fact( ...id, CHECK_FAILED, {
							muted: true,
							note: answer.error || undefined,
					  } )
		),
		checkFact(
			'network_offset',
			__( 'Network time offset' ),
			time,
			( answer, ...id ) =>
				fact(
					...id,
					answer.ok ? offsetText( answer.offset_seconds ) : null
				)
		),
	],
} );

// `missing_tables` and `privileges.missing` are lists of what is absent:
// empty is complete; a `null` privileges list could not be read (a role).
const databaseCard = ( database ) => {
	const tables = database.table_list ?? [];
	const missingTables = database.missing_tables;
	const privileges = database.privileges;
	const missingPrivileges = privileges.missing;
	return {
		facts: [
			fact( 'server', __( 'Database server' ), database.server ),
			fact(
				'size',
				__( 'Database size' ),
				measured( database.size, formatBytes )
			),
			fact(
				'tables',
				__( 'Tables' ),
				measured( database.tables, formatCount )
			),
			fact( 'prefix', __( 'Table prefix' ), database.prefix ),
			fact( 'charset', __( 'Character set' ), database.charset ),
			fact(
				'max_packet',
				__( 'Max packet size' ),
				formatBytes( database.max_packet )
			),
			fact(
				'durabl_tables',
				__( 'Durabl tables' ),
				Array.isArray( missingTables )
					? missingTables.length
						? SOME_MISSING
						: ALL_PRESENT
					: null,
				{
					tone: missingTables?.length ? 'caution' : undefined,
				}
			),
			fact(
				'privileges',
				__( 'Privileges' ),
				Array.isArray( missingPrivileges )
					? missingPrivileges.length
						? SOME_MISSING
						: ALL_GRANTED
					: GRANTED_VIA_ROLE,
				{
					note:
						null === missingPrivileges
							? GRANTED_VIA_ROLE_NOTE
							: undefined,
					tone: missingPrivileges?.length ? 'caution' : undefined,
				}
			),
		],
		details: [
			missingTables?.length &&
				fact(
					'missing_tables',
					__( 'Missing Durabl tables' ),
					list( missingTables )
				),
			missingPrivileges?.length &&
				fact(
					'missing_privileges',
					__( 'Missing privileges' ),
					list( missingPrivileges )
				),
			fact(
				'granted',
				__( 'Granted privileges' ),
				list( privileges.granted )
			),
			fact( 'sql_mode', __( 'SQL mode' ), list( database.sql_mode ) ),
			// Size, tables and rows are the last Database storage measurement.
			database.measured_at &&
				fact(
					'measured_at',
					__( 'Size measured' ),
					utcStamp( database.measured_at, { seconds: false } )
				),
		].filter( Boolean ),
		table: {
			rows: tables.map( ( table ) => ( {
				name: table.name,
				engine: table.engine,
				rows: formatCount( table.rows ),
				size: tableSize( table.bytes ),
				collation: table.collation,
				updated: shortDate( table.updated_at ),
				updatedMuted: ! table.updated_at,
			} ) ),
			report: tableReport( tables, ( t ) => [
				t.name,
				t.engine,
				formatCount( t.rows ),
				formatBytes( t.bytes ),
			] ),
		},
	};
};

const wordpressCard = ( wordpress ) => {
	const groups = wordpress.constants.groups.map( ( group ) => ( {
		key: group.group,
		title: labelOf( CONSTANT_GROUP, group.group ),
		items: group.constants.map( ( item ) => {
			const value = wpConfigValue(
				{ ...item, kind: CONSTANT_KIND[ item.name ] },
				{
					yesNo: YES_NO,
					onOff: ON_OFF,
					notSet: NOT_SET,
					byDefault: DEFAULT,
					unlimited: UNLIMITED,
				}
			);
			return {
				key: item.name,
				label: item.name,
				text: value,
				muted: 'set' !== item.state,
			};
		} ),
	} ) );
	return {
		facts: [
			fact( 'version', __( 'WordPress version' ), wordpress.version ),
			fact( 'site_url', __( 'Site address' ), wordpress.site_url ),
			fact(
				'constants',
				__( 'wp-config.php constants' ),
				sprintf(
					/* translators: %s: how many wp-config.php constants are set. */
					__( '%s set' ),
					formatCount( wordpress.constants.set_count ?? 0 )
				)
			),
			fact(
				'multisite',
				__( 'Multisite' ),
				YES_NO[ Boolean( wordpress.multisite ) ]
			),
		],
		groups,
	};
};

const extensionsCard = ( extensions ) => ( {
	rows: extensions.map( ( extension ) => ( {
		key: extension.key,
		name: labelOf( EXTENSION_LABEL, extension.key ),
		version: ( extension.available && extension.version ) || EM_DASH,
		detail: ( extension.available && extension.detail ) || EM_DASH,
		protocols:
			extension.available && extension.protocols?.length
				? sprintf(
						/* translators: %s: a list of protocols. */
						__( 'Protocols: %s' ),
						extension.protocols.join( ', ' )
				  )
				: null,
		status: INSTALLED[ Boolean( extension.available ) ],
	} ) ),
	report: tableReport( extensions, ( e ) => [
		labelOf( EXTENSION_LABEL, e.key ),
		INSTALLED[ Boolean( e.available ) ],
		e.available ? e.version : null,
	] ),
} );

// Each kind's status as `{ text, inactive }`: a plugin is active or network
// active, a must-use plugin always runs, a theme can be the active one's parent.
const pluginStatus = ( item ) => ( {
	text: item.network_active
		? NETWORK_ACTIVE
		: ACTIVE[ Boolean( item.active ) ],
	inactive: ! item.active && ! item.network_active,
} );
const muPluginStatus = () => ( { text: ACTIVE.true, inactive: false } );
const themeStatus = ( item ) => ( {
	text: labelOf( THEME_STATUS, item.status ),
	inactive: 'inactive' === item.status,
} );

// A plugins or themes table with its "16 installed · 3 active" subtitle (no
// active count for must-use plugins, which always run).
const packageCard = ( items, statusOf, { withActive = true } = {} ) => {
	const statuses = items.map( statusOf );
	const installed = sprintf(
		/* translators: %s: how many are installed. */
		_n( '%s installed', '%s installed', items.length ),
		formatCount( items.length )
	);
	return {
		subtitle: withActive
			? sprintf(
					/* translators: 1: e.g. "16 installed", 2: how many are active. */
					__( '%1$s · %2$s active' ),
					installed,
					formatCount(
						statuses.filter( ( status ) => ! status.inactive )
							.length
					)
			  )
			: installed,
		rows: items.map( ( item, i ) => ( {
			key: item.slug,
			name: item.name,
			slug: item.slug,
			version: item.version || EM_DASH,
			status: statuses[ i ].text,
			inactive: statuses[ i ].inactive,
		} ) ),
		report: tableReport(
			items.map( ( item, i ) => [ item, statuses[ i ] ] ),
			( [ item, status ] ) => [ item.name, item.version, status.text ]
		),
	};
};

const dropinsCard = ( dropins ) => ( {
	subtitle: sprintf(
		/* translators: 1: active drop-ins, 2: known drop-ins. */
		__( '%1$s of %2$s active' ),
		formatCount(
			dropins.filter( ( item ) => 'active' === item.status ).length
		),
		formatCount( dropins.length )
	),
	rows: dropins.map( ( item ) => ( {
		key: item.name,
		name: item.name,
		description: item.description,
		version: item.version || EM_DASH,
		status: labelOf( DROPIN_STATUS, item.status ),
		inactive: 'active' !== item.status,
	} ) ),
	// The report lists the drop-ins present on disk, active or switched off.
	report: tableReport(
		dropins.filter( ( item ) => 'inactive' !== item.status ),
		( item ) => [
			item.name,
			item.version,
			labelOf( DROPIN_STATUS, item.status ),
		]
	),
} );

const logsCard = ( logs ) => ( {
	subtitle: LOGS_SUBTITLE[ logs.truncated ? 'newest' : 'all' ],
	rows: logs.files.map( ( log ) => ( {
		key: log.name,
		file: log.name,
		size: formatBytes( log.bytes ),
		modified: utcStamp( log.modified_at, { seconds: false } ),
	} ) ),
	report: tableReport( logs.files, ( log ) => [
		log.name,
		formatBytes( log.bytes ),
		utcStamp( log.modified_at, { seconds: false } ),
	] ),
} );

// Soonest first; equal runs keep their order, an event with no run goes last.
export const cronOrder = ( a, b ) => {
	const at = ( event ) =>
		event.next_run ? new Date( event.next_run ).getTime() : NaN;
	const left = at( a );
	const right = at( b );
	if ( Number.isNaN( left ) || Number.isNaN( right ) ) {
		return Number( Number.isNaN( left ) ) - Number( Number.isNaN( right ) );
	}
	return left - right;
};

const cronCard = ( cron ) => {
	const events = [ ...cron ].sort( cronOrder );
	return {
		rows: events.map( ( event, i ) => ( {
			key: `${ event.hook }-${ i }`,
			next: cronRunText( event.next_run ),
			hook: event.hook,
		} ) ),
		// The screen says UTC once, in the column header; each report line says so.
		report: tableReport( events, ( event ) => [
			event.hook,
			event.next_run
				? sprintf(
						/* translators: %s: a date and time. */
						__( '%s UTC' ),
						cronRunText( event.next_run )
				  )
				: cronRunText( event.next_run ),
		] ),
	};
};

// `headers` maps each forwarding header and `REMOTE_ADDR` to its value, `null`
// when the request did not carry it.
const clientIpCard = ( clientIp ) => ( {
	rows: [
		fact( 'detected', __( 'Detected IP' ), clientIp.detected, {
			note: clientIp.source
				? sprintf(
						/* translators: %s: the header the address was read from. */
						__( 'via %s' ),
						clientIp.source
				  )
				: undefined,
		} ),
		fact( 'provider', __( 'Proxy or CDN provider' ), clientIp.provider ),
		...Object.entries( clientIp.headers ).map( ( [ name, value ] ) =>
			optionalFact( name, name, value, NOT_SENT )
		),
	],
} );

const fileAccessCard = ( files ) => ( {
	items: files.map( ( file ) => ( {
		key: file.key,
		label: labelOf( FILE_LABEL, file.key ),
		detail: file.path,
		text: labelOf( ACCESS, file.status ),
		ok:
			'writable' === file.status ||
			( 'missing' === file.status &&
				OPTIONAL_FILES.includes( file.key ) ),
	} ) ),
} );

// `source` is `core`, `other` or `<kind>:<slug>`.
const hookSource = ( source ) => {
	const [ kind, slug ] = String( source ?? '' ).split( ':' );
	const label = HOOK_SOURCE[ kind ];
	if ( 'function' === typeof label ) {
		return slug ? label( slug ) : EM_DASH;
	}
	return label ?? ( source || EM_DASH );
};

const signinHooksCard = ( hooks ) => ( {
	rows: hooks.map( ( hook, i ) => ( {
		key: `${ hook.hook }-${ hook.priority }-${ hook.function }-${ i }`,
		hook: hook.hook,
		priority: String( hook.priority ),
		owner: hook.class || EM_DASH,
		fn: hook.function,
		source: hookSource( hook.source ),
	} ) ),
	report: tableReport( hooks, ( hook ) => [
		`${ hook.hook } (${ hook.priority })`,
		[ hook.class, hook.function ].filter( Boolean ).join( '::' ),
		hookSource( hook.source ),
	] ),
} );

const firewallCard = ( firewall ) => ( {
	rows: [
		fact( 'mode', __( 'Mode' ), labelOf( FIREWALL_MODE, firewall.mode ) ),
		fact(
			'loads',
			__( 'Loads' ),
			labelOf( FIREWALL_LOADS, firewall.loads_with )
		),
		fact(
			'rule_storage',
			__( 'Rule storage' ),
			labelOf( RULE_STORAGE, firewall.rule_storage )
		),
		optionalFact(
			'log_folder',
			__( 'Log folder' ),
			firewall.log_folder,
			NOT_CREATED
		),
		...firewall.auto_prepend.map( ( entry ) =>
			optionalFact(
				entry.source,
				labelOf( PREPEND_LABEL, entry.source ),
				entry.value,
				NOT_SET
			)
		),
	],
} );

// One loopback as a status item: `null` is a request that could not be tried.
const loopbackItem = ( key, label, check ) => {
	if ( check.isPending ) {
		return { key, label, text: CHECKING, neutral: true };
	}
	if ( ! check.data ) {
		return { key, label, text: CHECK_FAILED, ok: false };
	}
	const loopback = check.data[ key ];
	if ( ! loopback ) {
		return { key, label, text: NOT_TESTED, neutral: true };
	}
	return {
		key,
		label,
		text: LOOPBACK[ Boolean( loopback.ok ) ],
		ok: Boolean( loopback.ok ),
		error: loopback.ok ? undefined : loopback.error || undefined,
	};
};

const connectivityCard = ( connectivity, check ) => ( {
	checks: [
		// Whether this site is linked to a Trafficmind account, not whether the
		// API answers now: the Outbound request test below tries that. A site
		// not linked yet is a state, not a failure.
		{
			key: 'api',
			label: __( 'Trafficmind account' ),
			text: CONNECTED[ Boolean( connectivity.api_connected ) ],
			ok: Boolean( connectivity.api_connected ),
			neutral: ! connectivity.api_connected,
		},
		loopbackItem( 'loopback', __( 'Loopback request' ), check ),
		loopbackItem( 'loopback_ipv6', __( 'IPv6 loopback' ), check ),
	],
	rows: [
		checkFact(
			'server_ips',
			__( 'Server IP addresses' ),
			check,
			( answer, ...id ) =>
				fact(
					...id,
					list(
						[
							answer.server_ips?.ipv4,
							answer.server_ips?.ipv6,
						].filter( Boolean )
					)
				)
		),
		fact( 'internal_ip', __( 'Internal IP' ), connectivity.internal_ip ),
		checkFact(
			'resolves_to',
			__( 'Site address resolves to' ),
			check,
			( answer, ...id ) => fact( ...id, list( answer.site_ipv4 ) )
		),
		checkFact(
			'resolves_to_ipv6',
			__( 'Site address IPv6' ),
			check,
			( answer, ...id ) =>
				optionalFact( ...id, list( answer.site_ipv6 ), NONE )
		),
	],
} );

const obj = ( value ) =>
	value && 'object' === typeof value && ! Array.isArray( value ) ? value : {};
const arr = ( value ) => ( Array.isArray( value ) ? value : [] );

// A section or list the route leaves out or sends as `null` reads empty, so
// a partial answer renders dashes instead of failing the tab.
const normalise = ( info ) => {
	const firewall = obj( info.firewall );
	const clientIp = obj( info.client_ip );
	const wordpress = obj( info.wordpress );
	const constants = obj( wordpress.constants );
	const database = obj( info.database );
	const logs = obj( info.logs );
	return {
		...info,
		durabl: obj( info.durabl ),
		server: obj( info.server ),
		database: { ...database, privileges: obj( database.privileges ) },
		wordpress: {
			...wordpress,
			constants: {
				...constants,
				groups: arr( constants.groups ).map( ( group ) => ( {
					...obj( group ),
					constants: arr( group?.constants ),
				} ) ),
			},
		},
		extensions: arr( info.extensions ),
		plugins: arr( info.plugins ),
		mu_plugins: arr( info.mu_plugins ),
		dropins: arr( info.dropins ),
		themes: arr( info.themes ),
		logs: { ...logs, files: arr( logs.files ) },
		cron: arr( info.cron ),
		client_ip: { ...clientIp, headers: obj( clientIp.headers ) },
		file_access: arr( info.file_access ),
		signin_hooks: arr( info.signin_hooks ),
		firewall: { ...firewall, auto_prepend: arr( firewall.auto_prepend ) },
		connectivity: obj( info.connectivity ),
	};
};

// A check's state as the cards read it: running (the first run or "Check
// again"), answered, or failed. A failed re-run drops the previous answer, so
// the card never shows it as if the check had just passed.
const checkState = ( check ) => ( {
	isPending: Boolean( check?.isPending || check?.isFetching ),
	data: check?.isError ? null : check?.data ?? null,
} );

const factReport = ( facts ) =>
	facts.map( ( item ) => ( {
		label: item.label,
		text: item.text,
		note: item.note,
	} ) );

/**
 * The tab's cards and the report Copy report writes, from one answer.
 *
 * @param {Object} answer                `GET /tools/site-info`
 * @param {Object} [checks]
 * @param {Object} [checks.time]         the time check: `{ isPending, isFetching, isError, data }`
 * @param {Object} [checks.connectivity] the connectivity check, the same shape
 * @return {{cards: Object, report: Array<{title: string, rows: Array}>}} the
 *         view model
 */
export const siteInfoSections = ( answer, checks = {} ) => {
	const info = normalise( answer );
	const time = checkState( checks.time );
	const connectivity = checkState( checks.connectivity );

	const cards = {
		durabl: {
			title: __( 'Durabl' ),
			subtitle: __( 'Plugin version, threat data and background tasks' ),
			...durablCard( info.durabl ),
		},
		server: {
			title: __( 'Server' ),
			subtitle: __( 'Web server, PHP and resources' ),
			...serverCard( info.server ),
		},
		time: {
			title: __( 'Time' ),
			subtitle: __( 'Server clock and time zones' ),
			...timeCard( info.server, time ),
		},
		database: {
			title: __( 'Database' ),
			subtitle: __( 'Engine, size and configuration' ),
			...databaseCard( info.database ),
		},
		wordpress: {
			title: __( 'WordPress' ),
			subtitle: __( 'Version, site address and wp-config.php constants' ),
			...wordpressCard( info.wordpress ),
		},
		extensions: {
			title: __( 'PHP extensions' ),
			subtitle: __(
				'Libraries used for backups, updates and secure connections'
			),
			...extensionsCard( info.extensions ),
		},
		plugins: {
			title: __( 'Plugins' ),
			...packageCard( info.plugins, pluginStatus ),
		},
		muPlugins: {
			title: __( 'Must-use plugins' ),
			...packageCard( info.mu_plugins, muPluginStatus, {
				withActive: false,
			} ),
		},
		dropins: {
			title: __( 'Drop-ins' ),
			...dropinsCard( info.dropins ),
		},
		themes: {
			title: __( 'Themes' ),
			...packageCard( info.themes, themeStatus ),
		},
		logs: {
			title: __( 'Logs' ),
			...logsCard( info.logs ),
		},
		cron: {
			title: __( 'Scheduled tasks' ),
			subtitle: __( 'Events registered with WP-Cron' ),
			...cronCard( info.cron ),
		},
		clientIp: {
			title: __( 'Client IP' ),
			subtitle: __(
				'Headers this server receives for the visitor’s address'
			),
			...clientIpCard( info.client_ip ),
		},
		fileAccess: {
			title: __( 'File access' ),
			subtitle: __( 'Folders and files Durabl reads and writes' ),
			...fileAccessCard( info.file_access ),
		},
		signinHooks: {
			title: __( 'Sign-in hooks' ),
			subtitle: __( 'Plugins that run when someone signs in' ),
			...signinHooksCard( info.signin_hooks ),
		},
		firewall: {
			title: __( 'Firewall' ),
			subtitle: __( 'How the firewall loads on this server' ),
			...firewallCard( info.firewall ),
		},
		connectivity: {
			title: __( 'Connectivity' ),
			subtitle: __( 'Connections to Trafficmind and back to this site' ),
			...connectivityCard( info.connectivity, connectivity ),
		},
	};

	// Every card, in the tab's order; a table as one line per row.
	const report = [
		{ title: cards.durabl.title, rows: factReport( cards.durabl.facts ) },
		{ title: cards.server.title, rows: factReport( cards.server.rows ) },
		{ title: cards.time.title, rows: factReport( cards.time.rows ) },
		{
			title: cards.database.title,
			rows: factReport( [
				...cards.database.facts,
				...cards.database.details,
			] ),
		},
		{
			title: cards.wordpress.title,
			rows: [
				...factReport( cards.wordpress.facts ),
				...cards.wordpress.groups.flatMap( ( group ) =>
					factReport( group.items )
				),
			],
		},
		{ title: cards.extensions.title, rows: cards.extensions.report },
		{ title: cards.plugins.title, rows: cards.plugins.report },
		{ title: cards.muPlugins.title, rows: cards.muPlugins.report },
		{ title: cards.dropins.title, rows: cards.dropins.report },
		{ title: cards.themes.title, rows: cards.themes.report },
		{ title: cards.logs.title, rows: cards.logs.report },
		{ title: cards.cron.title, rows: cards.cron.report },
		{
			title: cards.clientIp.title,
			rows: factReport( cards.clientIp.rows ),
		},
		{
			title: cards.fileAccess.title,
			rows: cards.fileAccess.items.map( ( item ) => ( {
				label: item.label,
				text: item.text,
				note: item.detail,
			} ) ),
		},
		{ title: cards.signinHooks.title, rows: cards.signinHooks.report },
		{
			title: cards.firewall.title,
			rows: factReport( cards.firewall.rows ),
		},
		{
			title: cards.connectivity.title,
			rows: [
				...cards.connectivity.checks.map( ( item ) => ( {
					label: item.label,
					text: item.text,
					note: item.error,
				} ) ),
				...factReport( cards.connectivity.rows ),
			],
		},
	];

	return { cards, report };
};
