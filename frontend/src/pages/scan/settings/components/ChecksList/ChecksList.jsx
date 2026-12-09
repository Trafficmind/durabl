import { __, sprintf } from 'lib/i18n';

import { useAddonFor } from 'hooks/useAddonCatalog';
import {
	useHeldByAnotherAccount,
	useReconnectRequired,
} from 'hooks/useLicense';

import { Checkbox } from 'components/Checkbox';
import { PremiumBadge } from 'components/PremiumBadge';
import { PageCard } from 'components/PageCard';

import {
	keepWordsUnselected,
	rowClickHandler,
} from '../../../../../lib/rowClick';
import styles from '../../settings.module.css';

const { adminUrls = {} } = window.durabl ?? {};
// Settings → General's Privacy and data card scrolls itself into view.
const privacyUrl = `${
	adminUrls.settings ?? 'admin.php?page=durabl-settings'
}#privacy`;

// What the row says while its check waits for a Privacy and data consent, by the
// consent's key; each sentence is translated on its own.
const CONSENT_NOTES = {
	file_audit: __(
		'Nothing is sent until Remote malware analysis is turned on in Privacy and data'
	),
	site_reputation: __(
		'Nothing is checked until Site reputation checks is turned on in Privacy and data'
	),
	vulnerability_scan: __(
		'Nothing is checked until Vulnerability database lookup is turned on in Privacy and data'
	),
};
const CONSENT_NOTE_FALLBACK = __(
	'Nothing is checked until its consent is turned on in Privacy and data'
);

// What an editable row says while its check covers less without an account and
// without Vulnerability database lookup (`ScanGeneral::CONSENT_WIDENED`), by the
// option's id.
const LIMITED_NOTES = {
	plugin_file_hash: __(
		'Without a Trafficmind account, plugins updated from outside WordPress.org are checked only after Vulnerability database lookup is turned on in Privacy and data'
	),
	theme_file_hash: __(
		'Without a Trafficmind account, themes other than the WordPress default themes are checked only after Vulnerability database lookup is turned on in Privacy and data'
	),
};

const ScanCheckRow = ( { option } ) => {
	const {
		id,
		inputId,
		checked,
		locked,
		capability,
		needsConsent,
		consent,
		limitedWithoutConsent,
		label,
		onChange,
	} = option;
	const limitedNote =
		limitedWithoutConsent && ! locked ? LIMITED_NOTES[ id ] ?? null : null;
	// A locked row shows the stored intent read-only; when that intent is on,
	// say why nothing runs yet, naming the add-on granting its capability. A row
	// waiting for its consent is read-only the same way, so neither takes a
	// click anywhere on the row, not only on its box.
	const disabled = locked || needsConsent;
	const helperId =
		( locked && checked ) || needsConsent || limitedNote
			? `${ inputId }-helper`
			: undefined;
	// While the panel rejects the token every check reads locked whatever the
	// site holds, and a partner's plan is changed from that account: neither
	// names an add-on. The rejected token wins, as everywhere else.
	const reconnect = useReconnectRequired();
	const elsewhere = useHeldByAnotherAccount();
	const addon = useAddonFor(
		locked && checked && ! reconnect && ! elsewhere ? capability : null
	);
	// Every sentence is translated unconditionally and only the result is
	// chosen, so the minifier cannot fold the calls into one.
	const named = addon
		? sprintf(
				/* translators: %s: add-on name, e.g. "Deep File Inspection". */
				__( 'Runs once the %s add-on is active' ),
				addon.name
		  )
		: '';
	const generic = __( 'Available when your plan includes this check' );
	const rejected = __(
		"Trafficmind rejected this installation's connection token. Reconnect the account to restore cloud features."
	);
	const partner = __(
		'This site’s plan belongs to another Trafficmind account. Change it from that account.'
	);
	let helper = named || generic;
	if ( reconnect ) {
		helper = rejected;
	} else if ( elsewhere ) {
		helper = partner;
	}
	return (
		<div
			className={ `${ styles.checkRow } ${
				disabled ? styles.checkRowLocked : styles.checkRowClickable
			}` }
			onClick={ rowClickHandler(
				disabled ? undefined : () => onChange( ! checked )
			) }
			onMouseDown={ keepWordsUnselected }
			data-check-row={ disabled ? undefined : '' }
			role="presentation"
		>
			{ /* Disabled: the grey box keeps the stored intent's tick visible,
			     in a neutral colour (`Checkbox` `filled`, disabled). */ }
			<Checkbox
				filled
				id={ inputId }
				checked={ checked }
				disabled={ disabled }
				aria-describedby={ helperId }
				onChange={ ( e ) => onChange( e.target.checked ) }
			/>
			<div className={ styles.checkText }>
				<label htmlFor={ inputId } className={ styles.checkLabel }>
					{ label }
				</label>
				{ helperId && ! needsConsent && ! limitedNote && (
					<p id={ helperId } className={ styles.checkHelper }>
						{ helper }
					</p>
				) }
				{ limitedNote && ! needsConsent && (
					<p id={ helperId } className={ styles.checkHelper }>
						{ limitedNote }{ ' ' }
						<a
							href={ privacyUrl }
							className={ styles.checkHelperLink }
						>
							{ __( 'Turn it on' ) }
						</a>
					</p>
				) }
				{ needsConsent && (
					<p id={ helperId } className={ styles.checkHelper }>
						{ CONSENT_NOTES[ consent ] ?? CONSENT_NOTE_FALLBACK }{ ' ' }
						<a
							href={ privacyUrl }
							className={ styles.checkHelperLink }
						>
							{ __( 'Turn it on' ) }
						</a>
					</p>
				) }
			</div>
			{ locked && <PremiumBadge /> }
		</div>
	);
};

// A locked row renders the stored intent (`intent`), every other row the
// effective value (`checks`); the two differ only while a gate holds.
export const ChecksList = ( { options, checks, intent, onCheckChange } ) => {
	const rows = ( options ?? [] ).map( ( opt ) => ( {
		id: opt.id,
		label: opt.label,
		locked: opt.locked,
		capability: opt.capability,
		needsConsent: opt.needsConsent,
		consent: opt.consent,
		limitedWithoutConsent: opt.limitedWithoutConsent,
		inputId: `tm-check-${ opt.id }`,
		checked: !! ( opt.locked || opt.needsConsent ? intent : checks )?.[
			opt.id
		],
		onChange: ( enabled ) => onCheckChange( opt.id, enabled ),
	} ) );

	return (
		<PageCard
			surface
			title={ __( 'Scan Checks' ) }
			contentClassName={ styles.checksList }
		>
			{ rows.map( ( opt ) => (
				<ScanCheckRow key={ opt.id } option={ opt } />
			) ) }
		</PageCard>
	);
};
