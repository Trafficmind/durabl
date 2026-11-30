import dayjs from 'dayjs';
import duration from 'dayjs/plugin/duration';
import updateLocale from 'dayjs/plugin/updateLocale';
import utc from 'dayjs/plugin/utc';
import advancedFormat from 'dayjs/plugin/advancedFormat';
import timezone from 'dayjs/plugin/timezone';

dayjs.extend( duration );
dayjs.extend( updateLocale );
dayjs.extend( timezone );
dayjs.extend( utc );
dayjs.extend( advancedFormat );
dayjs.locale( 'en', {
	weekStart: 1,
	months: [
		'January',
		'February',
		'March',
		'April',
		'May',
		'June',
		'July',
		'August',
		'September',
		'October',
		'November',
		'December',
	],
} );

export default dayjs;
