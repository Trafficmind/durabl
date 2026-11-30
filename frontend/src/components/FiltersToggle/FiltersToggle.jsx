import {
	useEffect,
	useLayoutEffect,
	useRef,
	useState,
} from '@wordpress/element';
import classNames from 'classnames';
import { __ } from 'lib/i18n';
import { ListFilterIcon } from 'assets/icons';
import { useMenuKeyboard } from '../../hooks/useMenuKeyboard';
import { panelShift } from './panelShift';
import styles from './styles.module.css';

/**
 * Shared "Filters" toggle: an icon+label pill that turns blue while open and
 * drops a positioned panel underneath, dismissed by a full-screen
 * click-outside backdrop. Was hand-rolled six times (PageHeader, the
 * dashboard Crawl Control widget, the Crawlers/Robots.txt/Bot Detection Logs
 * tabs, Tools' Live Traffic) before being promoted here — each copy had
 * drifted slightly (a missing hover, a stray `aria-expanded`, a different
 * panel width) rather than staying in sync by hand.
 *
 * Owns its open/close state internally — no caller needed it for anything
 * beyond toggling this one panel, so there's nothing to lift up. Escape closes
 * the panel like a click outside it; from the button or the panel it also puts
 * the focus back on the button and goes no further, so a Drawer or Dialog
 * around the panel stays open, and a Select open inside the panel closes first
 * (its own handler runs before this one and stops the key). Panel
 * content is a render-prop so a caller's Apply button can close the panel
 * itself (mirrors the field/value shape every existing filter panel —
 * `HeaderFilters`, the bespoke ones — already expects: an `onClose` callback).
 *
 * @param {Object}                  props
 * @param {Node|Function}           props.children         Panel content; a function
 *                                                         receives `close` so an Apply
 *                                                         button can dismiss the panel.
 * @param {'left'|'right'|'center'} [props.align]          Panel anchor side (default
 *                                                         'right'), or centred under the
 *                                                         button (Quick settings).
 *                                                         At any width the panel moves
 *                                                         sideways as far as it must to
 *                                                         stay on screen (`panelShift()`).
 * @param {number}                  [props.panelWidth]     Panel's max width in px, clamped
 *                                                         to the viewport
 *                                                         (`min(panelWidth, 90vw)`);
 *                                                         default 470 (Bot Detection
 *                                                         Logs' 4-field grid needs 560).
 * @param {string}                  [props.panelPadding]   Panel padding (default '12px').
 * @param {string}                  [props.panelClassName] Extra class on the panel (restyle
 *                                                         its chrome through
 *                                                         `.yours .panel`).
 * @param {boolean}                 [props.disabled]       Disables the trigger button.
 * @param {string}                  [props.label]          Button label (default "Filters").
 * @param {Node}                    [props.icon]           Button icon (default the 16px
 *                                                         list-filter glyph, Figma's
 *                                                         Filters field).
 * @param {Node}                    [props.badge]          Node after the label (e.g. a count).
 * @param {'md'|'lg'}               [props.size]           Button size: `md` 36px with a 15px
 *                                                         label (default), `lg` 44px with a
 *                                                         16px one, beside the page header's
 *                                                         `size="lg"` period select.
 * @param {string}                  [props.className]      Extra class on the wrapper (size the
 *                                                         button through `.yours > button`).
 * @param {boolean}                 [props.menu]           Works the panel's controls as a
 *                                                         menu, as `Select` works its list
 *                                                         (`hooks/useMenuKeyboard`: Enter,
 *                                                         Space or ↓ open it on the first
 *                                                         control, the arrows walk them, Tab
 *                                                         closes it) — Quick settings' rows
 *                                                         of switches. Never for a panel of
 *                                                         filter fields, whose selects and
 *                                                         inputs take the arrows themselves.
 * @param {Function}                [props.onOpen]         Called right as the panel
 *                                                         transitions closed → open —
 *                                                         e.g. to seed a draft field
 *                                                         set from the last-applied
 *                                                         filters (Bot Detection Logs).
 */
