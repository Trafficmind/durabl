import classNames from 'classnames';
import { sliderFill } from './sliderFill';
import styles from './styles.module.css';

/**
 * The shared range slider (Figma "slider": Base 9416:58316, Disabled
 * 11887:128479): a 4px track filled up to a 12px white thumb with a 2px ring,
 * accent while usable and the neutral 12% grey while disabled.
 *
 * A native `<input type="range">`, so the keyboard, the pointer and the ARIA
 * value come with it. The box is the thumb's 12px high and takes the width it
 * is given; a caller lays it out through `className` (or a wrapper of its own)
 * and never restyles the track or the thumb.
 *
 * @param {Object}        props
 * @param {string}        [props.id]
 * @param {number|string} props.value
 * @param {Function}      props.onChange        `(value: number) => void`
 * @param {number}        [props.min]           default 0
 * @param {number}        [props.max]           default 100
 * @param {number}        [props.step]          default 1
 * @param {boolean}       [props.disabled]
 * @param {string}        [props.ariaLabel]     accessible name when no `<label>` points at it
 * @param {string}        [props.ariaValueText] read out in place of the number (e.g. while
 *                                              the real value has not loaded)
 * @param {string}        [props.className]
 */
export const Slider = ( {
	id,
	value,
	onChange,
	min = 0,
	max = 100,
	step = 1,
	disabled = false,
	ariaLabel,
	ariaValueText,
	className,
} ) => (
	<input
		id={ id }
		type="range"
		className={ classNames( styles.slider, className ) }
		min={ min }
		max={ max }
		step={ step }
		value={ value }
		disabled={ disabled }
		aria-label={ ariaLabel }
		aria-valuetext={ ariaValueText }
		// The fill ends under the thumb's centre; the stylesheet turns this
		// fraction into the stop, since only it knows the thumb's size.
		style={ {
			'--slider-fill': String( sliderFill( value, min, max ) ),
		} }
		onChange={ ( e ) => onChange( Number( e.target.value ) ) }
	/>
);

export default Slider;
