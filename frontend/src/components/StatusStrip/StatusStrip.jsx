import classNames from 'classnames';
import { __, _n, sprintf } from 'lib/i18n';
import {
	CloudIcon,
	RefreshCwIcon,
	ShieldAlertIcon,
	ShieldHalfIcon,
} from 'assets/icons';
import { InfoTooltip } from 'components/InfoTooltip';
import {
	AccountKeys,
	ActionKeys,
	ProtectionKeys,
	ProtectionSubjects,
	SYNC_STALE_AFTER_SECONDS,
	SyncKeys,
	Tones,
	WarningKeys,
	accountTone,
	protectionTone,
	syncAgeBucket,
	syncTone,
} from 'lib/statusStrip';
import { useStatusStrip } from './hooks/useStatusStrip';
import styles from './styles.module.css';

const STALE_AFTER_HOURS = SYNC_STALE_AFTER_SECONDS / ( 60 * 60 );

export const ACTION_LABELS = {
	[ ActionKeys.CONNECT ]: __( 'Connect account' ),
	[ ActionKeys.RECONNECT ]: __( 'Reconnect account' ),
	[ ActionKeys.DISCONNECT ]: __( 'Disconnect account' ),
	[ ActionKeys.CONNECTION_RECOVERY ]: __( 'Review connection address' ),
	[ ActionKeys.FINISH_SETUP ]: __( 'Finish setup' ),
	[ ActionKeys.REVIEW_SITES ]: __( 'Review sites' ),
	[ ActionKeys.LINK_DOMAIN ]: __( 'Link domain' ),
};

const TONE_CLASS = {
	[ Tones.ON ]: styles.toneOn,
	[ Tones.ACCENT ]: styles.toneAccent,
	[ Tones.NEUTRAL ]: styles.toneNeutral,
	[ Tones.WARN ]: styles.toneWarn,
	[ Tones.CRITICAL ]: styles.toneCritical,
};

// Whose protection the segment describes, as its label.
export const PROTECTION_LABEL = {
	[ ProtectionSubjects.INSTALLATION ]: __( 'Protection' ),
	[ ProtectionSubjects.MAIN_SITE ]: __( 'Main site protection' ),
};

// The state at a glance; the sentence behind it is the tooltip.
export const PROTECTION_VALUE = {
	[ ProtectionKeys.EDGE ]: __( 'Trafficmind edge' ),
	[ ProtectionKeys.EDGE_ALL ]: __( 'Edge on every site' ),
	[ ProtectionKeys.MIXED ]: __( 'Edge on some sites' ),
	[ ProtectionKeys.LOCAL ]: __( 'Local' ),
	[ ProtectionKeys.LOCAL_UNLINKED ]: __( 'Local' ),
	[ ProtectionKeys.LOCAL_CHECKING ]: __( 'Local, checking edge' ),
	[ ProtectionKeys.LOCAL_SETUP ]: __( 'Local, edge setup unfinished' ),
};

// Host-level answers, per subject: the only site (or every blog), or the main site
// alone on a network screen with no coverage.
export const HOST_PROTECTION_TEXT = {
	[ ProtectionKeys.EDGE ]: {
		[ ProtectionSubjects.INSTALLATION ]: __(
			'Protection runs on the Trafficmind edge'
		),
		[ ProtectionSubjects.MAIN_SITE ]: __(
			'Protection for the main site runs on the Trafficmind edge'
		),
	},
	[ ProtectionKeys.LOCAL_SETUP ]: {
		[ ProtectionSubjects.INSTALLATION ]: __(
			'Protected locally — edge setup is not finished'
		),
		[ ProtectionSubjects.MAIN_SITE ]: __(
			'Protected locally — edge setup for the main site is not finished'
		),
	},
	[ ProtectionKeys.LOCAL_CHECKING ]: {
		[ ProtectionSubjects.INSTALLATION ]: __(
			'Protected locally — checking edge status'
		),
		[ ProtectionSubjects.MAIN_SITE ]: __(
			'Protected locally — checking edge status for the main site'
		),
	},
	[ ProtectionKeys.LOCAL ]: {
		[ ProtectionSubjects.INSTALLATION ]: __(
			'Protection runs locally on this server'
		),
		[ ProtectionSubjects.MAIN_SITE ]: __(
			'Protection for the main site runs locally on this server'
		),
	},
};

