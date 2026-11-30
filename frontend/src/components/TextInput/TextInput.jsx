import { forwardRef } from '@wordpress/element';
import classNames from 'classnames';
import s from './styles.module.css';

// A key, a token, an API secret — not a sign-in. Beside another text field it
// reads to browsers and password managers as a login form, which they offer to
// save or fill; these switch that off for each of the common managers.
const NOT_A_CREDENTIAL = {
	autoComplete: 'off',
	spellCheck: false,
	'data-1p-ignore': true,
	'data-lpignore': 'true',
	'data-bwignore': true,
	'data-form-type': 'other',
};

// The input types the styles are qualified for; anything else renders `text`.
const TYPES = [ 'text', 'email', 'url', 'search', 'password' ];

/**
 * Design-system text input (8px radius, accent border on focus) matching the
 * shared Select trigger. `md` is 36px / 14px text; `lg` is 40px / 16px text;
 * `xl` is 44px / 16px text, the height of a `size="lg"` Select beside it.
 *
 * There is deliberately no `className`: the base rules are qualified with the
 * input type to beat wp-admin's forms.css on the plain-mounted pages, so a
 * caller's single class could never win — add a `size` instead.
 *
 * The ref is forwarded to the `<input>` (focus, selection).
 *
 * @param {Object}   props
 * @param {string}   [props.id]
 * @param {string}   [props.name]
 * @param {string}   [props.type]            'text' (default) | 'email' | 'url' |
 *                                           'search' | 'password'
 * @param {string}   props.value
 * @param {Function} props.onChange          `(value) => void`
 * @param {Function} [props.onBlur]          `(event) => void`
 * @param {Function} [props.onKeyDown]       `(event) => void`
 * @param {string}   [props.placeholder]
 * @param {string}   [props.size]            'md' (default) | 'lg' | 'xl'
 * @param {boolean}  [props.mono]            monospace text (keys, hashes, paths)
 * @param {string}   [props.ariaLabel]       accessible name when no `<label>` points at it
 * @param {string}   [props.ariaDescribedBy] id of the text that describes the field
 *                                           (its validation error)
 * @param {boolean}  [props.invalid]         critical border (validation error)
 * @param {boolean}  [props.disabled]
 * @param {number}   [props.maxLength]
 * @param {string}   [props.autoComplete]    the `autocomplete` attribute; wins over
 *                                           `notCredential`'s `off`
 * @param {boolean}  [props.spellCheck]      the `spellcheck` attribute; wins over
 *                                           `notCredential`'s `false`
 * @param {boolean}  [props.notCredential]   a key or a secret, not a sign-in: no
 *                                           autofill and no password-manager offers
 */
export const TextInput = forwardRef( function TextInput(
	{
		id,
		name,
		type = 'text',
		value,
		onChange,
		onBlur,
		onKeyDown,
		placeholder,
		size = 'md',
		mono = false,
		ariaLabel,
		ariaDescribedBy,
		invalid = false,
		disabled = false,
		maxLength,
		autoComplete,
		spellCheck,
		notCredential = false,
	},
	ref
) {
	const credential = notCredential ? NOT_A_CREDENTIAL : {};

	return (
		<input
			ref={ ref }
			id={ id }
			name={ name }
			type={ TYPES.includes( type ) ? type : 'text' }
			className={ classNames(
				s.input,
				'lg' === size && s.lg,
				'xl' === size && s.xl,
				mono && s.mono,
				invalid && s.invalid
			) }
			value={ value }
			placeholder={ placeholder }
			aria-label={ ariaLabel }
			aria-describedby={ ariaDescribedBy }
			aria-invalid={ invalid || undefined }
			disabled={ disabled }
			maxLength={ maxLength }
			{ ...credential }
			autoComplete={ autoComplete ?? credential.autoComplete }
			spellCheck={ spellCheck ?? credential.spellCheck }
			onChange={ ( e ) => onChange( e.target.value ) }
			onBlur={ onBlur }
			onKeyDown={ onKeyDown }
		/>
	);
} );
