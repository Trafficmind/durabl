import classNames from 'classnames';
import { LoaderCircleIcon } from 'assets/icons';
import s from './styles.module.css';

// The Figma button set (8660:71130) is a tone × style grid. Each tone class
// sets the colours its styles read; each style class says which of them paint
// the ground, the border and the label.
const TONES = {
	accent: s.accent,
	neutral: s.neutral,
	success: s.success,
	critical: s.critical,
	caution: s.caution,
	sell: s.sell,
};

const LOOKS = {
	main: s.main,
	minor: s.minor,
	outline: s.outline,
};

// The older variant names, each one cell of the grid; `link` and `mutedLink`
// are text links, which the set does not draw.
const VARIANTS = {
	primary: { tone: 'accent', look: 'main' },
	subtle: { tone: 'accent', look: 'minor' },
	secondary: { tone: 'neutral', look: 'outline' },
	tertiary: { tone: 'neutral', look: 'outline' },
	neutral: { tone: 'neutral', look: 'minor' },
	critical: { tone: 'critical', look: 'minor' },
	dangerSubtle: { tone: 'critical', look: 'minor' },
	danger: { tone: 'critical', look: 'main' },
};

const LINK_CLASS = {
	link: s.link,
	mutedLink: `${ s.link } ${ s.muted }`,
};

/**
 * Shared action button — the Figma button set (8660:71130). A `tone` (accent,
 * neutral, success, critical, caution, sell) in a `look`: `main` is the tone's
 * solid fill with white text, its 200 step on hover; `minor` (Figma's
 * "monir") the tone's low tint with text in the tone, its med tint on hover;
 * `outline` a med border in the tone with text in the tone, swapped for the
 * med tint on hover. `sell` is drawn in `main` only (a violet-to-accent
 * gradient). Disabled, a `main` or `minor` button turns Surface/Neutral/low
 * with no stroke and an `outline` one keeps only a Border/Neutral/med stroke;
 * the label and icons take Text/Disabled. `round` is the set's circle role
 * (fully rounded ends) instead of its 8px squircle.
 *
 * The older `variant` names stay, each one cell of the grid: `primary` accent
 * main, `subtle` accent minor, `secondary` and `tertiary` neutral outline,
 * `neutral` neutral minor, `critical` and `dangerSubtle` critical minor,
 * `danger` critical main. `link` is a text link with no fill and no padding
 * box — accent text, 15px/18px (14px at `size="sm"`) — for the "Edit", "Check
 * again" and "View all ›" actions inside a card, and `mutedLink` the same link
 * in grey; a text link fades when disabled. An optional leading `icon` node
 * renders before the label, `trailingIcon` after (e.g. the arrow on a
 * "Continue" button or the chevron on "View all").
 *
 * With `href` it renders an `<a>` with the same look instead of a `<button>`
 * (navigation, not an action). A disabled or loading link keeps no `href` and
 * carries `aria-disabled`, so it can be neither followed nor focused; a link
 * opening in a new tab (`target="_blank"`) gets `rel="noopener noreferrer"`
 * unless the caller passes its own `rel`.
 *
 * @param {Object}   props
 * @param {Node}     props.children
 * @param {string}   [props.variant]      'primary' (default) | 'secondary' | 'neutral' |
 *                                        'critical' | 'danger' | 'dangerSubtle' | 'subtle' |
 *                                        'tertiary' | 'link' | 'mutedLink'
 * @param {string}   [props.tone]         'accent' | 'neutral' | 'success' | 'critical' |
 *                                        'caution' | 'sell' — with `look`, takes the place
 *                                        of `variant`
 * @param {string}   [props.look]         'main' | 'minor' | 'outline' (default 'main'
 *                                        when only `tone` is given)
 * @param {boolean}  [props.round]        the set's circle role: fully rounded ends
 * @param {string}   [props.size]         'md' (default — the set's s: 36px, 12px to the
 *                                        edges, a 16px icon 6px from a 15/16 label) |
 *                                        'lg' (the set's m: 44px, 16px to the edges, a
 *                                        20px icon, a 16/20 label) | 'sm' (36px, a 14px
 *                                        label 8px from the edges — a compact row action,
 *                                        not in the set). For `link`, only `sm` applies
 *                                        (14px text).
 * @param {Node}     [props.icon]         leading icon element
 * @param {Node}     [props.trailingIcon] trailing icon element
 * @param {string}   [props.href]         renders an anchor to this URL instead of a button
 * @param {string}   [props.target]       anchor target (with `href` only)
 * @param {string}   [props.rel]          anchor rel (with `href` only); defaults to
 *                                        'noopener noreferrer' for `target="_blank"`
 * @param {string}   [props.type]         button type (default 'button'; ignored with `href`)
 * @param {boolean}  [props.disabled]
 * @param {boolean}  [props.loading]      shows a spinning loader in place of the
 *                                        leading icon and disables the button
 *                                        (keeps its look, not the disabled one)
 * @param {Function} [props.onClick]
 * @param {boolean}  [props.fullWidth]    span the container, the label at the
 *                                        start and the trailing icon at the end
 *                                        (a card's "View all ›" footer link)
 * @param {string}   [props.className]
 * @param {string}   [props.ariaLabel]    accessible name when the visible label
 *                                        alone does not say what it acts on (a
 *                                        "Remove" repeated on every row)
 * @param {boolean}  [props.ariaExpanded] `aria-expanded` for a button that shows
 *                                        and hides something (a panel); left
 *                                        out when not given
 * @param {string}   [props.describedBy]  `aria-describedby`: the id of the text
 *                                        that explains the button (why it is
 *                                        unavailable); left out when not given
 * @param {string}   [props.ariaControls] `aria-controls`: the id of what it shows
 *                                        while that is in the page (Tools'
 *                                        floating panels find their button by it)
 */
