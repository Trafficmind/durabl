import classNames from 'classnames';
import { __, sprintf } from 'lib/i18n';

import { FilesIcon, GlobeLucideIcon, LockLucideIcon } from 'assets/icons';

import { Badge, BadgeTones } from 'components/Badge';
import { Button } from 'components/Button';
import { ConfirmModal } from 'components/ConfirmModal';
import { CopyButton } from 'components/CopyButton';
import { IconTile } from 'components/IconTile';
import { Note } from 'components/Note';
import { TextInput } from 'components/TextInput';
import { Toggle } from 'components/Toggle';
import { TruncatedLabel } from 'components/TruncatedLabel';
import { clickableRowProps } from '../../../../../lib/rowClick';
import { CustomHostStatuses } from './hooks/customHost';
import { useCdnCustomHost } from './hooks/useCdnCustomHost';

import cdnStyles from '../../../cdn.module.css';
import styles from './styles.module.css';

// Every text is translated up front and looked up by key, so no ternary ever
// chooses between two `__()` calls.
const STATUS_PILL = {
	[ CustomHostStatuses.PENDING_DNS ]: {
		tone: BadgeTones.CAUTION,
		label: __( 'Waiting for DNS record' ),
	},
	[ CustomHostStatuses.ISSUING ]: {
		tone: BadgeTones.ACCENT,
		label: __( 'Issuing certificate' ),
	},
	[ CustomHostStatuses.ACTIVE ]: {
		tone: BadgeTones.SUCCESS,
		className: cdnStyles.badgeSuccess,
		label: __( 'Active' ),
	},
	[ CustomHostStatuses.FAILED ]: {
		tone: BadgeTones.CRITICAL,
		className: cdnStyles.badgeCritical,
		label: __( 'Certificate issuance failed' ),
	},
};

// What the operator still has to do or wait for. An active host has nothing
// left to do, so it has no hint: the pill and the expiry line say it all
// (Figma 12600:174458).
const STATUS_HINT = {
	[ CustomHostStatuses.PENDING_DNS ]: __(
		'Add this record at your DNS provider. We check it every few minutes, or you can check it now.'
	),
	[ CustomHostStatuses.ISSUING ]: __(
		'The DNS record is in place. Files keep loading from the CDN host until the certificate is ready.'
	),
	[ CustomHostStatuses.FAILED ]: __(
		'Files keep loading from the CDN host. Check the DNS record, then check again to retry.'
	),
};

const ERROR_TEXT = {
	cname_missing: __( 'No CNAME record was found for this domain' ),
	cname_mismatch: __( 'The CNAME record points to a different target' ),
	dns_lookup_failed: __(
		'The DNS lookup failed. Try again in a few minutes.'
	),
	issuance_failed: __( 'The certificate could not be issued' ),
	zone_of_another_account: __(
		'This domain belongs to a Trafficmind zone of another account, so it cannot be used here'
	),
};

const ERROR_DETAIL = ( detail ) =>
	sprintf(
		/* translators: %s: technical detail reported by the DNS check or the certificate authority */
		__( 'Details: %s' ),
		detail
	);

const EXPIRES = ( date ) =>
	sprintf(
		/* translators: %s: the date the custom domain's certificate expires */
		__( 'SSL valid until %s · Auto-renews' ),
		date
	);

// Figma 12600:174458 draws the record's copy glyph ("files") and the expiry
// line's lock at 16px on a 1.3px stroke; the strokes are in the icons' own
// units, 20 for FilesIcon and 24 for the lucide lock.
const ICON_SIZE = 16;
const COPY_STROKE = ( 1.3 * 20 ) / ICON_SIZE;
const LOCK_STROKE = ( 1.3 * 24 ) / ICON_SIZE;

const RecordCopyIcon = ( props ) => (
	<FilesIcon { ...props } strokeWidth={ COPY_STROKE } />
);

const CONFIRM_BODY = ( host ) =>
	sprintf(
		/* translators: %s: the custom domain, e.g. cdn.example.com */
		__(
			'Files will load from the CDN host again, and the certificate for %s will be removed. You can add the domain again later.'
		),
		host
	);

const HOST_PREVIEW = ( host ) =>
	sprintf(
		/* translators: %s: the custom domain being entered, e.g. cdn.example.com */
		__(
			'Your files will load from %s. After saving, you add one DNS record for it.'
		),
		host
	);

// What Save does to the registered host when it is changed. In zone mode the
// new host joins the zone at once; in CNAME mode it starts over from the DNS
// record, so the files fall back to the CDN host meanwhile.
const CHANGE_WARNING = {
	cname: ( host ) =>
		sprintf(
			/* translators: %s: the custom domain being replaced, e.g. cdn.example.com */
			__(
				'Saving removes %s right away. Files load from the CDN host until the new domain has its DNS record and certificate.'
			),
			host
		),
	zone: ( host ) =>
		sprintf(
			/* translators: %s: the custom domain being replaced, e.g. cdn.example.com */
			__(
				'Saving removes %s from your zone and adds the new domain in its place. Files keep loading from your own domain.'
			),
			host
		),
};

