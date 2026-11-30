import {
	Fragment,
	useState,
	useRef,
	useEffect,
	useId,
	useLayoutEffect,
} from '@wordpress/element';
import classNames from 'classnames';
import { ChevronDownIcon } from 'assets/icons';
import { opensUpward } from '../../lib/opensUpward';
import { TruncatedLabel } from '../TruncatedLabel';
import { useDropdownScrollbar } from './useDropdownScrollbar';
import { useSelectOpenGroup } from './useSelectOpenGroup';
import styles from './Select.module.css';

/**
 * Shared select dropdown used across the plugin (dashboard filters, analytics
 * selects, …). The options menu matches the trigger width and uses a custom
 * always-visible scrollbar.
 *
 * @param {Object}         props
 * @param {Array}          props.options           `[{ value, label, description?, critical? }]` (label
 *                                                 is text or a node, rendered as is in the trigger and
 *                                                 the menu; a description puts a second, muted
 *                                                 line under the label in the menu, never in the
 *                                                 trigger; `critical` draws that label red)
 * @param {*}              props.value             selected value
 * @param {Function}       props.onChange          `(value) => void`
 * @param {string}         [props.align]           'left' (default) | 'right' (opens leftward)
 * @param {string}         [props.placeholder]
 * @param {string}         [props.className]       applied to the root (set width/flex here)
 * @param {string}         [props.size]            'md' (default, 36px/14px — inside a
 *                                                 page) | 'lg' (44px/16px — the page header),
 *                                                 its option rows 44px/16px too
 * @param {boolean}        [props.disabled]
 * @param {boolean|string} [props.error]           invalid: a critical border, and with a
 *                                                 message string, that message in a bubble
 *                                                 beside the trigger
 * @param {Node}           [props.icon]            optional leading icon rendered inside the trigger,
 *                                                 in the label's colour, 8px from it
 * @param {Node}           [props.trailingIcon]    icon at the trigger's right edge, in place of
 *                                                 the chevron (PageHeader's period select)
 * @param {boolean}        [props.fit]             size the trigger to its label instead of a
 *                                                 set width (header selects, Figma); the menu
 *                                                 then sizes to its longest option
 * @param {string}         [props.menuWidth]       menu width override (e.g. 'max-content') for
 *                                                 labels wider than the trigger; the menu never
 *                                                 shrinks below the trigger width. Default: trigger width.
 * @param {boolean}        [props.compact]         10px side padding instead of 12px and a 16px
 *                                                 chevron — the table pager's rows-per-page select
 * @param {boolean}        [props.hug]             with `fit`: no 146px minimum, the trigger hugs
 *                                                 its label with 8px to the chevron (Caching
 *                                                 Overview's card headers, Figma 10696:258414)
 * @param {string}         [props.chipLabel]       draws the trigger as a page header chip: this
 *                                                 name, then the selected label in bold
 * @param {string}         [props.ariaLabel]       what the select sets, for assistive tech, when no
 *                                                 visible element names it (e.g. "Rows per page");
 *                                                 announced before the selected label
 * @param {string}         [props.ariaDescribedBy] id of a message about the select said
 *                                                 outside it (a bubble its caller draws);
 *                                                 its own `error` message wins
 * @param {string}         [props.ariaLabelledBy]  id of the element naming this select (e.g. a
 *                                                 table row header). The trigger is then named by it
 *                                                 followed by the selected label, instead of by the
 *                                                 selected label alone.
 * @param {boolean}        [props.multiple]        several values at once: `value` and
 *                                                 `onChange`'s argument are arrays, an
 *                                                 item toggles and leaves the menu open,
 *                                                 and the trigger lists the chosen labels
 *                                                 (WAF → Rate Limit's Resource Type)
 *
 *                                                 The menu is a listbox (WAI-ARIA's select-only pattern, with the options as
 *                                                 buttons): ↓/↑ on the trigger open it on the chosen option, and in the list
 *                                                 move between the options without scrolling the page, Home/End go to its
 *                                                 ends, and Enter/Space pick one. Escape closes it and goes no further, so a
 *                                                 Drawer, Dialog or Filters panel around it stays open; Tab closes it and
 *                                                 moves on. Opening from the keyboard, and picking an option, keep the focus
 *                                                 on the trigger or the list — never on an option that has unmounted.
 */
