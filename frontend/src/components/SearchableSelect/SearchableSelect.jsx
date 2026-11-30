import {
	useState,
	useRef,
	useEffect,
	useMemo,
	useId,
	useLayoutEffect,
} from '@wordpress/element';
import classNames from 'classnames';
import { __ } from 'lib/i18n';
import { ChevronDownIcon, SearchIcon } from 'assets/icons';
import { useMenuKeyboard } from '../../hooks/useMenuKeyboard';
import { opensUpward } from '../../lib/opensUpward';
import { useDropdownScrollbar } from '../Select/useDropdownScrollbar';
import { useSelectOpenGroup } from '../Select/useSelectOpenGroup';
import { TruncatedLabel } from '../TruncatedLabel';
import { FieldBubble } from '../FieldBubble';
import selectStyles from '../Select/Select.module.css';
import styles from './styles.module.css';

/**
 * Searchable dropdown (Figma 130:8318) — a `Select`-shaped trigger that opens a
 * popover with a leading Search row and a filterable option list, each option
 * carrying an optional leading `icon` (e.g. a country `Flag`). Shares the plain
 * `Select`'s open-coordination (one menu open at a time) and custom scrollbar,
 * so the two look and behave identically. Shadow-DOM-safe (binds outside-click
 * on its own root node, renders inline). The keyboard works it as `Select`'s:
 * Enter, Space or ↓ open it on the search field and ↑ on the last option, the
 * arrows move between the field and the options, Escape and Tab close it
 * (`hooks/useMenuKeyboard`).
 *
 * @param {Object}         props
 * @param {Array}          props.options             `[{ value, label, icon? }]`
 * @param {*}              props.value               selected value
 * @param {Function}       props.onChange            `(value) => void`
 * @param {string}         [props.placeholder]       trigger text when nothing is selected
 * @param {string}         [props.searchPlaceholder]
 * @param {string}         [props.className]         applied to the root (set width/flex here)
 * @param {boolean}        [props.disabled]
 * @param {string}         [props.menuWidth]         menu width override (e.g. 'max-content')
 *                                                   for labels wider than the trigger; never
 *                                                   shrinks below the trigger width.
 * @param {string}         [props.size]              'md' (default, 36px/15px) | 'lg' (44px/16px,
 *                                                   option rows and search included — beside
 *                                                   44px fields: the WAF rule forms, the Plans
 *                                                   checkout's Country, Figma 12120:116894)
 * @param {string}         [props.ariaLabelledBy]    id of the element naming this select (a
 *                                                   field's label); the trigger is then named
 *                                                   by it followed by the selected label, as
 *                                                   `Select` does.
 * @param {boolean|string} [props.error]             invalid, as `Select`'s: a critical border,
 *                                                   and with a message string, that message
 *                                                   in a `FieldBubble` under the trigger,
 *                                                   which the trigger points at — hidden
 *                                                   while the list is open, which opens
 *                                                   in the same place
 */
