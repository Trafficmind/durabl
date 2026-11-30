import {
	useCallback,
	useState,
	useRef,
	useEffect,
	useLayoutEffect,
} from '@wordpress/element';
import classNames from 'classnames';
import { FOCUSABLE, useMenuKeyboard } from '../../hooks/useMenuKeyboard';
import { opensUpward } from '../../lib/opensUpward';
import './dropdown.css';

// Only one Dropdown menu may be open at a time across the whole app — opening
// one closes whichever other instance was open. `id` is a per-instance
// identity (a ref, stable for the component's lifetime); `setOpen` is the
// state setter itself, which React guarantees is stable across renders, so
// this survives re-renders without going stale.
let activeDropdown = null;

/**
 * Where a fixed menu sits against its trigger's box on screen: under it, or,
 * opened upward, over it — its `bottom` at the trigger's top. `right` and
 * `bottom` are measured from the viewport's edges less the page scrollbars —
 * the box a fixed element's `right` and `bottom` resolve against — not
 * `innerWidth`, which counts the scrollbar and moved the menu that far left of
 * its trigger.
 *
 * @param {{top: number, bottom: number, left: number, right: number}} trigger          The trigger's box.
 * @param {string}                                                     align            'left' | 'right'.
 * @param {number}                                                     viewportWidth    The viewport's width less the page scrollbar.
 * @param {number}                                                     [viewportHeight] The viewport's height less the page scrollbar.
 * @param {boolean}                                                    [upward]         Whether the menu opens upward.
 * @return {{top?: number, bottom?: number, left?: number, right?: number}} The menu's place.
 */
export const fixedMenuPosition = (
	trigger,
	align,
	viewportWidth,
	viewportHeight = 0,
	upward = false
) => ( {
	...( upward
		? { bottom: viewportHeight - trigger.top }
		: { top: trigger.bottom } ),
	...( align === 'right'
		? { right: viewportWidth - trigger.right }
		: { left: trigger.left } ),
} );

// The custom properties a fixed menu reads its place from (dropdown.css).
const fixedMenuStyle = ( pos ) => ( {
	...( pos.bottom !== undefined
		? { '--tm-dropdown-bottom': `${ pos.bottom }px` }
		: { '--tm-dropdown-top': `${ pos.top }px` } ),
	...( pos.right !== undefined
		? { '--tm-dropdown-right': `${ pos.right }px` }
		: { '--tm-dropdown-left': `${ pos.left }px` } ),
} );

// Whether the browser places a fixed menu against its trigger by itself (CSS
// anchor positioning). It then keeps the menu on the trigger while the page or
// a container around it scrolls, in the same frame as the scroll. A scroll
// listener cannot do that: with threaded scrolling the page has already moved
// on screen when the script hears of it, so a menu moved from script trails its
// row by a frame and slides behind it. Where the browser cannot, the script
// still follows (below).
const anchorsMenus =
	typeof CSS !== 'undefined' &&
	typeof CSS.supports === 'function' &&
	CSS.supports( 'anchor-name', '--tm-dropdown' );

// Each instance names its trigger as an anchor of its own.
let anchorCount = 0;

