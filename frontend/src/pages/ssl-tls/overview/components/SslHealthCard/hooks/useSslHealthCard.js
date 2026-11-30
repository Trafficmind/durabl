import { __, sprintf } from 'lib/i18n';
import { formatDateTimeStamp } from 'lib/dates';
import {
	useSslLabsQuery,
	useStartSslLabsScanMutation,
} from '../../../../hooks/useSslLabsApi';
import {
	PROTOCOL_CHIPS,
	SCORE_ROWS,
	isLegacyProtocol,
} from '../../../sslHealth';

export const HealthView = {
	LOADING: 'loading',
	UNREADABLE: 'unreadable',
	PRIVATE_HOST: 'private_host',
	NEVER_CHECKED: 'never_checked',
	RUNNING: 'running',
	REPORT: 'report',
};

const viewOf = ( state, isLoading, isError ) => {
	if ( isLoading ) {
		return HealthView.LOADING;
	}
	if ( isError || ! state ) {
		return HealthView.UNREADABLE;
	}
	if ( ! state.available ) {
		return HealthView.PRIVATE_HOST;
	}
	if ( 'running' === state.assessment?.status ) {
		return HealthView.RUNNING;
	}

	return state.report ? HealthView.REPORT : HealthView.NEVER_CHECKED;
};

export const useSslHealthCard = () => {
	const { data: state, isLoading, isError } = useSslLabsQuery();
	const start = useStartSslLabsScanMutation();

	const view = viewOf( state, isLoading, isError );
	const report = state?.report ?? null;
	const supported = new Set( report?.protocols ?? [] );

	return {
		view,
		host: state?.host ?? '',
		messages: state?.messages ?? [],
		termsUrl: state?.terms_url ?? '',
		reportUrl: state?.report_url ?? '',
		progress: state?.assessment?.progress ?? 0,
		lastCheckFailed: 'error' === state?.assessment?.status,
		score: report?.score ?? null,
		scoreRows: SCORE_ROWS.map( ( row ) => ( {
			...row,
			value: report?.scores?.[ row.key ] ?? null,
		} ) ),
		// Only the protocols the server offers: an old one offered is the warning.
		protocols: PROTOCOL_CHIPS.filter( ( name ) =>
			supported.has( name )
		).map( ( name ) => ( {
			name,
			legacy: isLegacyProtocol( name ),
		} ) ),
		// On the UTC clock, named, as SSL Labs reports it.
		checkedLabel: report?.checked_at
			? sprintf(
					/* translators: %s: the date and time of the check in UTC, e.g. "Oct 22, 2026, 06:32". */
					__( 'Checked %s UTC' ),
					formatDateTimeStamp( report.checked_at, {
						seconds: false,
						timeZone: 'UTC',
					} )
			  )
			: '',
		// Before the first check the body carries its own button.
		canCheck: HealthView.REPORT === view,
		checking: start.isPending,
		handleCheck: () => start.mutate(),
	};
};
