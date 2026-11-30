import { forwardRef, useLayoutEffect, useRef } from '@wordpress/element';
import classNames from 'classnames';
import s from './styles.module.css';

/**
 * Design-system multi-line field, the `TextInput` look (8px radius, accent
 * border on focus, critical border when invalid) at 14px on 20px lines, or
 * 16px with `size="lg"`.
 *
 * Like `TextInput` there is no `className`: the rules are qualified with
 * `textarea` to beat wp-admin's forms.css on the plain-mounted pages.
 *
 * The ref is forwarded to the `<textarea>` (focus, selection, copy).
 *
 * @param {Object}   props
 * @param {string}   [props.id]
 * @param {string}   props.value
 * @param {Function} [props.onChange]        `(value) => void`; optional when `readOnly`
 * @param {Function} [props.onBlur]          `(event) => void`
 * @param {string}   [props.placeholder]
 * @param {number}   [props.rows]            visible lines (default 2; none with `fill`
 *                                           unless given)
 * @param {boolean}  [props.autoGrow]        grows with its text (at least `rows`
 *                                           tall), never scrolling — a read-only
 *                                           preview must show all of what it previews
 * @param {boolean}  [props.fill]            grows to fill its container's height
 *                                           (`flex: 1` in a flex column, `height: 100%`
 *                                           otherwise) instead of sizing by `rows`
 * @param {boolean}  [props.mono]            monospace text (tokens, configuration)
 * @param {string}   [props.size]            'md' (default, 14px text) | 'lg' (16px
 *                                           text, the size of the 44px single-line
 *                                           fields beside it); 20px lines either way
 * @param {string}   [props.ariaLabel]       accessible name when no `<label>` points at it
 * @param {string}   [props.ariaDescribedBy] id of the text that describes the field
 *                                           (its validation error)
 * @param {boolean}  [props.invalid]         critical border (validation error)
 * @param {boolean}  [props.disabled]
 * @param {boolean}  [props.readOnly]        selectable and copyable, not editable
 * @param {boolean}  [props.spellCheck]      the `spellcheck` attribute
 */
export const TextArea = forwardRef( function TextArea(
	{
		id,
		value,
		onChange,
		onBlur,
		placeholder,
		rows,
		fill = false,
		autoGrow = false,
		mono = false,
		size = 'md',
		ariaLabel,
		ariaDescribedBy,
		invalid = false,
		disabled = false,
		readOnly = false,
		spellCheck,
	},
	ref
) {
	const node = useRef( null );
	const setNode = ( element ) => {
		node.current = element;
		if ( 'function' === typeof ref ) {
			ref( element );
		} else if ( ref ) {
			ref.current = element;
		}
	};

	// Whether the height on the element is one `autoGrow` wrote: only that one is
	// taken back, never a height the user dragged the resize handle to.
	const grown = useRef( false );

	// Measured before paint so the box never shows a scrollbar for a frame.
	useLayoutEffect( () => {
		const element = node.current;
		if ( ! element ) {
			return;
		}
		if ( ! autoGrow ) {
			// Turned off on the same node (the WAF expression preview becoming its
			// editor): drop the measured height so `rows` sizes it again.
			if ( grown.current ) {
				element.style.height = '';
				grown.current = false;
			}
			return;
		}

		const measure = () => {
			element.style.height = 'auto';
			// The box is border-box and scrollHeight leaves the border out.
			const border = element.offsetHeight - element.clientHeight;
			element.style.height = `${ element.scrollHeight + border }px`;
			grown.current = true;
		};
		measure();

		// The text re-wraps when the width changes (a drawer settling to its
		// width, a narrower window), so the height is measured again then. The
		// height this writes changes no width, so it cannot loop.
		if ( 'undefined' === typeof window.ResizeObserver ) {
			return;
		}
		let width = element.clientWidth;
		const observer = new window.ResizeObserver( () => {
			if ( element.clientWidth !== width ) {
				width = element.clientWidth;
				measure();
			}
		} );
		observer.observe( element );
		return () => observer.disconnect();
	}, [ autoGrow, value ] );

	return (
		<textarea
			ref={ setNode }
			id={ id }
			className={ classNames(
				s.textarea,
				fill && s.fill,
				autoGrow && s.autoGrow,
				mono && s.mono,
				'lg' === size && s.lg,
				invalid && s.invalid
			) }
			value={ value }
			placeholder={ placeholder }
			rows={ rows ?? ( fill ? undefined : 2 ) }
			aria-label={ ariaLabel }
			aria-describedby={ ariaDescribedBy }
			aria-invalid={ invalid || undefined }
			disabled={ disabled }
			readOnly={ readOnly || undefined }
			spellCheck={ spellCheck }
			onChange={ ( e ) => onChange?.( e.target.value ) }
			onBlur={ onBlur }
		/>
	);
} );
