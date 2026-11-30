import classNames from 'classnames';
import { __ } from 'lib/i18n';
import { Dialog } from 'components/Dialog';
import { IconButton } from 'components/IconButton';
import { XIcon } from 'assets/icons';
import styles from './styles.module.css';

/**
 * The shell every 2FA tab dialog shares: a header, the dialog's own content, a divider and
 * the footer row. Each gap belongs to one slot (title → subtitle 8px, header → content
 * 24px, the separator 24px on both sides and across the whole dialog — Figma
 * 11314:255560), so a dialog's own content only spaces its own blocks.
 *
 * @param {Object}   props
 * @param {Function} [props.onClose]         Esc and backdrop click; without it they do nothing
 * @param {string}   props.title
 * @param {string}   [props.description]
 * @param {boolean}  [props.centered]        centred header (the code, QR and enabled dialogs)
 * @param {Node}     [props.icon]            a tile over the centred title, 16px above it,
 *                                           the title then 6px above the subtitle ("2FA is
 *                                           enabled", Figma 11639:104709)
 * @param {string}   [props.descriptionTone] 'secondary' (the default when centred: the
 *                                           code and QR dialogs) | 'primary' (the default
 *                                           otherwise, and "2FA is enabled")
 * @param {number}   [props.maxWidth]        card width in px (default 400)
 * @param {Node}     [props.children]
 * @param {Node}     [props.footer]          none: no line and no footer row, the content
 *                                           closes the dialog
 * @param {string}   [props.separator]       'bottom' (default): the line sits above the
 *                                           buttons; 'top': it sits under the header and
 *                                           the buttons follow the content 24px later;
 *                                           'none': no line, the buttons 24px under the
 *                                           content ("2FA is enabled")
 * @param {string}   [props.footerAlign]     'stretch' (default): the buttons share the
 *                                           row; 'end': they hug their labels at the right
 * @param {string}   [props.size]            'lg' (default): the 24px title; 'md': the
 *                                           newer 2FA dialogs' (Figma 11525:324168) —
 *                                           an 18/500 title with a ✕ (given `onClose`)
 *                                           and 4px to the subtitle
 * @param {Function} [props.onCloseButton]   the header's ✕ alone, for a dialog Esc and
 *                                           the backdrop must not close (new backup
 *                                           codes, shown once); without it the `md`
 *                                           header's ✕ is `onClose`. A centred header
 *                                           has a ✕ only given this one, at the
 *                                           dialog's top right
 * @param {string}   [props.as]              `form` for a dialog with a submit
 * @param {Function} [props.onSubmit]
 */
export const TwoFactorDialog = ( {
	onClose,
	onCloseButton,
	title,
	description,
	centered = false,
	icon,
	descriptionTone = centered ? 'secondary' : 'primary',
	maxWidth = 400,
	children,
	footer,
	as = 'div',
	onSubmit,
	separator = 'bottom',
	footerAlign = 'stretch',
	size = 'lg',
} ) => {
	const Tag = as;
	const md = 'md' === size;
	const close = onCloseButton ?? ( md ? onClose : undefined );
	const closeButton = close && (
		<IconButton
			label={ __( 'Close' ) }
			onClick={ close }
			className={ md ? undefined : styles.cornerClose }
		>
			<XIcon size={ 20 } />
		</IconButton>
	);
	const separatorOnTop = footer && 'top' === separator;
	const separatorBelow = footer && 'bottom' === separator;

	const heading = (
		<div
			className={ classNames( styles.header, {
				[ styles.centered ]: centered,
				[ styles.withIcon ]: icon,
			} ) }
		>
			{ icon && <span className={ styles.headIcon }>{ icon }</span> }
			<h2 className={ styles.title }>{ title }</h2>
			{ description && (
				<p
					className={ classNames( styles.description, {
						[ styles.descriptionSecondary ]:
							'secondary' === descriptionTone,
					} ) }
				>
					{ description }
				</p>
			) }
		</div>
	);

	return (
		<Dialog
			open
			onClose={ () => onClose?.() }
			width="100%"
			maxWidth={ maxWidth }
			label={ title }
		>
			<Tag
				className={ classNames( styles.body, md && styles.md ) }
				onSubmit={ onSubmit }
			>
				{ md && closeButton ? (
					<div className={ styles.headRow }>
						{ heading }
						{ closeButton }
					</div>
				) : (
					<>
						{ heading }
						{ closeButton }
					</>
				) }
				{ separatorOnTop && (
					<div
						className={ classNames(
							styles.separator,
							styles.separatorTop
						) }
					/>
				) }
				<div className={ styles.content }>{ children }</div>
				{ separatorBelow && <div className={ styles.separator } /> }
				{ footer && (
					<div
						className={ classNames( styles.footer, {
							[ styles.footerAfterContent ]: ! separatorBelow,
							[ styles.footerEnd ]: 'end' === footerAlign,
						} ) }
					>
						{ footer }
					</div>
				) }
			</Tag>
		</Dialog>
	);
};
