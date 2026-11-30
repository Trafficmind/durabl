import { useState } from '@wordpress/element';
import {
	useFetchPerformanceReport,
	usePerformanceRawQuery,
} from './usePerformanceApi';
import { useToast } from 'components/Toast';
import { savePerformanceFile } from '../download';
import { pagePathOf } from '../pagePath';
import { errorMessage, vettedErrorMessage } from 'lib/apiError';
import { __ } from 'lib/i18n';
import {
	isTrafficmindUnavailable,
	trafficmindConnectionMessage,
} from 'lib/trafficmindConnection';

export const useBenchmarkingDetails = ( id ) => {
	const { data, isLoading, error, refetch } = usePerformanceRawQuery( id );
	const [ downloading, setDownloading ] = useState( false );
	const fetchReport = useFetchPerformanceReport();
	const toast = useToast();
	const downloadJson = () =>
		savePerformanceFile(
			JSON.stringify( data ),
			`durabl-performance-${ id }.json`,
			'application/json'
		);
	const downloadHtml = async () => {
		if ( downloading ) {
			return;
		}
		setDownloading( true );
		try {
			const report = await fetchReport( id );
			if ( typeof report?.html !== 'string' || ! report.html ) {
				throw new Error( 'Missing report document' );
			}
			savePerformanceFile(
				report.html,
				report.filename,
				'application/octet-stream'
			);
		} catch ( failure ) {
			toast.error( __( 'Could not download the HTML report' ), {
				description: vettedErrorMessage( failure ),
			} );
		} finally {
			setDownloading( false );
		}
	};

	return {
		downloadJson,
		downloadHtml,
		downloading,
		score: Math.round(
			( data?.categories?.performance?.score ?? 0 ) * 100
		),
		data: data ?? null,
		pageUrl: data?.finalDisplayedUrl ?? '',
		pagePath: data?.finalDisplayedUrl
			? pagePathOf( data.finalDisplayedUrl )
			: '',
		isLoading,
		error: error
			? isTrafficmindUnavailable( error )
				? trafficmindConnectionMessage()
				: errorMessage(
						error,
						__(
							'Could not load benchmark details. Please try again.'
						)
				  )
			: null,
		retry: refetch,
	};
};