// Network-wide answers: a state, never a count — the edge serves hosts, and
// several sites can share one. No linked domain is the installation's answer too:
// the zone is the network's, so it does not depend on the subject.
export const NETWORK_PROTECTION_TEXT = {
	[ ProtectionKeys.LOCAL_UNLINKED ]: __(
		'Local · link a domain to move protection to the edge'
	),
	[ ProtectionKeys.EDGE_ALL ]: __( 'Edge protection on every site' ),
	[ ProtectionKeys.MIXED ]: __(
		'Edge protection on some sites; the rest are protected locally'
	),
};

export const protectionText = ( { key }, subject ) =>
	NETWORK_PROTECTION_TEXT[ key ] ??
	( HOST_PROTECTION_TEXT[ key ] ??
		HOST_PROTECTION_TEXT[ ProtectionKeys.LOCAL ] )[ subject ];

export const protectionValue = ( { key } ) =>
	PROTECTION_VALUE[ key ] ?? PROTECTION_VALUE[ ProtectionKeys.LOCAL ];

// Every text below is looked up from a table holding one `__()`/`_n()` per string,
// never chosen by a ternary, an `if`/`return` chain or a `switch`: Terser folds
// `c ? __( 'A' ) : __( 'B' )` into `__( c ? 'A' : 'B' )`, and the extractor, which
// reads the minified bundle, then drops both strings from the catalogue.

// The service when connected, else what the installation is.
const ACCOUNT_NAME = {
	connected: __( 'Trafficmind cloud' ),
	disconnected: __( 'Not connected' ),
};

export const accountName = ( { key } ) =>
	ACCOUNT_NAME[
		AccountKeys.DISCONNECTED === key ? 'disconnected' : 'connected'
	];

const ACCOUNT_PLAN = {
	[ AccountKeys.DISCONNECTED ]: __( 'Local mode' ),
	[ AccountKeys.FREE ]: __( 'Free' ),
	[ AccountKeys.PREMIUM ]: __( 'Premium' ),
};

// A lapsed subscription is named by its own lifecycle label (`Canceled`).
export const accountText = ( { key, statusLabel } ) =>
	AccountKeys.LAPSED === key
		? statusLabel
		: ACCOUNT_PLAN[ key ] ?? ACCOUNT_PLAN[ AccountKeys.PREMIUM ];

const AGE_TEXT = {
	now: () => __( 'Just now' ),
	minute: ( count ) =>
		sprintf(
			/* translators: %d: minutes since the last sync */
			_n( '%d minute ago', '%d minutes ago', count ),
			count
		),
	hour: ( count ) =>
		sprintf(
			/* translators: %d: hours since the last sync */
			_n( '%d hour ago', '%d hours ago', count ),
			count
		),
	yesterday: () => __( 'Yesterday' ),
	day: ( count ) =>
		sprintf(
			/* translators: %d: days since the last sync */
			_n( '%d day ago', '%d days ago', count ),
			count
		),
};

const SYNC_TEXT = {
	[ SyncKeys.PENDING ]: __( 'Waiting for the first sync' ),
	[ SyncKeys.NEVER_STALE ]: __( 'Never since connecting' ),
};

export const syncText = ( { key, ageSeconds } ) => {
	if ( SYNC_TEXT[ key ] ) {
		return SYNC_TEXT[ key ];
	}

	const { unit, count } = syncAgeBucket( ageSeconds );

	return ( AGE_TEXT[ unit ] ?? AGE_TEXT.day )( count );
};

const WARNING_TEXT = {
	[ WarningKeys.RECONNECT_REQUIRED ]: __(
		"Trafficmind rejected this installation's connection token. Reconnect the account to restore cloud features."
	),
	[ WarningKeys.DOMAIN_CONFLICT ]: __(
		'Trafficmind detected this installation on a different domain. Disconnect the account or contact support.'
	),
	[ WarningKeys.COPY_CONFLICT ]: __(
		'This site may be a copy of the connected site, such as a staging site. Disconnecting a copy would disconnect the original site, so review the connection address in Settings: deactivate Durabl on a copy, or confirm the address of the connected site.'
	),
	[ WarningKeys.SUSPICIOUS ]: __(
		'Trafficmind detected suspicious installation activity. Reconnect the account or contact support.'
	),
};

const SYNC_WARNING_TEXT = {
	stale: sprintf(
		/* translators: %d: hours without a successful sync */
		_n(
			'Trafficmind has not synced with this installation for over %d hour. Plan and security flags may be out of date.',
			'Trafficmind has not synced with this installation for over %d hours. Plan and security flags may be out of date.',
			STALE_AFTER_HOURS
		),
		STALE_AFTER_HOURS
	),
	never: __(
		'Trafficmind has not synced with this installation since it was connected. Check that WP-Cron runs on this server.'
	),
};