export const SearchableSelect = ( {
	options,
	value,
	onChange,
	placeholder = '',
	size = 'md',
	searchPlaceholder = __( 'Search' ),
	className = '',
	disabled = false,
	menuWidth,
	ariaLabelledBy,
	error = false,
} ) => {
	const [ open, setOpen ] = useState( false );
	const valueId = useId();
	const errorId = useId();
	const errorText = 'string' === typeof error && error ? error : null;
	// The message floats under the trigger, where the list opens: it steps
	// aside while the list is open, so it never covers the options.
	const showError = Boolean( errorText ) && ! open;
	const [ query, setQuery ] = useState( '' );
	const containerRef = useRef( null );
	const triggerRef = useRef( null );
	const menuRef = useRef( null );
	const inputRef = useRef( null );
	const [ upward, setUpward ] = useState( false );

	// A popover that would run past the bottom of the screen opens above the
	// trigger when it fits there, by `Dropdown`'s rule. Measured before the
	// first paint, from the box it takes under the trigger; a search that
	// shortens the list then keeps its bottom against the trigger.
	useLayoutEffect( () => {
		if ( ! open ) {
			setUpward( false );
			return;
		}
		if ( menuRef.current && triggerRef.current ) {
			setUpward(
				opensUpward(
					menuRef.current.getBoundingClientRect(),
					triggerRef.current.getBoundingClientRect(),
					window.innerHeight
				)
			);
		}
	}, [ open ] );

	const selected = options.find( ( option ) => option.value === value );

	const filtered = useMemo( () => {
		const q = query.trim().toLowerCase();
		if ( ! q ) {
			return options;
		}
		return options.filter( ( o ) =>
			String( o.label ).toLowerCase().includes( q )
		);
	}, [ options, query ] );

	// Same custom scrollbar + open-coordination as the plain Select.
	const { listRef, thumbRef, scrollable, onScroll } = useDropdownScrollbar( {
		isOpen: open,
		itemCount: filtered.length,
	} );
	useSelectOpenGroup( open, setOpen );

	// Closing from inside the menu puts the focus back on the trigger: the
	// menu unmounts, and the focus on the field or an option would fall to the
	// page.
	const closeToTrigger = () => {
		const active = containerRef.current?.getRootNode()?.activeElement;
		const inMenu = Boolean( active && menuRef.current?.contains( active ) );
		setOpen( false );
		if ( inMenu ) {
			triggerRef.current?.focus();
		}
	};
	const keys = useMenuKeyboard( {
		open,
		openPopup: () => setOpen( true ),
		close: closeToTrigger,
		popupRef: menuRef,
		off: disabled,
	} );
	const handleKeyDown = ( e ) => {
		if ( open && 'Enter' === e.key && e.target === inputRef.current ) {
			// Enter in the search chooses its first match, as Enter on that
			// option would, and stays in the list when the search has none.
			// Never the surrounding form's: inside one (WAF → Advanced's
			// Create rule) the browser would send the form instead.
			e.preventDefault();
			const first = query.trim() ? filtered[ 0 ] : undefined;
			if ( first ) {
				onChange( first.value );
				closeToTrigger();
			}
			return;
		}
		if ( open && 'Escape' === e.key ) {
			// Handled here, as `Select` does: a Drawer, Dialog or Filters panel
			// around the select must not close with it.
			e.preventDefault();
			e.stopPropagation();
			closeToTrigger();
			return;
		}
		keys.onKeyDown( e );
	};

	useEffect( () => {
		if ( ! open ) {
			setQuery( '' );
			return;
		}
		// Heard on the document, not on the shadow root the list may live in,
		// which never hears a click on the admin around the app; the composed
		// path still names the list's own elements across the shadow boundary.
		const handleClick = ( e ) => {
			const container = containerRef.current;
			if ( container && ! e.composedPath().includes( container ) ) {
				setOpen( false );
			}
		};
		// Focus the search field on open (programmatic focus avoids the
		// autoFocus a11y pitfall while keeping type-to-search immediate),
		// unless a key has already put it on an option (↑ opens on the last).
		const active = containerRef.current?.getRootNode()?.activeElement;
		if ( ! menuRef.current?.contains( active ) ) {
			inputRef.current?.focus();
		}
		document.addEventListener( 'click', handleClick );
		return () => document.removeEventListener( 'click', handleClick );
	}, [ open ] );

	return (
		<div
			ref={ containerRef }
			className={ classNames(
				styles.select,
				'lg' === size && styles.lg,
				error && styles.error,
				className
			) }
			onKeyDown={ handleKeyDown }
		>
			<button
				ref={ triggerRef }
				type="button"
				className={ styles.trigger }
				disabled={ disabled }
				aria-haspopup="listbox"
				aria-expanded={ open }
				aria-describedby={ showError ? errorId : undefined }
				// A button takes no `aria-invalid`: the mark a refused form's
				// focus looks for (`lib/focusFirstInvalid`).
				data-invalid={ error ? 'true' : undefined }
				aria-labelledby={
					ariaLabelledBy
						? `${ ariaLabelledBy } ${ valueId }`
						: undefined
				}
				onClick={ ( e ) => {
					e.stopPropagation();
					if ( ! disabled ) {
						keys.onTriggerClick( e );
						setOpen( ( v ) => ! v );
					}
				} }
			>
				{ selected?.icon && (
					<span className={ styles.triggerIcon }>
						{ selected.icon }
					</span>
				) }
				<TruncatedLabel
					bare
					id={ valueId }
					className={ classNames( styles.label, {
						[ styles.placeholder ]: ! selected,
					} ) }
					text={ selected?.label ?? placeholder }
				/>
				<ChevronDownIcon size={ 20 } />
			</button>

			{ showError && (
				<FieldBubble id={ errorId } stack>
					{ errorText }
				</FieldBubble>
			) }

			{ open && (
				<div
					ref={ menuRef }
					className={ classNames(
						styles.menu,
						upward && styles.menuUp
					) }
					style={
						menuWidth
							? { width: menuWidth, minWidth: '100%' }
							: undefined
					}
				>
					<div className={ styles.searchRow }>
						<SearchIcon width={ 18 } height={ 18 } />
						<input
							ref={ inputRef }
							type="text"
							className={ styles.searchInput }
							placeholder={ searchPlaceholder }
							value={ query }
							onChange={ ( e ) => setQuery( e.target.value ) }
						/>
					</div>
					<div className={ styles.listWrap }>
						<div
							className={ classNames( selectStyles.list, {
								[ selectStyles.listScrollable ]: scrollable,
							} ) }
							ref={ listRef }
							onScroll={ onScroll }
						>
							{ filtered.length > 0 ? (
								filtered.map( ( option ) => (
									<button
										key={ option.value }
										type="button"
										className={ classNames( styles.item, {
											[ styles.itemActive ]:
												option.value === value,
										} ) }
										onClick={ () => {
											onChange( option.value );
											setOpen( false );
										} }
									>
										{ option.icon && (
											<span className={ styles.itemIcon }>
												{ option.icon }
											</span>
										) }
										<TruncatedLabel
											bare
											className={ styles.itemLabel }
											text={ option.label }
										/>
									</button>
								) )
							) : (
								<div className={ styles.empty }>
									{ __( 'No results' ) }
								</div>
							) }
						</div>
						{ scrollable && (
							<div className={ styles.scrollTrack }>
								<span
									className={ selectStyles.scrollThumb }
									ref={ thumbRef }
								/>
							</div>
						) }
					</div>
				</div>
			) }
		</div>
	);
};
