import { useId, useRef, useState } from '@wordpress/element';

const NOT_DIGIT = /[^0-9]/g;
const NOT_ALPHANUMERIC = /[^a-zA-Z0-9]/g;

/**
 * One box per character. Typing moves forward, Backspace on an empty box moves
 * back, the arrows move freely and a paste is spread over the boxes from the one
 * it lands in. Characters outside the allowed set are dropped.
 *
 * @param {Object}   options
 * @param {number}   options.length
 * @param {boolean}  options.allowLetters
 * @param {Function} options.onChange     receives the joined value on every change
 */
export const usePinInput = ( { length, allowLetters, onChange } ) => {
	const [ values, setValues ] = useState( () => Array( length ).fill( '' ) );
	const refs = useRef( [] );
	// The message under the boxes, which every box points at while it shows.
	const errorId = useId();
	const disallowed = allowLetters ? NOT_ALPHANUMERIC : NOT_DIGIT;

	const focus = ( index ) => {
		const target =
			refs.current[ Math.max( 0, Math.min( length - 1, index ) ) ];
		target?.focus();
	};

	const commit = ( next ) => {
		setValues( next );
		onChange( next.join( '' ) );
	};

	const fill = ( index, text ) => {
		const chars = text.replace( disallowed, '' ).toLowerCase().split( '' );
		if ( ! chars.length ) {
			return;
		}

		const next = [ ...values ];
		chars.slice( 0, length - index ).forEach( ( char, offset ) => {
			next[ index + offset ] = char;
		} );
		commit( next );
		focus( index + chars.length );
	};

	const handleChange = ( index, event ) => {
		const raw = event.target.value;

		if ( '' === raw ) {
			const next = [ ...values ];
			next[ index ] = '';
			commit( next );
			return;
		}

		if ( raw.length >= length ) {
			fill( 0, raw );
			return;
		}

		// A box that already held a character now holds two; keep the new one.
		const typed =
			raw.length > 1 && raw.startsWith( values[ index ] )
				? raw.slice( values[ index ].length )
				: raw;
		fill( index, typed );
	};

	const handleKeyDown = ( index, event ) => {
		if (
			'Backspace' === event.key &&
			'' === values[ index ] &&
			index > 0
		) {
			event.preventDefault();
			const next = [ ...values ];
			next[ index - 1 ] = '';
			commit( next );
			focus( index - 1 );
		} else if ( 'ArrowLeft' === event.key ) {
			event.preventDefault();
			focus( index - 1 );
		} else if ( 'ArrowRight' === event.key ) {
			event.preventDefault();
			focus( index + 1 );
		}
	};

	const handlePaste = ( index, event ) => {
		event.preventDefault();
		fill( index, event.clipboardData?.getData( 'text' ) ?? '' );
	};

	const setRef = ( index ) => ( node ) => {
		refs.current[ index ] = node;
	};

	return {
		values,
		errorId,
		inputMode: allowLetters ? 'text' : 'numeric',
		setRef,
		handleChange,
		handleKeyDown,
		handlePaste,
	};
};