export const warningText = ( warning, sync ) =>
	WarningKeys.SYNC_STALE === warning
		? SYNC_WARNING_TEXT[
				SyncKeys.NEVER_STALE === sync?.key ? 'never' : 'stale'
		  ]
		: WARNING_TEXT[ warning ];

const Pill = ( { tone, children } ) => (
	<span className={ classNames( styles.pill, TONE_CLASS[ tone ] ) }>
		{ children }
	</span>
);

// The icon tile carries the fact's own tone, so the row's state is legible before
// any of it is read — the pill repeats it in words for everyone else.
const Fact = ( { icon, label, tone, children } ) => (
	<li className={ styles.fact }>
		<span
			className={ classNames( styles.icon, TONE_CLASS[ tone ] ) }
			aria-hidden="true"
		>
			{ icon }
		</span>
		<span className={ styles.body }>
			<span className={ styles.label }>{ label }</span>
			<span className={ styles.value }>{ children }</span>
		</span>
	</li>
);

const Link = ( { link, className } ) =>
	link ? (
		<a className={ className } href={ link.href }>
			{ ACTION_LABELS[ link.key ] }
		</a>
	) : null;

/**
 * The persistent status line above every plugin page of a screen that manages the
 * network (single-site or the network admin; nothing on a subsite screen): where
 * protection runs, the account and its plan, how fresh the last sync is, and at
 * most one warning with the control that clears it. Bootstrap data only — see
 * `useStatusStrip`.
 *
 * A named region rather than a live region: it is a standing state present at
 * first render, and announcing it on every page load would only interrupt.
 *
 * `inline` is the compact form the Dashboard shows in its header's chips row
 * while the setup drawer is open (design: Dashboard · Setup checklist): the facts
 * and the account's action only — no card, no last sync, no warning line.
 *
 * @param {Object}  props
 * @param {boolean} [props.inline]
 */
export const StatusStrip = ( { inline = false } ) => {
	const {
		visible,
		protection,
		protectionSubject,
		action,
		account,
		sync,
		warning,
		warningLink,
	} = useStatusStrip();

	if ( ! visible ) {
		return null;
	}

	return (
		<section
			className={ inline ? styles.stripInline : styles.strip }
			aria-label={ __( 'Durabl status' ) }
		>
			<div className={ styles.row }>
				<ul className={ styles.facts }>
					<Fact
						icon={ <ShieldHalfIcon size={ 18 } /> }
						label={ PROTECTION_LABEL[ protectionSubject ] }
						tone={ protectionTone( protection ) }
					>
						<Pill tone={ protectionTone( protection ) }>
							{ protectionValue( protection ) }
						</Pill>
						<InfoTooltip
							iconSize={ 14 }
							tooltip={ protectionText(
								protection,
								protectionSubject
							) }
						/>
					</Fact>
					<Fact
						icon={ <CloudIcon size={ 18 } /> }
						label={ __( 'Account' ) }
						tone={ accountTone( account ) }
					>
						<span>{ accountName( account ) }</span>
						<Pill tone={ accountTone( account ) }>
							{ accountText( account ) }
						</Pill>
						{ account.statusLabel &&
							AccountKeys.PREMIUM === account.key && (
								<Pill tone={ Tones.WARN }>
									{ account.statusLabel }
								</Pill>
							) }
					</Fact>
					{ sync && ! inline && (
						<Fact
							icon={ <RefreshCwIcon size={ 18 } /> }
							label={ __( 'Last sync' ) }
							tone={ syncTone( sync ) }
						>
							<span className={ TONE_CLASS[ syncTone( sync ) ] }>
								{ syncText( sync ) }
							</span>
						</Fact>
					) }
				</ul>
				<Link link={ action } className={ styles.action } />
			</div>
			{ warning && ! inline && (
				<p
					className={ classNames(
						styles.warning,
						WarningKeys.RECONNECT_REQUIRED === warning
							? styles.warningCritical
							: styles.warningCaution
					) }
				>
					<ShieldAlertIcon
						size={ 18 }
						className={ styles.warningIcon }
						aria-hidden="true"
					/>
					<span className={ styles.warningText }>
						{ warningText( warning, sync ) }
					</span>
					<Link link={ warningLink } className={ styles.action } />
				</p>
			) }
		</section>
	);
};
