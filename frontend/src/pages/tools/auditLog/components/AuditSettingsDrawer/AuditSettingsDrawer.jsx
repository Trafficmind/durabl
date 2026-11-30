import { __, sprintf } from 'lib/i18n';
import { Button } from 'components/Button';
import { DisabledFieldset } from 'components/DisabledFieldset';
import { Drawer } from 'components/Drawer';
import { Note } from 'components/Note';
import { RadioCard } from 'components/RadioCard';
import { Select } from 'components/Select';
import { LOG_MODES } from 'lib/auditLog';
import { RETENTION_LABEL, RETENTION_OPTIONS } from '../../display';
import { useAuditSettingsDrawer } from './hooks/useAuditSettingsDrawer';
import styles from './styles.module.css';

const TITLE = __( 'Audit log settings' );

const MODE_TEXT = {
	disabled: {
		title: __( 'Off' ),
		description: __( 'Don’t record any events' ),
	},
	significant: {
		title: __( 'Security events' ),
		description: __(
			'Sign-ins, user and role changes, plugin, theme and core updates, and settings changes'
		),
	},
	all: {
		title: __( 'All events' ),
		description: __(
			'Security events, plus content changes such as edits to posts and pages'
		),
	},
};

// The fixed paragraphs of the note; the retention one is built from the
// chosen period, so the note reads as a few short facts.
const HISTORY_TEXT = [
	__(
		'With a subscription, records are also kept on Trafficmind for two years. This needs the Diagnostic logs agreement in Settings → Privacy and data.'
	),
	__(
		'Passwords, keys and tokens are never stored or sent. What is sent has IP addresses shortened and email addresses masked.'
	),
];

// `ActionLogsShipper::state()`, as the settings route reports it.
const HISTORY_STATE_TEXT = {
	active: __( 'Records are being sent to Trafficmind' ),
	needs_consent: __(
		'Turn on Diagnostic logs under Settings → Privacy and data to keep two years of records'
	),
	needs_subscription: __(
		'Without a subscription, records stay on this site only'
	),
};

/**
 * Audit log settings (Tools design): which events the audit log records and
 * how long this site keeps them, opened from the gear in the Recent events
 * header.
 *
 * @param {Object}   props
 * @param {boolean}  props.open
 * @param {Function} props.onClose
 */
export const AuditSettingsDrawer = ( { open, onClose } ) => {
	const {
		ready,
		mode,
		setMode,
		retention,
		setRetention,
		history,
		canSave,
		saving,
		handleSave,
	} = useAuditSettingsDrawer( { open, onClose } );

	return (
		<Drawer
			open={ open }
			onClose={ onClose }
			title={ TITLE }
			subtitle={ __( 'Select the events this log records' ) }
		>
			<DisabledFieldset disabled={ ! ready }>
				<div
					className={ styles.modes }
					role="radiogroup"
					aria-label={ __( 'Events to record' ) }
				>
					{ LOG_MODES.map( ( key ) => (
						<RadioCard
							key={ key }
							name="tm-audit-mode"
							value={ key }
							checked={ ready && key === mode }
							onChange={ setMode }
							title={ MODE_TEXT[ key ].title }
							description={ MODE_TEXT[ key ].description }
						/>
					) ) }
				</div>
				<div className={ styles.field }>
					<span id="tm-audit-retention" className={ styles.label }>
						{ __( 'Keep records for' ) }
					</span>
					<Select
						options={ RETENTION_OPTIONS }
						value={ retention }
						onChange={ setRetention }
						ariaLabelledBy="tm-audit-retention"
					/>
				</div>
			</DisabledFieldset>

			<Note fill className={ styles.history }>
				<span className={ styles.paragraphs }>
					<span>
						{ sprintf(
							/* translators: %s: how long an audit log record is kept. */
							__( 'This site keeps records for %s' ),
							RETENTION_LABEL[ retention ]
						) }
					</span>
					{ HISTORY_TEXT.map( ( text ) => (
						<span key={ text }>{ text }</span>
					) ) }
					{ HISTORY_STATE_TEXT[ history ] && (
						<span className={ styles.state }>
							{ HISTORY_STATE_TEXT[ history ] }
						</span>
					) }
				</span>
			</Note>

			<div className={ styles.footer }>
				<Button variant="secondary" size="lg" onClick={ onClose }>
					{ __( 'Cancel' ) }
				</Button>
				<Button
					size="lg"
					onClick={ handleSave }
					disabled={ ! canSave }
					loading={ saving }
				>
					{ __( 'Save changes' ) }
				</Button>
			</div>
		</Drawer>
	);
};
