import { __ } from 'lib/i18n';
import { IconButton } from 'components/IconButton';
import { XIcon } from 'assets/icons';
import { boardStroke } from '../../lib/iconStroke';
import { useToolPanel } from './hooks/useToolPanel';
import styles from './styles.module.css';

/**
 * A floating tool panel (Tools design: Whois Lookup, Password Generator,
 * Maintenance Mode). It does not block the page — no backdrop, the page
 * behind stays usable — and moves by dragging its header. The newest or last
 * clicked panel is drawn on top.
 *
 * @param {Object}   props
 * @param {string}   props.id         unique per panel: its element id, which the
 *                                    header button opening it names in
 *                                    `aria-controls` (`panelId()`), and its
 *                                    title's
 * @param {string}   props.title
 * @param {string}   [props.subtitle]
 * @param {number}   props.order      how many panels were open before this one
 * @param {number}   props.layer      stacking position among the open panels
 * @param {Function} props.onFocus    brings the panel to the front
 * @param {Function} props.onClose
 * @param {Node}     props.children   the panel's sections
 */
export const ToolPanel = ( {
	id,
	title,
	subtitle,
	order,
	layer,
	onFocus,
	onClose,
	children,
} ) => {
	const { ref, style, handleProps, handleKeyDown, close } = useToolPanel( {
		id,
		order,
		onClose,
	} );

	return (
		// eslint-disable-next-line jsx-a11y/no-noninteractive-element-interactions
		<section
			ref={ ref }
			id={ id }
			className={ styles.panel }
			style={ { ...style, zIndex: 9990 + layer } }
			role="dialog"
			aria-modal="false"
			aria-labelledby={ `${ id }-title` }
			// Focused when it opens (`useToolPanel`), not reachable by Tab.
			tabIndex={ -1 }
			onPointerDownCapture={ onFocus }
			onFocusCapture={ onFocus }
			onKeyDown={ handleKeyDown }
		>
			<div className={ styles.head } { ...handleProps }>
				<div className={ styles.headText }>
					<h2 id={ `${ id }-title` } className={ styles.title }>
						{ title }
					</h2>
					{ subtitle && (
						<p className={ styles.subtitle }>{ subtitle }</p>
					) }
				</div>
				<IconButton label={ __( 'Close' ) } onClick={ close }>
					<XIcon size={ 20 } strokeWidth={ boardStroke( 20 ) } />
				</IconButton>
			</div>
			<div className={ styles.body }>{ children }</div>
		</section>
	);
};
