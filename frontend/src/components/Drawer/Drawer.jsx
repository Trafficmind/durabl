import { useLayoutEffect, useRef, useState } from '@wordpress/element';
import classNames from 'classnames';
import { __ } from 'lib/i18n';
import { XIcon } from 'assets/icons';
import { IconButton } from 'components/IconButton';
import { useBodyScrollLock } from 'hooks/useBodyScrollLock';
import { useEscapeToClose } from 'hooks/useEscapeToClose';
import { useModalFocus } from '../../hooks/useModalFocus';
import styles from './Drawer.module.css';

// The drawer takes ~half of the available plugin width so it scales with the
// screen instead of staying a fixed px width on large monitors.
const DEFAULT_WIDTH_RATIO = 0.5;

/**
 * Shared, shadow-DOM-safe side drawer for the redesigned screens — a right-
 * anchored, full-height panel. Like `Dialog`, it dims the plugin screen
 * behind it by 20% (Figma 11793:153189, the create and edit drawers);
 * `scrim={ false }` leaves the backdrop clear. It's pinned between the
 * wp-admin bar (top) and the left menu's right edge, so it never overlaps the
 * WordPress chrome, and its width is a ratio of the available plugin width.
 *
 * With `title` it draws the redesigned drawers' head itself: the title, an
 * optional `subtitle` under it, and a close button (✕, calling `onClose`)
 * above a full-width rule. Without one the caller draws its own head inside
 * `children`.
 *
 * @param {Object}   props
 * @param {boolean}  props.open          whether the drawer is visible
 * @param {Function} props.onClose       called on Esc or backdrop click
 * @param {Node}     props.children      drawer content
 * @param {number}   [props.widthRatio]  share of the available width (default 574/1440)
 * @param {number}   [props.minWidth]    floor for the computed width (px, default 420)
 * @param {number}   [props.maxWidth]    ceiling for the computed width (px, default 720)
 * @param {string}   [props.className]   applied to the drawer card
 * @param {string}   [props.label]       aria-label for the drawer (defaults to `title`)
 * @param {boolean}  [props.scrim]       dim the plugin screen behind the drawer (default true)
 * @param {Node}     [props.title]       heading of the drawer's own head
 * @param {Node}     [props.subtitle]    line under the title (only with `title`)
 * @param {boolean}  [props.compactHead] the smaller head some drawers draw: a
 *                                       16px/500 title over a secondary subtitle
 * @param {boolean}  [props.spacious]    the roomier panel some drawers draw: 24px
 *                                       padding instead of 16px (compacting with
 *                                       `--tmc-space-24` on phones), and the
 *                                       head's rule running edge to edge over it,
 *                                       with a 20px close icon (Figma: Caching →
 *                                       Rules' create/edit drawer)
 */
export const Drawer = ( {
	open,
	onClose,
	children,
	widthRatio = DEFAULT_WIDTH_RATIO,
	minWidth = 480,
	maxWidth = 960,
	className = '',
	label,
	scrim = true,
	title,
	subtitle,
	compactHead = false,
	spacious = false,
} ) => {
	const backdropRef = useRef( null );
	const drawerRef = useRef( null );
	const [ box, setBox ] = useState( { left: 0, top: 0, width: minWidth } );

	useEscapeToClose( { open, onClose, ref: drawerRef } );
	// The focus moves into the drawer, Tab stays inside it, and the focus goes
	// back to what opened it on closing — as in `Dialog`.
	useModalFocus( { open, containerRef: drawerRef } );
	// Only the drawer scrolls while it is open, never the page behind it.
	useBodyScrollLock( open );

	// Pin the panel inside the plugin screen: below the wp-admin bar (top) and
	// right of the left menu (left). Width tracks a ratio of the available
	// plugin width. Measured before paint and on resize (both bars are responsive).
	useLayoutEffect( () => {
		if ( ! open ) {
			return;
		}
		const measure = () => {
			const menu = document.getElementById( 'adminmenuwrap' );
			const host = backdropRef.current?.getRootNode()?.host;
			const left =
				menu?.getBoundingClientRect().right ??
				host?.getBoundingClientRect().left ??
				0;
			const bar = document.getElementById( 'wpadminbar' );
			const top = Math.max( 0, bar?.getBoundingClientRect().bottom ?? 0 );
			const available = Math.max( 0, window.innerWidth - left );
			const width = Math.round(
				Math.min(
					maxWidth,
					Math.max( minWidth, available * widthRatio )
				)
			);
			setBox( { left, top, width } );
		};
		measure();
		window.addEventListener( 'resize', measure );
		return () => window.removeEventListener( 'resize', measure );
	}, [ open, widthRatio, minWidth, maxWidth ] );

	if ( ! open ) {
		return null;
	}

	return (
		<div
			ref={ backdropRef }
			className={ classNames( styles.backdrop, scrim && styles.scrim ) }
			style={ { top: box.top, right: 0, bottom: 0, left: box.left } }
			onClick={ ( e ) => {
				if ( e.target === backdropRef.current ) {
					onClose();
				}
			} }
		>
			<div
				ref={ drawerRef }
				className={ classNames(
					styles.drawer,
					spacious && styles.spacious,
					className
				) }
				style={ { width: box.width, maxWidth: '100%' } }
				role="dialog"
				aria-modal="true"
				aria-label={
					label ?? ( 'string' === typeof title ? title : undefined )
				}
				tabIndex={ -1 }
			>
				{ title && (
					<div
						className={ classNames(
							styles.head,
							compactHead && styles.headCompact
						) }
					>
						{ subtitle ? (
							<div className={ styles.headText }>
								<h2 className={ styles.title }>{ title }</h2>
								<p className={ styles.subtitle }>
									{ subtitle }
								</p>
							</div>
						) : (
							<h2 className={ styles.title }>{ title }</h2>
						) }
						<IconButton label={ __( 'Close' ) } onClick={ onClose }>
							<XIcon size={ spacious ? 20 : 18 } />
						</IconButton>
					</div>
				) }
				{ children }
			</div>
		</div>
	);
};