export const Button = ( {
	children,
	variant = 'primary',
	tone,
	look,
	round = false,
	size = 'md',
	icon,
	trailingIcon,
	href,
	target,
	rel,
	type = 'button',
	disabled = false,
	loading = false,
	onClick,
	fullWidth = false,
	className,
	ariaLabel,
	ariaExpanded,
	ariaControls,
	describedBy,
} ) => {
	const inactive = disabled || loading;
	const linkClass = tone ? undefined : LINK_CLASS[ variant ];
	const cell = tone
		? { tone, look: look ?? 'main' }
		: VARIANTS[ variant ] ?? VARIANTS.primary;
	const classes = classNames(
		s.button,
		linkClass ?? [
			TONES[ cell.tone ] ?? s.accent,
			LOOKS[ cell.look ] ?? s.main,
		],
		round && s.round,
		size === 'sm' && s.sm,
		size === 'lg' && s.lg,
		loading && s.loading,
		fullWidth && s.fullWidth,
		className
	);

	const content = (
		<>
			{ loading ? (
				<span className={ s.icon }>
					<LoaderCircleIcon
						size={ 18 }
						className={ s.spinner }
						aria-hidden="true"
					/>
				</span>
			) : (
				icon && <span className={ s.icon }>{ icon }</span>
			) }
			<span className={ s.label }>{ children }</span>
			{ trailingIcon && (
				<span className={ s.icon }>{ trailingIcon }</span>
			) }
		</>
	);

	if ( href ) {
		return (
			// The rule reads `href={ undefined }` beside `onClick` as an anchor
			// used as a button; the two are only ever dropped together, for a
			// disabled link that must be neither followed nor clicked.
			// eslint-disable-next-line jsx-a11y/anchor-is-valid
			<a
				className={ classes }
				href={ inactive ? undefined : href }
				target={ target }
				rel={
					rel ??
					( target === '_blank' ? 'noopener noreferrer' : undefined )
				}
				aria-disabled={ inactive ? 'true' : undefined }
				aria-label={ ariaLabel }
				onClick={ inactive ? undefined : onClick }
			>
				{ content }
			</a>
		);
	}

	return (
		// eslint-disable-next-line react/button-has-type
		<button
			type={ type }
			className={ classes }
			disabled={ inactive }
			aria-label={ ariaLabel }
			aria-expanded={ ariaExpanded }
			aria-controls={ ariaControls }
			aria-describedby={ describedBy }
			onClick={ loading ? undefined : onClick }
		>
			{ content }
		</button>
	);
};