export const Dropdown = ( {
	trigger,
	children,
	menuClassName = '',
	disabled = false,
	fixedMenu = false, // use when inside overflow:hidden (e.g. SimpleBar)
	align = 'left', // 'left' (default, opens rightward) | 'right' (opens leftward)
} ) => {
	const [ open, setOpen ] = useState( false );
	const [ flipped, setFlipped ] = useState( false );
	const [ fixedPos, setFixedPos ] = useState( { top: 0 } );
	const containerRef = useRef( null );
	const triggerRef = useRef( null );
	const menuRef = useRef( null );
	const idRef = useRef( {} );
	// Whether the open menu goes upward, for the measurements that follow a
	// scroll as well as for the render.
	const upwardRef = useRef( false );
	const anchorRef = useRef( null );
	if ( null === anchorRef.current ) {
		anchorCount += 1;
		anchorRef.current = `--tm-dropdown-${ anchorCount }`;
	}

	const updateOpen = ( next ) => {
		if ( next ) {
			if ( activeDropdown && activeDropdown.id !== idRef.current ) {
				activeDropdown.setOpen( false );
			}
			activeDropdown = { id: idRef.current, setOpen };
		} else if ( activeDropdown?.id === idRef.current ) {
			activeDropdown = null;
		}
		setOpen( next );
	};

	// Closing from inside the menu (an item, or Escape) puts the focus back on
	// the trigger: the menu unmounts, and the focus on one of its items would
	// fall to the page. A dialog or drawer an item opens then remembers the
	// trigger as what to return to, not an item that is gone. A close from
	// anywhere else leaves the focus where it is.
	const closeFromMenu = () => {
		const menu = menuRef.current;
		const active = menu?.getRootNode()?.activeElement;
		const inMenu = Boolean( active && menu.contains( active ) );
		updateOpen( false );
		if ( inMenu ) {
			triggerRef.current?.querySelector( FOCUSABLE )?.focus();
		}
	};
	// The Escape listener below is bound once per opening.
	const closeFromMenuRef = useRef( closeFromMenu );
	closeFromMenuRef.current = closeFromMenu;

	// The keyboard works the menu as `Select` works its list
	// (`hooks/useMenuKeyboard`); Escape is the listener's below.
	const keys = useMenuKeyboard( {
		open,
		openPopup: () => updateOpen( true ),
		close: closeFromMenu,
		popupRef: menuRef,
		off: disabled,
	} );

	// Drop the registry entry if this instance unmounts while still open
	// (e.g. its row is removed from the list).
	useEffect(
		() => () => {
			if ( activeDropdown?.id === idRef.current ) {
				activeDropdown = null;
			}
		},
		[]
	);

	// A fixed menu is placed against its trigger's box on screen.
	const measureFixed = useCallback(
		() =>
			containerRef.current
				? fixedMenuPosition(
						containerRef.current.getBoundingClientRect(),
						align,
						document.documentElement.clientWidth,
						document.documentElement.clientHeight,
						upwardRef.current
				  )
				: null,
		[ align ]
	);

	const placeFixed = useCallback( () => {
		const pos = measureFixed();
		if ( pos ) {
			setFixedPos( pos );
		}
	}, [ measureFixed ] );

	useLayoutEffect( () => {
		if ( ! open ) {
			upwardRef.current = false;
			setFlipped( false );
			return;
		}
		if ( fixedMenu ) {
			// A fixed menu turns upward by the same rule as one in the flow
			// (the row menus of a table near the bottom of the screen): the box
			// it would take under its trigger, whatever place it has now.
			const anchor = containerRef.current?.getBoundingClientRect();
			const height = menuRef.current?.offsetHeight ?? 0;
			upwardRef.current =
				Boolean( anchor ) &&
				opensUpward(
					{
						top: anchor.bottom,
						bottom: anchor.bottom + height,
						height,
					},
					anchor,
					window.innerHeight
				);
			setFlipped( upwardRef.current );
			placeFixed();
		} else if ( menuRef.current && containerRef.current ) {
			setFlipped(
				opensUpward(
					menuRef.current.getBoundingClientRect(),
					containerRef.current.getBoundingClientRect(),
					window.innerHeight
				)
			);
		}
	}, [ open, fixedMenu, placeFixed ] );

	// Without anchor positioning, the trigger moves when the page or any
	// container around it scrolls, and a fixed menu would stay where it opened:
	// follow it. The new place is written onto the menu in the scroll event
	// itself, not only through state, which React renders after the scrolled
	// frame is painted. Scroll does not bubble, so it is caught on the way
	// down — on the window, and on the shadow root, whose inner scrollers the
	// window never hears.
	useEffect( () => {
		if ( ! open || ! fixedMenu || anchorsMenus ) {
			return;
		}
		const follow = () => {
			const pos = measureFixed();
			if ( ! pos ) {
				return;
			}
			const menu = menuRef.current;
			if ( menu ) {
				Object.entries( fixedMenuStyle( pos ) ).forEach(
					( [ name, value ] ) => menu.style.setProperty( name, value )
				);
			}
			setFixedPos( pos );
		};
		const root = containerRef.current?.getRootNode();
		const targets = [
			window,
			...( root && root !== document ? [ root ] : [] ),
		];
		targets.forEach( ( target ) =>
			target.addEventListener( 'scroll', follow, true )
		);
		window.addEventListener( 'resize', follow );
		return () => {
			targets.forEach( ( target ) =>
				target.removeEventListener( 'scroll', follow, true )
			);
			window.removeEventListener( 'resize', follow );
		};
	}, [ open, fixedMenu, measureFixed ] );

	useEffect( () => {
		if ( ! open ) {
			return;
		}
		// Heard on the document, not on the shadow root the menu may live in: a
		// click on the admin around the app (its menu, the toolbar, the page
		// beside the app) never reaches that root, so the menu stayed open. The
		// event's composed path still names the menu's own elements across the
		// shadow boundary, where `target` is the host.
		const handleClick = ( e ) => {
			const container = containerRef.current;
			if ( container && ! e.composedPath().includes( container ) ) {
				updateOpen( false );
			}
		};
		// Escape closes, the way a menu is expected to, and closes nothing
		// else: heard on the way down and stopped there, as `Select` stops its
		// own. A drawer, dialog or filters panel holding the menu listens
		// further along the path (its shadow root, or the document after
		// this), so heard on the way up the key closed the menu and the
		// drawer around it at once.
		const handleKey = ( e ) => {
			if ( 'Escape' === e.key ) {
				e.preventDefault();
				e.stopPropagation();
				closeFromMenuRef.current();
			}
		};
		document.addEventListener( 'click', handleClick );
		document.addEventListener( 'keydown', handleKey, true );
		return () => {
			document.removeEventListener( 'click', handleClick );
			document.removeEventListener( 'keydown', handleKey, true );
		};
	}, [ open ] );

	return (
		// The keys of both the trigger and the menu, which sits inside.
		// eslint-disable-next-line jsx-a11y/no-static-element-interactions
		<div
			ref={ containerRef }
			className="tm-dropdown-container"
			onKeyDown={ keys.onKeyDown }
		>
			<div
				ref={ triggerRef }
				onClick={ ( e ) => {
					e.stopPropagation();
					if ( ! disabled ) {
						keys.onTriggerClick( e );
						updateOpen( ! open );
					}
				} }
				// The anchor a fixed menu is placed against (dropdown.css).
				style={
					fixedMenu ? { anchorName: anchorRef.current } : undefined
				}
			>
				{ /* A function trigger is told whether the menu is open, so it
				     can state it (`aria-expanded`). */ }
				{ 'function' === typeof trigger ? trigger( open ) : trigger }
			</div>

			{ open && (
				<div
					ref={ menuRef }
					className={ classNames(
						'tm-dropdown-menu',
						{
							'tm-dropdown-menu--flip': flipped,
							'tm-dropdown-menu--fixed': fixedMenu,
							'tm-dropdown-menu--end':
								fixedMenu && align === 'right',
						},
						menuClassName
					) }
					style={
						fixedMenu
							? {
									positionAnchor: anchorRef.current,
									...fixedMenuStyle( fixedPos ),
							  }
							: undefined
					}
				>
					{ typeof children === 'function'
						? children( closeFromMenu )
						: children }
				</div>
			) }
		</div>
	);
};
