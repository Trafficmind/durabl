import { useEffect, useRef, useState } from '@wordpress/element';
import classNames from 'classnames';
import { __ } from 'lib/i18n';
import { SearchIcon } from 'assets/icons';
import styles from './SearchInput.module.css';

/**
 * Self-contained search field (own border/radius/height/focus — no dependency
 * on ambient Bootstrap `.form-control`, so it looks identical on every page,
 * including Shadow-DOM roots). The magnifier sits on the right by default;
 * pass `iconPosition="leading"` for the icon-left layout (Figma inputs).
 *
 * Debounces `onChange` internally (typing stays instant; the callback fires
 * once the user pauses) so consumers never re-implement search debouncing.
 * Pass `debounce={0}` to fire on every keystroke.
 *
 * @param {Object}   props
 * @param {string}   [props.value]        external value (also resets the field)
 * @param {Function} props.onChange       `(value) => void`, debounced
 * @param {string}   [props.placeholder]
 * @param {string}   [props.iconPosition] 'trailing' (default) | 'leading'
 * @param {string}   [props.size]         'md' (default, 36px / 14px text) |
 *                                        'lg' (44px / 16px text, a 20px icon —
 *                                        the height of a `size="lg"` Select or
 *                                        Button beside it)
 * @param {number}   [props.debounce]     debounce in ms (default 300; 0 = off)
 * @param {number}   [props.maxLength]    the most characters the field takes
 * @param {string}   [props.className]    extra class on the wrapper (e.g. width)
 * @param {Function} [props.onKeyDown]    the field's own keydown (a search in a
 *                                        form keeping Enter)
 */
const SearchInput = ( {
	value = '',
	onChange,
	placeholder,
	iconPosition = 'trailing',
	size = 'md',
	debounce = 300,
	maxLength,
	className,
	onKeyDown,
} ) => {
	const leading = iconPosition === 'leading';
	const large = 'lg' === size;
	// The magnifier keeps a 1px line at either size (24-unit icon).
	const iconSize = large ? 20 : 18;
	// Local text keeps typing instant; `onChange` is what we debounce. Seeded
	// from `value` and re-synced whenever the external value changes (e.g. a
	// programmatic reset) — never mid-typing, since `value` only moves once our
	// own debounced onChange has propagated back.
	const [ text, setText ] = useState( value );
	const timerRef = useRef();

	useEffect( () => {
		setText( value );
	}, [ value ] );

	useEffect( () => () => clearTimeout( timerRef.current ), [] );

	const handleChange = ( e ) => {
		const next = e.target.value;
		setText( next );
		clearTimeout( timerRef.current );
		if ( debounce > 0 ) {
			timerRef.current = setTimeout( () => onChange( next ), debounce );
		} else {
			onChange( next );
		}
	};

	return (
		<div
			className={ classNames(
				styles.wrapper,
				leading && styles.wrapperLeading,
				large && styles.lg,
				className
			) }
		>
			<span className={ styles.icon }>
				<SearchIcon
					width={ iconSize }
					height={ iconSize }
					strokeWidth={ 24 / iconSize }
				/>
			</span>
			<input
				type="text"
				className={ styles.input }
				placeholder={ placeholder ?? __( 'Search…' ) }
				value={ text }
				onChange={ handleChange }
				onKeyDown={ onKeyDown }
				maxLength={ maxLength }
			/>
		</div>
	);
};

export default SearchInput;
