import { __, sprintf } from 'lib/i18n';

import { useAddonFor } from 'hooks/useAddonCatalog';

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

const ScanCheckRow = ( { option } ) => {
	const {
		inputId,
		checked,
		locked,
		capability,
		needsConsent,
		consent,
		label,
		onChange,
	} = option;
	// A locked row shows the stored intent read-only; when that intent is on,
	// say why nothing runs yet, naming the add-on granting its capability. A row
	// waiting for its consent is read-only the same way, so neither takes a
	// click anywhere on the row, not only on its box.
	const disabled = locked || needsConsent;
	const helperId =
		( locked && checked ) || needsConsent
			? `${ inputId }-helper`
			: undefined;
	const addon = useAddonFor( locked && checked ? capability : null );
	const helper = addon
		? sprintf(
				/* translators: %s: add-on name, e.g. "Deep File Inspection". */
				__( 'Runs once the %s add-on is active' ),
				addon.name
		  )
		: __( 'Available when your plan includes this check' );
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
				{ helperId && ! needsConsent && (
					<p id={ helperId } className={ styles.checkHelper }>
						{ helper }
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
