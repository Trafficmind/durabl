import { useId, useState, useRef } from '@wordpress/element';
import classNames from 'classnames';
import { __, sprintf } from 'lib/i18n';
import { XIcon } from 'assets/icons';
import { TruncatedLabel } from 'components/TruncatedLabel';
import { useCollapsedChips } from './hooks/useCollapsedChips';
import styles from './TagInput.module.css';

// `separators`: ASCII whitespace, a comma and a semicolon end an entry.
const SEPARATOR = /[\t\n\f\r ,;]/;
const SEPARATOR_RUNS = /[\t\n\f\r ,;]+/;

const splitEntries = ( text ) => text.split( SEPARATOR_RUNS ).filter( Boolean );

// The most chips a collapsed field draws when nothing caps it further.
const COLLAPSE_MAX = 3;

const TagInput = ( {
	value = [],
	onChange,
	placeholder,
	disabled = false,
	validate = null,
	onInvalid = () => {},
	onInputChange = () => {},
	// 'silver' renders the design-system chips (the grey badge — Surface/
	// Neutral/low, Text/Secondary — in a token-styled input shell); default keeps the legacy Bootstrap look.
	variant = 'default',
	// 'lg': 44px with 16px text, the height of a `size="lg"` Select beside it.
	size = 'md',
	// The text field's accessible name and description: the id of the label
	// naming the list, and of whatever explains a rejected entry.
	ariaLabelledBy,
	ariaDescribedBy,
	// The text field's accessible name as text, where no label element names it.
	ariaLabel,
	// Invalid: `aria-invalid` on the text field and the critical border on the
	// shell, kept while it has the focus, as `TextInput` draws it.
	ariaInvalid,
	// Split what is typed, pasted or left on blur at ASCII whitespace, commas
	// and semicolons, one chip per part: a pasted `'self' https://example.com` gives
	// two chips.
	separators = false,
	// One line while the focus is elsewhere: as many chips as fit, at most
	// `collapseMax`, and "+N more" for the rest. With the focus inside, the
	// field shows every chip and the text field under them, floating over
	// what follows it without moving it.
	collapse = false,
	collapseMax = COLLAPSE_MAX,
	// `( tag, index ) => boolean`: the chips drawn as refused.
	isTagInvalid,
	// `( tag, index ) => ?{ label, hint, actionLabel, onAction }`: a status the
	// chip carries (a caution tint): `label` as text after the entry, `hint` as
	// the chip's hover tooltip and a screen-reader description instead, with an
	// optional action button. Not a refusal: the field stays valid. Fields that
	// do not collapse only.
	tagNote,
	// Drawn under the field and moved with it when it expands: a field
	// error's `FieldBubble` `stack`. Collapsing fields only.
	below,
} ) => {
	const [ inputValue, setInputValue ] = useState( '' );
	const [ focused, setFocused ] = useState( false );
	const inputRef = useRef( null );
	const idBase = useId();
	const { measuring, lineRef, copyRef, shown } = useCollapsedChips( {
		enabled: collapse,
		count: value.length,
		max: collapseMax,
		contentKey: value.join( '\n' ),
	} );

	const expanded = collapse && focused;
	const drawn = collapse && ! expanded ? shown : value.length;
	const hidden = value.length - drawn;

	const addTag = ( raw ) => {
		const tag = raw.trim();
		if ( ! tag || value.includes( tag ) ) {
			setInputValue( '' );
			return;
		}
		// Optional caller-supplied gate: reject the entry, report it, and keep
		// the text so the user can correct it rather than silently dropping it.
		if ( validate && ! validate( tag ) ) {
			onInvalid( tag );
			return;
		}
		onChange( [ ...value, tag ] );
		setInputValue( '' );
	};

	// Adds every part as a chip; what a caller's gate refuses stays in the
	// text field, before `rest`. Returns the text left in the field.
	const addEntries = ( parts, rest = '' ) => {
		const next = [ ...value ];
		const refused = [];
		parts.forEach( ( tag ) => {
			if ( next.includes( tag ) ) {
				return;
			}
			if ( validate && ! validate( tag ) ) {
				onInvalid( tag );
				refused.push( tag );
				return;
			}
			next.push( tag );
		} );
		if ( next.length > value.length ) {
			onChange( next );
		}
		const remaining = [ ...refused, rest ].filter( Boolean ).join( ' ' );
		setInputValue( remaining );
		return remaining;
	};

	const commit = () => {
		if ( separators ) {
			addEntries( splitEntries( inputValue ) );
			return;
		}
		addTag( inputValue );
	};

	const removeTag = ( index ) => {
		onChange( value.filter( ( _, i ) => i !== index ) );
	};

	const handleKeyDown = ( e ) => {
		if ( e.key === 'Enter' || e.key === ',' ) {
			e.preventDefault();
			commit();
		} else if ( e.key === 'Backspace' && ! inputValue && value.length ) {
			removeTag( value.length - 1 );
		}
	};

	const handleInputChange = ( e ) => {
		const text = e.target.value;
		if ( separators && SEPARATOR.test( text ) ) {
			// Everything before the last separator is complete; what follows
			// it is still being typed.
			const parts = text.split( SEPARATOR_RUNS );
			const rest = parts.pop();
			onInputChange( addEntries( parts.filter( Boolean ), rest ) );
			return;
		}
		setInputValue( text );
		onInputChange( text );
	};

	// A pasted list becomes its chips at once, the text around the caret
	// included; a single pasted entry is pasted as text.
	const handlePaste = ( e ) => {
		const pasted = e.clipboardData?.getData( 'text' ) ?? '';
		if ( ! separators || ! SEPARATOR.test( pasted ) ) {
			return;
		}
		e.preventDefault();
		const { selectionStart, selectionEnd } = e.currentTarget;
		const start = selectionStart ?? inputValue.length;
		const end = selectionEnd ?? inputValue.length;
		onInputChange(
			addEntries(
				splitEntries(
					inputValue.slice( 0, start ) +
						pasted +
						inputValue.slice( end )
				)
			)
		);
	};

	const silver = variant === 'silver';
	const large = size === 'lg';

	const chipClass = ( invalid ) =>
		classNames(
			styles.tag,
			silver && styles.tagSilver,
			collapse && styles.tagFit,
			invalid && styles.tagInvalid
		);
	const removeClass = classNames(
		styles.remove,
		silver && styles.removeSilver
	);
	const removeGlyph = silver ? <XIcon size={ 12 } strokeWidth={ 2 } /> : '×';
	const invalidAt = ( tag, index ) =>
		Boolean( isTagInvalid && isTagInvalid( tag, index ) );

	const chip = ( tag, i ) => {
		const invalid = invalidAt( tag, i );
		const note = tagNote ? tagNote( tag, i ) : null;
		const action = Boolean(
			note?.actionLabel && note?.onAction && ! disabled
		);
		// The action's label is the same on every chip: the chip's text
		// describes it, so a screen reader names the entry it acts on.
		const textId = action && ! collapse ? `${ idBase }-tag-${ i }` : null;
		const hintId =
			note?.hint && ! collapse ? `${ idBase }-hint-${ i }` : null;
		const describedBy = [ textId, hintId ].filter( Boolean ).join( ' ' );
		return (
			// `data-refused`, not `data-invalid`: the text field carries the
			// field's invalid state, and a refused submit focuses it, not a
			// chip's Remove button.
			<span
				key={ i }
				className={ classNames(
					chipClass( invalid ),
					note && styles.tagNoted
				) }
				data-refused={ invalid ? 'true' : undefined }
				title={ hintId ? note.hint : undefined }
			>
				{ collapse && (
					<TruncatedLabel
						bare
						className={ styles.tagText }
						text={ tag }
					/>
				) }
				{ ! collapse && textId && <span id={ textId }>{ tag }</span> }
				{ ! collapse && ! textId && tag }
				{ note?.label && (
					<span className={ styles.tagNote }>{ note.label }</span>
				) }
				{ hintId && (
					<span id={ hintId } className={ styles.srOnly }>
						{ note.hint }
					</span>
				) }
				{ action && (
					<button
						type="button"
						className={ styles.tagAction }
						aria-describedby={ describedBy || undefined }
						onClick={ ( e ) => {
							e.stopPropagation();
							note.onAction( tag, i );
						} }
					>
						{ note.actionLabel }
					</button>
				) }
				{ ! disabled && (
					<button
						type="button"
						className={ removeClass }
						onClick={ ( e ) => {
							e.stopPropagation();
							removeTag( i );
							// The button goes with its chip: an expanded
							// field keeps the focus, and stays open.
							if ( expanded ) {
								inputRef.current?.focus();
							}
						} }
						aria-label={ sprintf(
							/* translators: %s: the entry the button removes */
							__( 'Remove %s' ),
							tag
						) }
					>
						{ removeGlyph }
					</button>
				) }
			</span>
		);
	};

	// Collapsed with chips, the text field leaves the line but stays a Tab
	// stop: taking the focus expands the field, which shows it again.
	const inputClass = classNames(
		styles.input,
		silver && styles.inputSilver,
		collapse && value.length > 0 && ! expanded && styles.inputHidden,
		expanded && value.length > 0 && styles.inputBelow
	);
	// A collapsing field shows its placeholder under the chips once expanded.
	const placeholderShown = 0 === value.length || expanded;

	const input = ! disabled && (
		<input
			ref={ inputRef }
			className={ inputClass }
			value={ inputValue }
			aria-label={ ariaLabel }
			aria-labelledby={ ariaLabelledBy }
			aria-describedby={ ariaDescribedBy }
			aria-invalid={ ariaInvalid || undefined }
			placeholder={ placeholderShown ? placeholder : '' }
			onChange={ handleInputChange }
			onPaste={ handlePaste }
			onKeyDown={ handleKeyDown }
			onBlur={ () => inputValue.trim() && commit() }
		/>
	);

	const shellClass = classNames(
		styles.container,
		silver && styles.containerSilver,
		large && styles.lg,
		disabled && styles.disabled,
		ariaInvalid && styles.invalid,
		collapse && styles.shellCollapse,
		expanded && styles.expanded
	);

	if ( ! collapse ) {
		return (
			<div
				className={ shellClass }
				onClick={ () => inputRef.current?.focus() }
			>
				{ value.map( chip ) }
				{ input }
			</div>
		);
	}

	const hiddenInvalid = value
		.slice( drawn )
		.some( ( tag, i ) => invalidAt( tag, drawn + i ) );

	return (
		<div
			className={ classNames(
				styles.field,
				silver && styles.fieldSilver,
				large && styles.fieldLg
			) }
			onFocus={ () => setFocused( true ) }
			onBlur={ ( e ) => {
				if ( ! e.currentTarget.contains( e.relatedTarget ) ) {
					setFocused( false );
				}
			} }
		>
			<div className={ styles.overlay }>
				<div
					className={ shellClass }
					data-expanded={ expanded ? 'true' : undefined }
					onClick={ () => inputRef.current?.focus() }
					// A press outside the text field keeps the focus where
					// it is: the field would otherwise collapse under the
					// pointer before the click lands.
					onMouseDown={ ( e ) => {
						if ( e.target !== inputRef.current ) {
							e.preventDefault();
						}
					} }
				>
					<div ref={ lineRef } className={ styles.line }>
						{ value.slice( 0, drawn ).map( chip ) }
						{ input }
						{ hidden > 0 && (
							<span
								className={ classNames(
									styles.more,
									hiddenInvalid && styles.moreInvalid
								) }
							>
								{ sprintf(
									/* translators: %d: how many more entries the collapsed field holds */
									__( '+%d more' ),
									hidden
								) }
							</span>
						) }
					</div>
					{ /* Every chip at its natural width, and "+N more" at its
					     widest, for `useCollapsedChips` to count. Inside the
					     shell, so the variant's chip styles apply. */ }
					{ measuring && (
						<span className={ styles.copy } aria-hidden="true">
							<span ref={ copyRef } className={ styles.copyLine }>
								{ value.map( ( tag, i ) => (
									<span
										key={ i }
										className={ chipClass( false ) }
										data-chip-entry=""
									>
										<span className={ styles.tagText }>
											{ tag }
										</span>
										{ ! disabled && (
											<span className={ removeClass }>
												{ removeGlyph }
											</span>
										) }
									</span>
								) ) }
								<span
									className={ styles.more }
									data-chip-more=""
								>
									{ sprintf(
										/* translators: %d: how many more entries the collapsed field holds */
										__( '+%d more' ),
										value.length
									) }
								</span>
							</span>
						</span>
					) }
				</div>
				{ below }
			</div>
		</div>
	);
};

export default TagInput;