const ZONE_HINT = __(
	"The DNS record for this domain is managed in your site's connected Trafficmind zone, and the zone's certificate already covers it. Nothing to add at your DNS provider."
);

const CHECK_BUTTON = {
	busy: __( 'Checking…' ),
	idle: __( 'Check DNS' ),
};

const SUBTITLE = __( 'Serve assets from a subdomain of your site' );

const COPY_NOTE = __(
	'This site may be a copy of another connected site, so the custom domain belongs to the original and cannot be removed from here'
);

const RECOVERY_LINK = __( 'Review connection address' );

/**
 * One cell of the DNS record: its label, the value and, when named, a copy
 * control. The type is a fixed word (CNAME), so the design gives it none.
 *
 * @param {Object} props
 * @param {string} props.label
 * @param {string} props.value
 * @param {string} [props.copyLabel] the copy control's name, one per cell
 */
const RecordField = ( { label, value, copyLabel } ) => (
	<div className={ styles.field }>
		<span className={ styles.fieldLabel }>{ label }</span>
		<div className={ styles.fieldRow }>
			<TruncatedLabel
				bare
				className={ styles.value }
				text={ value || '—' }
			/>
			{ value && copyLabel ? (
				<CopyButton
					text={ value }
					label={ copyLabel }
					size={ ICON_SIZE }
					Icon={ RecordCopyIcon }
					className={ styles.copy }
				/>
			) : null }
		</div>
	</div>
);

/**
 * The subdomain field in front of the site domain, with the actions beside it:
 * Save for a new host, Cancel and Save while a registered one is changed. A
 * form: Enter in the field saves as Save does.
 *
 * @param {Object}   props
 * @param {string}   props.labelDraft
 * @param {Function} props.setLabelDraft
 * @param {boolean}  props.labelInvalid
 * @param {string}   props.domain
 * @param {boolean}  props.saveDisabled
 * @param {Function} props.onSave
 * @param {Function} [props.onCancel]       shown as Cancel when set
 * @param {boolean}  [props.cancelDisabled]
 * @param {Node}     [props.children]       the line under the field
 */
const HostForm = ( {
	labelDraft,
	setLabelDraft,
	labelInvalid,
	domain,
	saveDisabled,
	onSave,
	onCancel,
	cancelDisabled,
	children,
} ) => (
	<form className={ styles.form } noValidate onSubmit={ onSave }>
		<label className={ styles.formLabel } htmlFor="durabl-cdn-custom-host">
			{ __( 'Subdomain' ) }
		</label>
		<div className={ styles.formRow }>
			<span className={ styles.labelInput }>
				<TextInput
					id="durabl-cdn-custom-host"
					value={ labelDraft }
					onChange={ setLabelDraft }
					placeholder="cdn"
					invalid={ labelInvalid }
					maxLength={ 63 }
					spellCheck={ false }
				/>
			</span>
			<TruncatedLabel
				bare
				className={ styles.domain }
				text={ `.${ domain }` }
			/>
			{ onCancel ? (
				<Button
					variant="secondary"
					onClick={ onCancel }
					disabled={ cancelDisabled }
				>
					{ __( 'Cancel' ) }
				</Button>
			) : null }
			<Button
				// Figma 10815:86264: the set's s, accent main.
				type="submit"
				disabled={ saveDisabled }
			>
				{ __( 'Save' ) }
			</Button>
		</div>
		{ children }
	</form>
);

/**
 * The storage's custom domain, a tile of the CDN domain card with the
 * registered host, the status pill and the toggle; once on, under the tile the
 * host form, then the DNS record panel (the CNAME record to add, with the check
 * button in its header), what is left to do while the host is not yet active,
 * and the certificate's expiry once it is. In zone mode the record lives in the
 * site's connected zone, so the record and the check button give way to a note
 * saying so. Change domain swaps the details of a registered host for the form,
 * filled with its label, and a warning of what Save does to it. Rendered only
 * while a storage exists.
 */
