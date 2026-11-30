import { forwardRef, useEffect, useRef, useState } from '@wordpress/element';
import createCache from '@emotion/cache';
import { CacheProvider } from '@emotion/react';
import ReactSelect from 'react-select';
import CreatableSelect from 'react-select/creatable';
import { token } from 'lib/colors';

// Kept in sync with the platform's components/common/MultiSelect.jsx
// (same props/styling), except for its list, which is drawn as the shared
// `Select`'s: 4px inside an 8px-rounded card with the select shadow, 36px/15px
// rows 2px apart on `bg-hover`, six before it scrolls. Two shadow-DOM-only
// differences besides: no default
// `menuPortalTarget` (it would portal the menu outside the shadow root and
// its injected CSS), and an Emotion cache bound to the nearest root once
// known — react-select's own generated styles default to `document.head`,
// which a shadow root can't see.
// A caller's `styles` are plain objects per react-select part, laid over this
// component's own: `{ control: { minHeight: 36 } }` keeps every other default.
const withCallerStyles = ( callerStyles, defaults ) => {
	const merged = { ...defaults };
	Object.entries( callerStyles ?? {} ).forEach( ( [ part, extra ] ) => {
		const own = defaults[ part ];
		merged[ part ] = ( base, state ) => ( {
			...( own ? own( base, state ) : base ),
			...extra,
		} );
	} );
	return merged;
};

