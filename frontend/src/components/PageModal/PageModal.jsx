import classNames from 'classnames';
import { __ } from 'lib/i18n';
import { Dialog } from 'components/Dialog';
import { Button } from 'components/Button';
import { IconButton } from 'components/IconButton';
import { XIcon } from 'assets/icons';
import s from './styles.module.css';

// Footer layouts, keyed by the `footerAlign` prop. `stretch` additionally lets
// the two buttons share the row evenly (see `.actionGrow`).
const FOOTER_ALIGN = {
	start: s.footerStart,
	end: s.footerEnd,
	center: s.footerCenter,
	stretch: s.footerStretch,
	'space-between': s.footerSpaceBetween,
};

/**
 * The shell every "fill this in and save" modal shares — a `Dialog` with a
 * title/subtitle header, the caller's fields as the body, and a right-aligned
 * Cancel/submit pair. Callers own the fields and nothing else; the chrome,
 * spacing and button variants live here so two form modals can't drift apart.
 *
 * This is the sibling of `ConfirmModal`, not a replacement for it: a confirm
 * asks a question and splits its two actions evenly across the footer, while a
 * form modal collects input and keeps the pair right-aligned with a secondary
 * Cancel. Use `ConfirmModal` when there is nothing to fill in.
 *
 * The header, body and footer are direct `Dialog` children, so the dialog's own
 * 24px column gap (16px under 1200px) separates them — do not wrap them.
 *
 * @param {Object}        props
 * @param {boolean}       props.open
 * @param {Function}      props.onClose             backdrop, Escape and Cancel
 * @param {string}        props.title
 * @param {string}        [props.subtitle]
 * @param {Node}          props.children            the form fields
 * @param {string}        props.submitLabel
 * @param {Function}      props.onSubmit
 * @param {boolean}       [props.submitDisabled]
 * @param {string}        [props.submitVariant]     confirm Button variant (default `primary`)
 * @param {Node}          [props.submitIcon]        leading icon on the submit button
 * @param {string}        [props.submitClassName]   extra class on the submit button
 *                                                  (e.g. a min-width from the caller's
 *                                                  own module)
 * @param {string}        [props.cancelLabel]
 * @param {boolean}       [props.busy]              disables both actions while pending
 * @param {Node}          [props.footer]            replaces the Cancel/submit pair
 *                                                  entirely — for a modal whose
 *                                                  actions change shape between
 *                                                  states. The row (and so
 *                                                  `footerAlign`) still applies;
 *                                                  every `submit*` prop is ignored.
 * @param {string}        [props.footerAlign]       where the action pair sits:
 *                                                  `end` (default), `start`,
 *                                                  `center`, `space-between`, or
 *                                                  `stretch` — the pair fills the
 *                                                  footer row, sharing it evenly
 * @param {string}        [props.footerClassName]   extra class on the footer row,
 *                                                  for a caller's own responsive
 *                                                  tweak (double the selector to
 *                                                  outrank the shell's own rule)
 * @param {boolean}       [props.asForm]            wrap the fields and footer in a
 *                                                  `<form>` so Enter inside a field
 *                                                  submits; `onSubmit` then receives
 *                                                  the (already default-prevented)
 *                                                  submit event
 * @param {number|string} [props.width]             passed through to `Dialog`
 * @param {number|string} [props.maxWidth]          passed through to `Dialog`
 * @param {string}        [props.size]              'md' (default) | 'lg' — 24px title,
 *                                                  44px buttons, and 16px (not the
 *                                                  dialog's 24px) between the header
 *                                                  and the fields (Login Security)
 * @param {string}        [props.buttonSize]        the Cancel/submit size when it
 *                                                  differs from `size` (e.g. 'lg'
 *                                                  44px buttons under a 'md' header)
 * @param {boolean}       [props.closeButton]       a close ✕ beside the title, as
 *                                                  ConfirmModal's default look has
 * @param {boolean}       [props.divided]           a rule across the whole dialog
 *                                                  above the footer, as
 *                                                  ConfirmModal's default look has
 * @param {boolean}       [props.spaced]            ConfirmModal's default header with
 *                                                  its `spaced` (Figma 11314:260212 —
 *                                                  Login Security's Add and Rename
 *                                                  passkey): an 18/500 title on a 20px
 *                                                  line, the ✕ centred on it, and the
 *                                                  subtitle 24px below across the
 *                                                  whole width, in the primary text
 *                                                  colour on 20px lines. The default
 *                                                  `size` only
 * @param {string}        [props.label]             aria-label (defaults to `title`)
 * @param {string}        [props.className]         applied to the dialog card
 * @param {string}        [props.backdropClassName] applied to the backdrop
 */
