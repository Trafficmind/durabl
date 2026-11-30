import { useState } from '@wordpress/element';
import { GlobeIcon } from 'assets/icons';
import { assetUrl } from 'lib/assets';
import styles from './Flag.module.css';

// Flags ship as static plugin assets (flag-icons 1×1 set under assets/flags/)
// and are referenced by URL rather than bundled — the full set is ~2.7MB and
// only the handful of countries actually shown are ever fetched. Built through
// assetUrl(), which applies the static-asset proxy's base and suffix.

// The globe of a list's "Others" row (`OthersIcon`, Figma 8788:98460): 20px
// in a 22px disc at a 1.17px line, scaled to the flag's size.
const GLOBE_SHARE = 20 / 22;
const GLOBE_STROKE = 1.17;
const UNKNOWN = 'xx';

/**
 * Circular country flag by ISO 3166-1 alpha-2 code. A missing or unknown code
 * (a private or unresolved address), or a flag that fails to load, draws the
 * "Others" row's globe — white on an accent disc — in the flag's place.
 *
 * @param {Object}  props
 * @param {string}  [props.code]        ISO alpha-2 (e.g. "DE"), case-insensitive.
 * @param {string}  [props.countryCode] Alias for `code` (legacy call sites).
 * @param {number}  [props.size]        px size (default 64).
 * @param {boolean} [props.round]       circular crop (default true).
 * @param {string}  [props.label]       the country's name, for assistive tech and as a tooltip;
 *                                      without it the flag is decorative.
 * @param {string}  [props.className]
 */
export const Flag = ( {
	code,
	countryCode,
	size = 64,
	round = true,
	label,
	className,
} ) => {
	const iso = String( code ?? countryCode ?? '' )
		.trim()
		.toLowerCase();
	const [ failed, setFailed ] = useState( false );

	const box = {
		width: size,
		height: size,
		borderRadius: round ? '50%' : 0,
		flexShrink: 0,
	};

	// `xx` is the set's own "unknown" flag (a crossed-out square), the code a
	// report gives a country it could not resolve: the globe stands for it too.
	const src = iso && UNKNOWN !== iso ? assetUrl( `flags/${ iso }.svg` ) : '';

	// No code, no asset bootstrap or no flag file: the globe, rather than a
	// request that cannot resolve.
	if ( ! src || failed ) {
		// Wrapped so the name shows on hover, like a real flag's `title`: an SVG
		// shows no tooltip for a `title` attribute.
		return (
			<span
				className={ [ styles.globe, className ]
					.filter( Boolean )
					.join( ' ' ) }
				style={ { width: size, height: size } }
				role={ label ? 'img' : undefined }
				aria-label={ label }
				title={ label }
			>
				<GlobeIcon
					size={ Math.round( size * GLOBE_SHARE ) }
					strokeWidth={ GLOBE_STROKE }
					aria-hidden
				/>
			</span>
		);
	}

	return (
		<img
			className={ [ styles.flag, className ]
				.filter( Boolean )
				.join( ' ' ) }
			style={ { ...box, objectFit: 'cover', display: 'block' } }
			src={ src }
			alt={ label ?? '' }
			title={ label }
			width={ size }
			height={ size }
			onError={ () => setFailed( true ) }
		/>
	);
};
