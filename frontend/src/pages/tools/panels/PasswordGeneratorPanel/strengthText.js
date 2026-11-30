import { __, _n, sprintf } from 'lib/i18n';

// The strength meter's words, shared by the panel's hook.
export const LEVEL_LABEL = {
	very_weak: __( 'Very weak' ),
	weak: __( 'Weak' ),
	fair: __( 'Fair' ),
	strong: __( 'Strong' ),
};

// One sentence per unit, each translated on its own (frontend CLAUDE.md → i18n).
export const TIME_TEXT = {
	instant: () => __( 'Estimated time to crack: instantly' ),
	seconds: ( n ) =>
		sprintf(
			/* translators: %d: number of seconds. */
			_n(
				'Estimated time to crack: %d second',
				'Estimated time to crack: %d seconds',
				n
			),
			n
		),
	minutes: ( n ) =>
		sprintf(
			/* translators: %d: number of minutes. */
			_n(
				'Estimated time to crack: %d minute',
				'Estimated time to crack: %d minutes',
				n
			),
			n
		),
	hours: ( n ) =>
		sprintf(
			/* translators: %d: number of hours. */
			_n(
				'Estimated time to crack: %d hour',
				'Estimated time to crack: %d hours',
				n
			),
			n
		),
	days: ( n ) =>
		sprintf(
			/* translators: %d: number of days. */
			_n(
				'Estimated time to crack: %d day',
				'Estimated time to crack: %d days',
				n
			),
			n
		),
	months: ( n ) =>
		sprintf(
			/* translators: %d: number of months. */
			_n(
				'Estimated time to crack: %d month',
				'Estimated time to crack: %d months',
				n
			),
			n
		),
	years: ( n ) =>
		sprintf(
			/* translators: %d: number of years. */
			_n(
				'Estimated time to crack: %d year',
				'Estimated time to crack: %d years',
				n
			),
			n
		),
	centuries: () => __( 'Estimated time to crack: centuries' ),
};