export const PageModal = ( {
	open,
	onClose,
	title,
	subtitle,
	children,
	submitLabel,
	onSubmit,
	submitDisabled = false,
	submitVariant = 'primary',
	submitIcon,
	submitClassName,
	cancelLabel = __( 'Cancel' ),
	busy = false,
	footer,
	footerAlign = 'end',
	footerClassName,
	asForm = false,
	width,
	maxWidth,
	size = 'md',
	buttonSize = size,
	closeButton = false,
	divided = false,
	spaced = false,
	label,
	className,
	backdropClassName,
} ) => {
	const lg = 'lg' === size;
	const roomy = spaced && ! lg;

	// `stretch` is the only value that changes the buttons themselves rather
	// than where the row puts them.
	const actionClassName =
		'stretch' === footerAlign ? s.actionGrow : undefined;

	const footerRow = (
		<div
			className={ classNames(
				s.footer,
				FOOTER_ALIGN[ footerAlign ] ?? FOOTER_ALIGN.end,
				footerClassName
			) }
		>
			{ footer ?? (
				<>
					<Button
						variant="secondary"
						size={ buttonSize }
						className={ actionClassName }
						onClick={ onClose }
						disabled={ busy }
					>
						{ cancelLabel }
					</Button>
					<Button
						variant={ submitVariant }
						size={ buttonSize }
						className={ classNames(
							actionClassName,
							submitClassName
						) }
						icon={ submitIcon }
						type={ asForm ? 'submit' : 'button' }
						onClick={ asForm ? undefined : onSubmit }
						disabled={ busy || submitDisabled }
					>
						{ submitLabel }
					</Button>
				</>
			) }
		</div>
	);

	// A heading, like ConfirmModal's — the card's own title, not just styled text.
	const titleText = (
		<h2
			className={ classNames(
				s.title,
				lg && s.titleLg,
				roomy && s.titleSpaced
			) }
		>
			{ title }
		</h2>
	);

	const subtitleText = subtitle && (
		<span
			className={ classNames(
				s.subtitle,
				lg && s.subtitleLg,
				roomy && s.subtitleSpaced
			) }
		>
			{ subtitle }
		</span>
	);

	const closeControl = closeButton && (
		<IconButton
			label={ __( 'Close' ) }
			onClick={ onClose }
			disabled={ busy }
		>
			<XIcon size={ 20 } />
		</IconButton>
	);

	const heading = (
		<div className={ classNames( s.header, lg && s.headerLg ) }>
			{ titleText }
			{ subtitleText }
		</div>
	);

	let header = heading;

	if ( roomy ) {
		// `spaced`: the ✕ shares the title's row only, so the subtitle below
		// runs the whole width.
		header = (
			<div className={ classNames( s.header, s.headerSpaced ) }>
				<div className={ s.titleRow }>
					{ titleText }
					{ closeControl }
				</div>
				{ subtitleText }
			</div>
		);
	} else if ( closeButton ) {
		header = (
			<div className={ s.headRow }>
				{ heading }
				{ closeControl }
			</div>
		);
	}

	// Its own dialog child, so the dialog's gap sits on both sides of it.
	const rule = divided ? <div className={ s.divider } /> : null;

	// `lg` puts the header and the fields in one block with its own 16px gap,
	// so the dialog's 24px gap only separates that block from the footer.
	// Inside the `<form>` when `asForm` — harmless, the form is `display:
	// contents`. `md` keeps the header as its own dialog child.
	const body = lg ? (
		<div className={ s.bodyLg }>
			{ header }
			{ children }
		</div>
	) : (
		children
	);

	return (
		<Dialog
			open={ open }
			onClose={ onClose }
			width={ width }
			maxWidth={ maxWidth }
			label={ label ?? title }
			className={ className }
			backdropClassName={ backdropClassName }
		>
			{ ! lg && header }

			{ asForm ? (
				<form
					className={ s.form }
					noValidate
					onSubmit={ ( e ) => {
						e.preventDefault();
						onSubmit( e );
					} }
				>
					{ body }
					{ rule }
					{ footerRow }
				</form>
			) : (
				<>
					{ body }
					{ rule }
					{ footerRow }
				</>
			) }
		</Dialog>
	);
};
