import { useEffect, useState } from '@wordpress/element';
import { __, getLocale, sprintf } from 'lib/i18n';
import { formatTimeOfDay } from 'lib/dates';
import { useBackupOptions } from '../../../backupOptions';
import {
	FREQUENCIES,
	HOURS,
	KEEP_COUNTS,
	MONTH_DAYS,
	dayFor,
} from '../../../databaseView';
import {
	useDatabaseBackupsQuery,
	useDatabaseStorageQuery,
	useUpdateBackupScheduleMutation,
} from '../../../hooks/useDatabaseApi';
import { withoutUnmeasuredTables } from '../../../selection';

const OFF = 'off';

const FREQUENCY_LABEL = {
	[ OFF ]: __( 'Off' ),
	daily: __( 'Daily' ),
	weekly: __( 'Weekly' ),
	monthly: __( 'Monthly' ),
};

// Weekday and hour names come from the browser in the UI language, the hours on
// a 24-hour clock ("09:00"); 4 January 2026 is a Sunday, the schedule's day 0.
const weekdayOptions = () =>
	Array.from( { length: 7 }, ( _, day ) => ( {
		value: day,
		label: new Date( 2026, 0, 4 + day ).toLocaleDateString( getLocale(), {
			weekday: 'long',
		} ),
	} ) );

const hourOptions = () =>
	HOURS.map( ( hour ) => ( {
		value: hour,
		label: formatTimeOfDay( new Date( 2026, 0, 1, hour ) ),
	} ) );

const monthDayOptions = () =>
	MONTH_DAYS.map( ( day ) => ( {
		value: day,
		label: sprintf(
			/* translators: %d: a day of the month, 1 to 28. */
			__( 'Day %d of the month' ),
			day
		),
	} ) );

// What the design draws while nothing is saved yet (plan 2.3): Weekly, Sunday,
// 3:00 am, Last 5 — and off until it is saved.
const DEFAULT_SCHEDULE = {
	enabled: false,
	frequency: 'weekly',
	day: 0,
	time: 3,
	keep: 5,
};

// The draft the fields edit: Off is a frequency here, while the stored schedule
// keeps its frequency beside `enabled` so switching back on starts there.
const toDraft = ( schedule ) => ( {
	frequency: schedule.enabled ? schedule.frequency : OFF,
	day: schedule.day,
	time: schedule.time,
	keep: schedule.keep,
} );

const SAVE_META = { successToast: __( 'Schedule saved' ) };

/**
 * Business hook for the Schedule card: the schedule as a draft, seeded from the
 * stored one and reseeded only when that changes (frontend/CLAUDE.md → a form
 * with an explicit Save), with Cancel and Save. Day applies to Weekly and
 * Monthly only, Day and Time to nothing while the schedule is off.
 *
 * Save sends the draft together with the Database backup card's options — a
 * scheduled backup is taken with the tables and checkboxes chosen there
 * (plan 2.3).
 */
export const useBackupSchedule = () => {
	const query = useDatabaseBackupsQuery();
	const storageQuery = useDatabaseStorageQuery();
	const save = useUpdateBackupScheduleMutation( SAVE_META );
	const { tables, setTables, compress, setCompress, skipLogs, setSkipLogs } =
		useBackupOptions();

	const schedule = query.data?.schedule ?? DEFAULT_SCHEDULE;
	const saved = toDraft( schedule );
	const savedKey = JSON.stringify( saved );
	const [ draft, setDraft ] = useState( saved );

	// The key, not the object: an identical refetch (the read polls while an
	// operation runs) keeps an edit in progress.
	useEffect( () => {
		setDraft( JSON.parse( savedKey ) );
	}, [ savedKey ] );

	// The Database backup card's options are saved with the schedule, so a
	// change there is an unsaved change here too. A saved table the database
	// no longer has is left out, as the draft leaves it out, so it does not
	// read as an edit.
	const storage = storageQuery.data?.storage;
	const savedOptions = {
		tables: withoutUnmeasuredTables( schedule.tables ?? 'all', storage ),
		compress: schedule.compress ?? true,
		skipLogs: schedule.skip_logs ?? false,
	};
	const optionsDirty =
		JSON.stringify( { tables, compress, skipLogs } ) !==
		JSON.stringify( savedOptions );

	const ready = Boolean( query.data );
	const dirty = JSON.stringify( draft ) !== savedKey || optionsDirty;
	const off = OFF === draft.frequency;
	// While off, Day keeps the list of the frequency the schedule had.
	const frequency = off ? schedule.frequency : draft.frequency;

	const edit = ( field ) => ( value ) =>
		setDraft( ( current ) => {
			const next = { ...current, [ field ]: value };
			if ( OFF === next.frequency ) {
				return next;
			}
			return { ...next, day: dayFor( next.frequency, next.day ) };
		} );

	let dayOptions = [ { value: null, label: __( 'Every day' ) } ];
	if ( 'weekly' === frequency ) {
		dayOptions = weekdayOptions();
	} else if ( 'monthly' === frequency ) {
		dayOptions = monthDayOptions();
	}

	return {
		ready,
		draft,
		frequencyOptions: [ OFF, ...FREQUENCIES ].map( ( value ) => ( {
			value,
			label: FREQUENCY_LABEL[ value ],
		} ) ),
		dayOptions,
		dayDisabled: off || 'daily' === frequency,
		timeOptions: hourOptions(),
		timeDisabled: off,
		keepOptions: KEEP_COUNTS.map( ( value ) => ( {
			value,
			label: sprintf(
				/* translators: %d: how many backups are kept. */
				__( 'Last %d' ),
				value
			),
		} ) ),
		setFrequency: edit( 'frequency' ),
		setDay: edit( 'day' ),
		setTime: edit( 'time' ),
		setKeep: edit( 'keep' ),
		canCancel: dirty,
		cancel: () => {
			setDraft( saved );
			setTables( savedOptions.tables );
			setCompress( savedOptions.compress );
			setSkipLogs( savedOptions.skipLogs );
		},
		canSave: ready && dirty && ! save.isPending,
		saving: save.isPending,
		handleSave: () =>
			save.mutate( {
				enabled: ! off,
				// Off keeps the frequency it had, so switching back on starts there.
				frequency,
				day: draft.day,
				time: draft.time,
				keep: draft.keep,
				tables,
				compress,
				skip_logs: skipLogs,
			} ),
	};
};