const MultiSelect = forwardRef(
	(
		{
			value,
			onChange,
			options = [],
			placeholder,
			menuPlacement = 'auto',
			// Six 36px rows and their five 2px gaps, as `Select`'s list.
			maxMenuHeight = 226,
			isOptionDisabled,
			onCreateOption,
			isCreatable = false,
			styles,
			// Invalid: the critical border (`.is-invalid` in MultiSelect.css)
			// and `aria-invalid`, its message named by `ariaErrorMessage`
			// (react-select passes `aria-errormessage`, not a description).
			invalid = false,
			ariaErrorMessage,
			...rest
		},
		ref
	) => {
		const creatable = isCreatable || Boolean( onCreateOption );
		const Select = creatable ? CreatableSelect : ReactSelect;
		const wrapperRef = useRef( null );

		// Enter stays in the select while it chooses or adds a value: an open
		// list, typed text, or any Enter in a creatable one, where a value is
		// typed and added with Enter, as in `TagInput`. react-select leaves the
		// key alone when nothing in the list matches, and inside a form the
		// browser would then send the form (Caching → Rules' "is in" values).
		// Heard after react-select's own handler, which keeps a key it used.
		//
		// Escape that closes the list is the list's alone, as in `Select`: a
		// drawer, dialog or filters panel around the select must not close
		// with it. With the list closed the key goes on, so it still closes
		// the drawer. The list is still in the page here: react-select's close
		// is only drawn after the event.
		const handleKeyDown = ( event ) => {
			const open = Boolean(
				wrapperRef.current?.querySelector( '.react-select__menu' )
			);
			if ( 'Escape' === event.key ) {
				if ( open ) {
					event.stopPropagation();
				}
				return;
			}
			if ( 'Enter' !== event.key || event.defaultPrevented ) {
				return;
			}
			if ( creatable || open || event.target.value ) {
				event.preventDefault();
			}
		};
		const [ emotionCache, setEmotionCache ] = useState( null );

		useEffect( () => {
			const root = wrapperRef.current?.getRootNode();
			if ( root && root.host ) {
				setEmotionCache(
					createCache( { key: 'tm-select', container: root } )
				);
			}
		}, [] );

		const select = (
			<Select
				ref={ ref }
				closeMenuOnSelect={ false }
				isMulti
				value={ value }
				onChange={ onChange }
				options={ options }
				placeholder={ placeholder }
				classNamePrefix="react-select"
				menuPlacement={ menuPlacement }
				maxMenuHeight={ maxMenuHeight }
				isOptionDisabled={ isOptionDisabled }
				onCreateOption={ onCreateOption }
				styles={ withCallerStyles( styles, {
					// Hover border matches every other select-style trigger in
					// the app (PageHeader's Filters button, the shared Select
					// and SearchableSelect components) — one neutral color.
					// Only `:hover` is touched; `base` (spread first) already
					// carries react-select's own default border logic, which
					// is what shows its blue ring while the control is
					// actually open (`state.isFocused`) — don't overwrite that.
					// The fields' corners (Figma "Buttons + Inputs"), as the
					// shared Select's; react-select draws 4px ones.
					control: ( base, state ) => ( {
						...base,
						minHeight: '32px !important',
						borderRadius: 'var( --tmc-radius-control )',
						paddingLeft: 8,
						paddingBlock: 4,
						boxShadow: 'unset',
						'&:hover': {
							borderColor: state.isFocused
								? base.borderColor
								: token( 'border-neutral-high' ),
						},
					} ),
					input: ( base ) => ( {
						...base,
						padding: 0,
					} ),
					valueContainer: ( base ) => ( {
						...base,
						height: '100%',
						padding: '0.3125rem 0',
						fontSize: 15,
						fontWeight: 400,
						lineHeight: '18px',
						gap: 4,
					} ),
					multiValue: ( base ) => ( {
						...base,
						height: '100%',
						margin: 0,
						alignItems: 'center',
					} ),
					multiValueLabel: ( base ) => ( {
						...base,
						padding: '0',
					} ),
					indicatorsContainer: ( base ) => ( {
						...base,
						height: '100%',
						fontSize: 15,
						fontWeight: 400,
						alignItems: 'center',
						alignSelf: 'center',
					} ),
					clearIndicator: ( base ) => ( {
						...base,
						height: 'fit-content',
						padding: '0 2px 0 0',
						cursor: 'pointer',
					} ),
					dropdownIndicator: ( base ) => ( {
						...base,
						height: 'fit-content',
						padding: '0 6px 0 0',
					} ),
					// The shared `Select`'s list: 4px from the field, 4px
					// inside, 8px corners and the select shadow.
					menu: ( base ) => ( {
						...base,
						zIndex: 20,
						marginBlock: 4,
						padding: 4,
						borderRadius: 8,
						backgroundColor: token( 'bg-card' ),
						boxShadow: 'var( --tmc-shadow-select )',
					} ),
					menuPortal: ( base ) => ( {
						...base,
						zIndex: 9999,
					} ),
					menuList: ( base ) => ( {
						...base,
						display: 'flex',
						flexDirection: 'column',
						gap: 2,
						paddingBlock: '0px !important',
					} ),
					noOptionsMessage: ( base ) => ( {
						...base,
						color: token( 'text-primary' ),
					} ),
					// `Select`'s rows: 36px, 12px to the text, 8px corners,
					// `bg-hover` under the pointer or the arrow keys and on a
					// chosen value.
					option: ( base, state ) => ( {
						...base,
						flexShrink: 0,
						boxSizing: 'border-box',
						height: 36,
						padding: '0 12px',
						borderRadius: 8,
						color: token( 'text-primary' ),
						backgroundColor:
							state.isFocused || state.isSelected
								? token( 'bg-hover' )
								: 'transparent',
						fontSize: 15,
						fontWeight: 400,
						lineHeight: '36px',
						whiteSpace: 'nowrap',
						overflow: 'hidden',
						textOverflow: 'ellipsis',
						opacity: ! state.isDisabled ? 1 : 0.6,
						cursor: ! state.isDisabled ? 'pointer' : 'default',
						':active': {
							backgroundColor: token( 'bg-hover' ),
						},
					} ),
				} ) }
				aria-invalid={ invalid || undefined }
				aria-errormessage={ invalid ? ariaErrorMessage : undefined }
				{ ...rest }
			/>
		);

		return (
			<div
				ref={ wrapperRef }
				className={ invalid ? 'is-invalid' : undefined }
				onKeyDown={ handleKeyDown }
			>
				{ emotionCache ? (
					<CacheProvider value={ emotionCache }>
						{ select }
					</CacheProvider>
				) : (
					select
				) }
			</div>
		);
	}
);

MultiSelect.displayName = 'MultiSelect';

export default MultiSelect;