export const FiltersToggle = ( {
	children,
	align = 'right',
	panelWidth = 470,
	panelPadding = '12px',
	panelClassName,
	disabled = false,
	label,
	icon,
	badge,
	size = 'md',
	className,
	menu = false,
	onOpen,
} ) => {
	const [ open, setOpen ] = useState( false );
	const [ shift, setShift ] = useState( 0 );
	const wrapRef = useRef( null );
	const panelRef = useRef( null );
	const buttonRef = useRef( null );
	const close = () => setOpen( false );

	// Escape with the focus outside the panel (a click on its text leaves it on
	// the page) closes it too; with the focus inside, `closeOnEscape` below has
	// already handled and stopped the key.
	useEffect( () => {
		if ( ! open ) {
			return undefined;
		}
		const handleKey = ( e ) => {
			if ( 'Escape' === e.key && ! e.defaultPrevented ) {
				setOpen( false );
			}
		};
		document.addEventListener( 'keydown', handleKey );
		return () => document.removeEventListener( 'keydown', handleKey );
	}, [ open ] );

	const closeOnEscape = ( e ) => {
		if ( ! open || 'Escape' !== e.key ) {
			return;
		}
		e.stopPropagation();
		setOpen( false );
		buttonRef.current?.focus();
	};

	// Measured before paint, so the panel never shows off screen first.
	useLayoutEffect( () => {
		if ( ! open ) {
			return undefined;
		}
		const measure = () => {
			if ( ! wrapRef.current || ! panelRef.current ) {
				return;
			}
			const anchor = wrapRef.current.getBoundingClientRect();
			setShift(
				panelShift( {
					anchorLeft: anchor.left,
					anchorRight: anchor.right,
					width: panelRef.current.offsetWidth,
					viewportWidth: document.documentElement.clientWidth,
					align,
				} )
			);
		};
		measure();
		window.addEventListener( 'resize', measure );
		return () => window.removeEventListener( 'resize', measure );
	}, [ open, align ] );
	// `onOpen` is a caller's own state setter (e.g. Bot Detection Logs' seed
	// draft) — called here, not inside the updater above, so it runs as an
	// event handler and not during this component's render phase (an updater
	// function must stay pure; React logs "Cannot update a component while
	// rendering a different component" otherwise, and would double-fire it
	// under StrictMode).
	const toggle = () => {
		if ( ! open && typeof onOpen === 'function' ) {
			onOpen();
		}
		setOpen( ( prev ) => ! prev );
	};

	// A `menu` panel takes the keyboard as `Dropdown`'s menus do. Tab closes
	// it with the focus back on the button first, so the browser moves on
	// from there once the panel is gone; Escape stays `closeOnEscape`.
	const keys = useMenuKeyboard( {
		open,
		openPopup: toggle,
		close: () => {
			const active = wrapRef.current?.getRootNode()?.activeElement;
			const inPanel = Boolean(
				active && panelRef.current?.contains( active )
			);
			setOpen( false );
			if ( inPanel ) {
				buttonRef.current?.focus();
			}
		},
		popupRef: panelRef,
		off: ! menu || disabled,
	} );

	return (
		<div
			ref={ wrapRef }
			className={ classNames( styles.wrap, className ) }
			onKeyDown={ ( e ) => {
				closeOnEscape( e );
				keys.onKeyDown( e );
			} }
		>
			<button
				ref={ buttonRef }
				type="button"
				className={ classNames(
					styles.button,
					'lg' === size && styles.buttonLg,
					open && styles.buttonActive
				) }
				onClick={ ( e ) => {
					keys.onTriggerClick( e );
					toggle();
				} }
				aria-expanded={ open }
				disabled={ disabled }
			>
				{ icon ?? <ListFilterIcon /> }
				<span className={ styles.label }>
					{ label ?? __( 'Filters' ) }
				</span>
				{ badge }
			</button>

			{ open && (
				<>
					<div
						className={ styles.overlay }
						role="presentation"
						onClick={ close }
					/>
					<div
						ref={ panelRef }
						className={ classNames(
							styles.panel,
							{
								left: styles.panelLeft,
								center: styles.panelCenter,
							}[ align ] ?? styles.panelRight,
							panelClassName
						) }
						style={ {
							width: `min(${ panelWidth }px, 90vw)`,
							padding: panelPadding,
							'--panel-shift': `${ shift }px`,
						} }
					>
						{ typeof children === 'function'
							? children( close )
							: children }
					</div>
				</>
			) }
		</div>
	);
};