export const CdnCustomHost = () => {
	const {
		visible,
		enabled,
		registered,
		labelDraft,
		setLabelDraft,
		domain,
		host,
		labelInvalid,
		saveDisabled,
		editing,
		currentHost,
		record,
		zoneManaged,
		status,
		removeLocked,
		recoveryUrl,
		errorCode,
		errorDetail,
		expiresAt,
		busy,
		verifying,
		removing,
		confirmOpen,
		handleToggle,
		handleTileClick,
		handleSave,
		handleEdit,
		handleCancelEdit,
		handleVerify,
		handleConfirmRemove,
		handleCancelRemove,
	} = useCdnCustomHost();

	if ( ! visible ) {
		return null;
	}

	const pill = STATUS_PILL[ status ];
	const changeShown = registered && ! editing;
	const pillShown = registered && !! pill;

	return (
		<>
			{ /* The query container: on a narrow tile the status moves under
			     the title, and the switch keeps its place on the first line. */ }
			<div className={ styles.tileFrame }>
				<div
					className={ classNames( cdnStyles.inset, styles.tile ) }
					{ ...clickableRowProps( handleTileClick ) }
				>
					<IconTile className={ cdnStyles.iconTile }>
						<GlobeLucideIcon size={ 20 } strokeWidth={ 1.56 } />
					</IconTile>
					<div className={ styles.titleBlock }>
						<span className={ styles.title }>
							{ __( 'Custom domain' ) }
						</span>
						<TruncatedLabel
							bare
							className={ styles.subtitle }
							text={
								registered && record?.name
									? record.name
									: SUBTITLE
							}
						/>
					</div>
					{ changeShown || pillShown ? (
						<div className={ styles.status }>
							{ changeShown ? (
								<Button
									variant="link"
									size="sm"
									onClick={ handleEdit }
									disabled={ busy }
								>
									{ __( 'Change domain' ) }
								</Button>
							) : null }
							{ pillShown ? (
								<Badge
									tone={ pill.tone }
									className={ classNames(
										cdnStyles.badge,
										pill.className
									) }
								>
									{ pill.label }
								</Badge>
							) : null }
						</div>
					) : null }
					<span className={ styles.switch }>
						<Toggle
							active={ enabled }
							disabled={ busy || removeLocked }
							onClick={ handleToggle }
							label={ __( 'Custom CDN domain' ) }
						/>
					</span>
				</div>
			</div>

			{ enabled ? (
				<div className={ styles.body }>
					{ removeLocked ? (
						<Note tone="caution" fill>
							{ COPY_NOTE }{ ' ' }
							<a href={ recoveryUrl }>{ RECOVERY_LINK }</a>
						</Note>
					) : null }
					{ ! registered && ! domain ? (
						<p className={ styles.hint }>
							{ __(
								'A custom domain needs a site on a registered domain name, not an IP address or a local name'
							) }
						</p>
					) : null }

					{ ! registered && domain ? (
						<HostForm
							labelDraft={ labelDraft }
							setLabelDraft={ setLabelDraft }
							labelInvalid={ labelInvalid }
							domain={ domain }
							saveDisabled={ saveDisabled }
							onSave={ handleSave }
						>
							{ host ? (
								<p className={ styles.hint }>
									{ HOST_PREVIEW( host ) }
								</p>
							) : null }
						</HostForm>
					) : null }

					{ editing ? (
						<HostForm
							labelDraft={ labelDraft }
							setLabelDraft={ setLabelDraft }
							labelInvalid={ labelInvalid }
							domain={ domain }
							saveDisabled={ saveDisabled }
							onSave={ handleSave }
							onCancel={ handleCancelEdit }
							cancelDisabled={ busy }
						>
							<Note tone="caution" fill>
								{ CHANGE_WARNING[
									zoneManaged ? 'zone' : 'cname'
								]( currentHost ) }
							</Note>
						</HostForm>
					) : null }

					{ registered && record && ! editing ? (
						<>
							{ zoneManaged ? (
								<p className={ styles.hint }>{ ZONE_HINT }</p>
							) : (
								<div className={ styles.record }>
									<div className={ styles.recordHead }>
										<h3 className={ styles.recordTitle }>
											{ __( 'DNS record' ) }
										</h3>
										<Button
											variant="secondary"
											className={ styles.check }
											onClick={ handleVerify }
											disabled={ busy }
										>
											{
												CHECK_BUTTON[
													verifying ? 'busy' : 'idle'
												]
											}
										</Button>
									</div>
									<div className={ styles.recordFields }>
										<RecordField
											label={ __( 'Type' ) }
											value={ record.type }
										/>
										<RecordField
											label={ __( 'Name' ) }
											value={ record.name }
											copyLabel={ __(
												'Copy record name'
											) }
										/>
										<RecordField
											label={ __( 'Target' ) }
											value={ record.target }
											copyLabel={ __(
												'Copy record target'
											) }
										/>
									</div>
								</div>
							) }

							{ ! zoneManaged && STATUS_HINT[ status ] ? (
								<p className={ styles.hint }>
									{ STATUS_HINT[ status ] }
								</p>
							) : null }

							{ ERROR_TEXT[ errorCode ] ? (
								<p className={ styles.error } role="status">
									{ ERROR_TEXT[ errorCode ] }
									{ errorDetail ? (
										<span className={ styles.detail }>
											{ ERROR_DETAIL( errorDetail ) }
										</span>
									) : null }
								</p>
							) : null }

							{ expiresAt ? (
								<p className={ styles.expiry }>
									<LockLucideIcon
										size={ ICON_SIZE }
										strokeWidth={ LOCK_STROKE }
										aria-hidden="true"
									/>
									{ EXPIRES( expiresAt ) }
								</p>
							) : null }
						</>
					) : null }
				</div>
			) : null }

			<ConfirmModal
				open={ confirmOpen }
				title={ __( 'Turn off the custom domain?' ) }
				confirmLabel={ __( 'Turn off' ) }
				confirmVariant="danger"
				busy={ removing }
				onConfirm={ handleConfirmRemove }
				onCancel={ handleCancelRemove }
			>
				{ CONFIRM_BODY( record?.name ?? '' ) }
			</ConfirmModal>
		</>
	);
};
