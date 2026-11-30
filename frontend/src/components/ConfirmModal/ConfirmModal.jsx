import classNames from 'classnames';
import { __ } from 'lib/i18n';
import { Dialog } from 'components/Dialog';
import { Button } from 'components/Button';
import { IconButton } from 'components/IconButton';
import { Trash2Icon, XIcon } from 'assets/icons';
import styles from './styles.module.css';

// The content and the buttons, in a form when the question has a field: the
// form is `display: contents`, so they stay the dialog's own flex items.
const FormShell = ( { asForm, onSubmit, children } ) =>
	asForm ? (
		<form
			className={ styles.form }
			noValidate
			onSubmit={ ( event ) => {
				event.preventDefault();
				onSubmit( event );
			} }
		>
			{ children }
		</form>
	) : (
		<>{ children }</>
	);

/**
 * The single confirmation modal for the whole plugin — a `Dialog` shell with a
 * title + message block and Cancel/Confirm actions from the shared `Button`.
 *
 * The default look (Tools design, Delete all log entries): an 18/500 title with
 * a close ✕, the message in the primary text colour, a rule across the dialog
 * and two 44px buttons at the right.
 *
 * Two shapes, one component:
 * - **Neutral** (default): plain title/body, `primary` confirm. For reversible
 *   or non-destructive confirms ("Restore defaults", "Discard changes", "Add
 *   domain without verification").
 * - **Destructive** (`destructive`): red `danger` confirm with a trash icon and
 *   an appended "This action cannot be undone" line. For deletes.
 *
 * The destructive extras are opt-in precisely because this component is shared
 * with the neutral confirms above — that warning is false on "Restore
 * defaults" or "Disconnect domain" (both reversible), so those pass
 * `confirmVariant="danger"` for the red button without claiming permanence.
 * Callers' own message copy must not repeat the line; this component owns it.
 *
 * @param {Object}        props
 * @param {boolean}       props.open
 * @param {string}        props.title
 * @param {Node}          props.children              message body
 * @param {string}        [props.confirmLabel]
 * @param {string}        [props.cancelLabel]
 * @param {boolean}       [props.destructive]         red confirm + trash icon + the
 *                                                    "cannot be undone" line
 * @param {string}        [props.confirmVariant]      overrides the confirm Button
 *                                                    variant (defaults to `danger` when
 *                                                    `destructive`, else `primary`)
 * @param {Node}          [props.confirmIcon]         leading icon on confirm; defaults to
 *                                                    a trash icon when `destructive`.
 *                                                    Pass `null` to opt out.
 * @param {Node}          [props.confirmTrailingIcon] trailing icon on confirm (e.g. the
 *                                                    arrow on a "continue"-style action)
 * @param {boolean}       [props.confirmDisabled]
 * @param {number|string} [props.width]               dialog width (default `100%` of the
 *                                                    space the backdrop leaves)
 * @param {number|string} [props.maxWidth]            ceiling for that width (default 360)
 * @param {Function}      props.onConfirm
 * @param {Function}      props.onCancel
 * @param {boolean}       [props.busy]                disables the actions while pending
 * @param {string}        [props.actionsAlign]        'end' (the default at `md`) — both hug
 *                                                    their labels at the right — or 'stretch'
 *                                                    (the default at `lg`): the pair splits
 *                                                    the row
 * @param {string}        [props.size]                'md' (default) | 'lg' — 24px title
 *                                                    with no ✕, 16/20 body, a divider the
 *                                                    width of the content, and the two
 *                                                    buttons splitting the row evenly
 *                                                    (Login Security)
 * @param {boolean}       [props.spaced]              24px rather than 4px between the
 *                                                    title and the message (Figma
 *                                                    11418:312815 — Login Security's
 *                                                    reCAPTCHA reset)
 * @param {boolean}       [props.asForm]              a question with a field (Scan's
 *                                                    Rename user): the content and the
 *                                                    buttons in a `<form>`, so Enter in
 *                                                    the field confirms; `onConfirm`
 *                                                    then receives the (already
 *                                                    default-prevented) submit event
 */
export const ConfirmModal = ( {
	open,
	title,
	children,
	confirmLabel = __( 'Confirm' ),
	cancelLabel = __( 'Cancel' ),
	destructive = false,
	confirmVariant,
	confirmIcon,
	confirmTrailingIcon,
	confirmDisabled = false,
	width = '100%',
	maxWidth = 366,
	onConfirm,
	onCancel,
	busy = false,
	size = 'md',
	actionsAlign,
	spaced = false,
	asForm = false,
} ) => {
	const lg = 'lg' === size;
	const stretch =
		'stretch' === ( actionsAlign ?? ( lg ? 'stretch' : 'end' ) );

	// `undefined` means "not specified" (so a destructive modal gets the trash
	// icon by default); an explicit `null` opts out without taking it.
	const icon =
		confirmIcon === undefined && destructive ? <Trash2Icon /> : confirmIcon;

	return (
		<Dialog
			open={ open }
			onClose={ onCancel }
			width={ width }
			maxWidth={ maxWidth }
			label={ title }
		>
			<FormShell asForm={ asForm } onSubmit={ onConfirm }>
				<div
					className={ classNames(
						styles.content,
						lg && styles.contentLg,
						spaced && styles.contentSpaced
					) }
				>
					{ lg ? (
						<h2
							className={ classNames(
								styles.title,
								styles.titleLg
							) }
						>
							{ title }
						</h2>
					) : (
						<div className={ styles.head }>
							<h2 className={ styles.title }>{ title }</h2>
							<IconButton
								label={ __( 'Close' ) }
								onClick={ onCancel }
								disabled={ busy }
							>
								<XIcon size={ 20 } />
							</IconButton>
						</div>
					) }
					{ /* A div, not a p: several callers pass block-level content
					     (notices, a code path, a download button), which is
					     invalid inside a p — the browser would force-close the
					     paragraph and break the layout. */ }
					<div
						className={ classNames(
							styles.body,
							lg && styles.bodyLg
						) }
					>
						{ children }
						{ /* A span, not a bare string + <br>: as a flex item it
						     blockifies onto its own line by itself. */ }
						{ destructive && (
							<span>
								{ __( 'This action cannot be undone' ) }
							</span>
						) }
					</div>
				</div>
				<div
					className={ classNames(
						styles.divider,
						! lg && styles.dividerFull
					) }
				/>
				<div
					className={ classNames(
						styles.footer,
						lg && stretch && styles.footerLg,
						! stretch && styles.footerEnd
					) }
				>
					<Button
						variant="tertiary"
						size="lg"
						className={ stretch ? styles.action : undefined }
						onClick={ onCancel }
						disabled={ busy }
					>
						{ cancelLabel }
					</Button>
					<Button
						variant={
							confirmVariant ??
							( destructive ? 'danger' : 'primary' )
						}
						size="lg"
						className={ stretch ? styles.action : undefined }
						icon={ icon }
						trailingIcon={ confirmTrailingIcon }
						type={ asForm ? 'submit' : 'button' }
						onClick={ asForm ? undefined : onConfirm }
						disabled={ busy || confirmDisabled }
					>
						{ confirmLabel }
					</Button>
				</div>
			</FormShell>
		</Dialog>
	);
};
