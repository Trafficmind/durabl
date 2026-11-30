import ReactDatePicker from 'react-datepicker';
import classNames from 'classnames';
import { __ } from 'lib/i18n';
import styles from './DatePicker.module.css';

const DATE_FORMATS = [ 'MMM d, yyyy', 'MM/dd/yyyy' ];

/**
 * Shared single-date picker for the redesigned pages — thin wrapper over
 * react-datepicker (the host page must inject
 * `react-datepicker/dist/react-datepicker.css` via its `mountShadowApp`
 * `extraRawCss`, see pages/ai-bot-detection/index.jsx), restyled to the
 * design-system input + accent-blue selected day instead of the library's
 * Bootstrap-flavoured defaults.
 *
 * @param {Object}   props
 * @param {?Date}    props.selected          currently selected date
 * @param {Function} props.onChange          `(date: Date|null) => void`
 * @param {Date}     [props.maxDate]
 * @param {Date}     [props.minDate]
 * @param {string}   [props.placeholderText]
 * @param {string}   [props.className]       applied to the trigger input
 */
const DatePicker = ( {
	selected = null,
	onChange,
	maxDate,
	minDate,
	placeholderText,
	className = '',
} ) => (
	<ReactDatePicker
		selected={ selected }
		onChange={ onChange }
		// Shown as the date part of the shared timestamp ("Nov 5, 2026"); the
		// numeric US form still parses when typed.
		dateFormat={ DATE_FORMATS }
		popperPlacement="bottom-start"
		fixedHeight
		calendarStartDay={ 1 }
		isClearable
		placeholderText={ placeholderText ?? __( 'Select date' ) }
		className={ classNames( styles.input, className ) }
		wrapperClassName={ styles.wrapper }
		calendarClassName={ styles.calendar }
		popperClassName={ styles.popper }
		// 'fixed' anchors the calendar to the viewport instead of the nearest
		// positioned ancestor — avoids the popup (and, with it, the trigger
		// input's apparent position) jumping when opened inside a scrolling
		// container or shadow-DOM tree.
		popperProps={ { strategy: 'fixed' } }
		maxDate={ maxDate }
		minDate={ minDate }
		autoComplete="off"
	/>
);

export default DatePicker;