export const Select = ( {
	options,
	value,
	onChange,
	align = 'left',
	placeholder = '',
	className = '',
	size = 'md',
	disabled = false,
	error = false,
	ariaDescribedBy,
	icon = null,
	trailingIcon = null,
	fit = false,
	menuWidth,
	compact = false,
	hug = false,
	chipLabel,
	valueLabel,
	ariaLabel,
	ariaLabelledBy,
	multiple = false,
} ) => {
	const [ open, setOpen ] = useState( false );
	const valueId = useId();
	const listId = useId();
	const nameId = useId();
	const errorId = useId();
	const errorText = 'string' === typeof error && error ? error : null;
	// What names the trigger, read before the selected label: a caller's own
	// element, or the hidden `ariaLabel` span below.
	const namedBy = ariaLabelledBy ?? ( ariaLabel ? nameId : null );
	// The pager's select and the header chips take Figma's 16px chevron with a
	// 1.3px stroke, as the pager's prev/next arrows do: 1.95 in the glyph's
	// 24-unit box.
	const chevron =
		compact || chipLabel
			? { size: 16, strokeWidth: 1.95 }
			: { size: 'lg' === size ? 20 : 18, strokeWidth: 4 / 3 };
	const containerRef = useRef( null );
	const triggerRef = useRef( null );
	// Set when the list is opened from the keyboard: its chosen option (or the
	// first) takes the focus once it has rendered.
	const focusListOnOpen = useRef( false );
	const { listRef, thumbRef, scrollable, onScroll } = useDropdownScrollbar( {
		isOpen: open,
		itemCount: options.length,
	} );
	const menuRef = useRef( null );
	const [ upward, setUpward ] = useState( false );

	// A list that would run past the bottom of the screen opens above the
	// trigger when it fits there, by `Dropdown`'s rule. Measured before the
	// first paint, from the box the list takes under the trigger.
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

	const values = multiple && Array.isArray( value ) ? value : [];
	const isChosen = ( option ) =>
		multiple ? values.includes( option.value ) : option.value === value;
	const chosen = options.filter( isChosen );
	const described = options.some( ( option ) => option.description );
	// A label may be a node, so `multiple` separates the chosen labels as
	// children rather than joining them into a string.
	const chosenLabel = multiple
		? chosen.map( ( option, index ) => (
				<Fragment key={ option.value }>
					{ index > 0 && ', ' }
					{ option.label }
				</Fragment>
		  ) )
		: chosen[ 0 ]?.label;
	const label = valueLabel ?? ( chosen.length ? chosenLabel : placeholder );
	const showsPlaceholder = undefined === valueLabel && ! chosen.length;
	const listItems = () => [
		...( listRef.current?.querySelectorAll( '[role="option"]' ) ?? [] ),
	];
	const focusInList = () =>
		listItems().includes(
			containerRef.current?.getRootNode()?.activeElement
		);
	const choose = ( option ) => {
		if ( ! multiple ) {
			// The option unmounts with the list: the focus goes back to the
			// trigger rather than falling to the page.
			const refocus = focusInList();
			onChange( option.value );
			setOpen( false );
			if ( refocus ) {
				triggerRef.current?.focus();
			}
			return;
		}
		onChange(
			isChosen( option )
				? values.filter( ( v ) => v !== option.value )
				: [ ...values, option.value ]
		);
	};

	// Close when clicking outside, and coordinate with the other dropdowns so
	// only one is open at a time.
	useSelectOpenGroup( open, setOpen );

	useEffect( () => {
		if ( ! open || ! focusListOnOpen.current ) {
			return;
		}
		focusListOnOpen.current = false;
		const items = listItems();
		(
			items.find(
				( item ) => 'true' === item.getAttribute( 'aria-selected' )
			) ?? items[ 0 ]
		)?.focus();
		// `listItems` reads the list's ref; only an opening moves the focus.
		// eslint-disable-next-line react-hooks/exhaustive-deps
	}, [ open ] );

	const handleKeyDown = ( e ) => {
		if ( disabled ) {
			return;
		}
		if ( 'ArrowDown' === e.key || 'ArrowUp' === e.key ) {
			// Arrows never scroll the page from the select.
			e.preventDefault();
			if ( ! open ) {
				focusListOnOpen.current = true;
				setOpen( true );
				return;
			}
			const items = listItems();
			const at = items.indexOf(
				containerRef.current?.getRootNode()?.activeElement
			);
			const step = 'ArrowDown' === e.key ? 1 : -1;
			const next =
				-1 === at
					? items[ 1 === step ? 0 : items.length - 1 ]
					: items[
							Math.min(
								Math.max( at + step, 0 ),
								items.length - 1
							)
					  ];
			next?.focus();
			return;
		}
		if ( ! open ) {
			return;
		}
		if ( 'Home' === e.key || 'End' === e.key ) {
			e.preventDefault();
			const items = listItems();
			items[ 'Home' === e.key ? 0 : items.length - 1 ]?.focus();
		} else if ( 'Escape' === e.key ) {
			// Handled here: a Drawer, Dialog or Filters panel around the
			// select must not close with it.
			e.preventDefault();
			e.stopPropagation();
			setOpen( false );
			triggerRef.current?.focus();
		} else if ( 'Tab' === e.key ) {
			setOpen( false );
		}
	};

	useEffect( () => {
		if ( ! open ) {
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
		document.addEventListener( 'click', handleClick );
		return () => document.removeEventListener( 'click', handleClick );
	}, [ open ] );

	return (
		<div
			ref={ containerRef }
			onKeyDown={ handleKeyDown }
			className={ classNames(
				styles.select,
				'lg' === size && styles.lg,
				fit && styles.fit,
				error && styles.error,
				compact && styles.compact,
				hug && styles.hug,
				chipLabel && styles.chip,
				className
			) }
		>
			<button
				ref={ triggerRef }
				type="button"
				className={ styles.trigger }
				disabled={ disabled }
				aria-haspopup="listbox"
				aria-expanded={ open }
				aria-controls={ open ? listId : undefined }
				aria-describedby={ errorText ? errorId : ariaDescribedBy }
				// A button takes no `aria-invalid`: the mark a refused form's
				// focus looks for (`lib/focusFirstInvalid`).
				data-invalid={ error ? 'true' : undefined }
				aria-labelledby={
					namedBy ? `${ namedBy } ${ valueId }` : undefined
				}
				onClick={ ( e ) => {
					e.stopPropagation();
					if ( ! disabled ) {
						// A click with no pointer behind it (Enter or Space on
						// the trigger) opens on the chosen option, as ↓ does.
						focusListOnOpen.current = ! open && 0 === e.detail;
						setOpen( ( v ) => ! v );
					}
				} }
			>
				{ ariaLabel && ! ariaLabelledBy && (
					// `hidden` keeps it off screen and out of the reading order;
					// `aria-labelledby` still reads it.
					<span id={ nameId } hidden>
						{ ariaLabel }
					</span>
				) }
				{ icon && (
					<span className={ styles.leadingIcon }>{ icon }</span>
				) }
				{ chipLabel && (
					<span className={ styles.chipLabel }>{ chipLabel }</span>
				) }
				<TruncatedLabel
					bare
					id={ valueId }
					className={ classNames(
						styles.label,
						showsPlaceholder && styles.placeholder
					) }
					text={ label }
				/>
				{ trailingIcon ? (
					<span className={ styles.trailingIcon }>
						{ trailingIcon }
					</span>
				) : (
					<ChevronDownIcon
						size={ chevron.size }
						strokeWidth={ chevron.strokeWidth }
						className={ styles.chevron }
					/>
				) }
			</button>

			{ errorText && (
				<span
					id={ errorId }
					className={ styles.errorBubble }
					role="alert"
				>
					{ errorText }
				</span>
			) }

			{ open && (
				<div
					ref={ menuRef }
					className={ classNames( styles.menu, {
						[ styles.menuRight ]: align === 'right',
						[ styles.menuUp ]: upward,
					} ) }
					style={
						menuWidth || fit
							? {
									width: menuWidth ?? 'max-content',
									minWidth: '100%',
							  }
							: undefined
					}
				>
					<div
						id={ listId }
						role="listbox"
						aria-multiselectable={ multiple || undefined }
						aria-labelledby={ namedBy ?? undefined }
						className={ classNames( styles.list, {
							[ styles.listScrollable ]: scrollable,
							[ styles.listDescribed ]: described,
						} ) }
						ref={ listRef }
						onScroll={ onScroll }
					>
						{ options.map( ( option ) => (
							<button
								key={ option.value }
								type="button"
								role="option"
								aria-selected={ isChosen( option ) }
								// Reached with the arrows; Tab leaves the list.
								tabIndex={ -1 }
								className={ classNames( styles.item, {
									[ styles.itemActive ]: isChosen( option ),
									[ styles.itemDescribed ]:
										option.description,
								} ) }
								onClick={ () => choose( option ) }
							>
								{ option.description ? (
									<>
										<TruncatedLabel
											bare
											className={ classNames(
												styles.itemLabel,
												option.critical &&
													styles.itemCritical
											) }
											text={ option.label }
										/>
										<TruncatedLabel
											bare
											className={ styles.itemDescription }
											text={ option.description }
										/>
									</>
								) : (
									<TruncatedLabel
										bare
										className={ styles.itemText }
										text={ option.label }
									/>
								) }
							</button>
						) ) }
					</div>
					{ scrollable && (
						<div className={ styles.scrollTrack }>
							<span
								className={ styles.scrollThumb }
								ref={ thumbRef }
							/>
						</div>
					) }
				</div>
			) }
		</div>
	);
};
