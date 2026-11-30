import classNames from 'classnames';
import { __ } from 'lib/i18n';
import { ArrowLeftIcon, XIcon } from 'assets/icons';
import { IconButton } from 'components/IconButton';
import styles from '../performance.module.css';

/**
 * The run history drawer's head (Figma 12776:223519, 12712:149497): an 18/600
 * title over a secondary line, the close button at its end, and a rule edge
 * to edge of the `spacious` panel. With `onBack`, an arrow before the title
 * returns to the previous view, and the line under it starts under the title.
 *
 * The heading takes the focus as the view mounts (`useRunHistoryDrawer()`'s
 * `heading`), so it is announced and nothing fires (`autoFocus` is honoured
 * on form controls only). It keeps it when the view switches inside an open
 * drawer; on the drawer's opening, `Drawer` moves it on to its panel.
 *
 * @param {Object}   props
 * @param {string}   props.title      the view's title
 * @param {Node}     props.subtitle   the line under it
 * @param {Function} props.headingRef the heading's ref, focusing it on mount
 * @param {Function} props.onClose    closes the drawer
 * @param {Function} [props.onBack]   returns to the previous view
 */
export default function DrawerHead( {
	title,
	subtitle,
	headingRef,
	onClose,
	onBack,
} ) {
	return (
		<div className={ styles.drawerHead }>
			<div className={ styles.drawerHeadText }>
				<div className={ styles.drawerTitleRow }>
					{ onBack && (
						<IconButton
							label={ __( 'Back to run history' ) }
							onClick={ onBack }
							className={ styles.drawerBack }
						>
							{ /* The close glyph's stroke, so the two read alike. */ }
							<ArrowLeftIcon
								width={ 20 }
								height={ 20 }
								strokeWidth={ 4 / 3 }
							/>
						</IconButton>
					) }
					<h2
						className={ styles.drawerTitle }
						tabIndex={ -1 }
						ref={ headingRef }
					>
						{ title }
					</h2>
				</div>
				<div
					className={ classNames(
						styles.drawerSubtitle,
						onBack && styles.drawerSubtitleIndented
					) }
				>
					{ subtitle }
				</div>
			</div>
			<IconButton label={ __( 'Close' ) } onClick={ onClose }>
				<XIcon size={ 20 } />
			</IconButton>
		</div>
	);
}
