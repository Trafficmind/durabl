import { useState } from '@wordpress/element';
import { __, sprintf } from 'lib/i18n';
import { refusedFilePost, submitFilePost } from 'lib/filePost';
import { toastBus } from 'lib/toastBus';
import { CopyRefusedError, useCopyText } from 'hooks/useCopyText';
import {
	maskConnectivity,
	maskTimeCheck,
	reportText,
	utcStamp,
} from '../../siteInfo';
import { downloadReportPdf } from '../../downloadReportPdf';
import {
	useConnectivityCheckQuery,
	useEmailSiteReportMutation,
	useMaskedSiteInfo,
	useSiteInfoQuery,
	useTimeCheckQuery,
} from '../../hooks/useSiteInformationApi';
import { logColumns } from '../columns';
import { siteInfoSections } from './siteInfoSections';

// Each sentence translated on its own (frontend CLAUDE.md → i18n).
const COPY_LABEL = {
	idle: __( 'Copy report' ),
	copied: __( 'Copied' ),
};

const REPORT_FAILED = __(
	'The report could not be prepared. Reload the page and try again.'
);

// The browser refuses a copy that waits for the masked report (Safari on an
// admin not served over HTTPS); every click waits again, so point to Download.
const COPY_REFUSED = __(
	'Your browser blocked copying the report. Use Download report instead.'
);

const EMAIL_STRIPPED = __(
	'The email was sent without the PDF: a mail plugin on this site removed the attachment. Download the PDF instead.'
);

// A mail plugin may remove the attachment: the mail went out, the PDF did not.
const emailDone = ( result ) =>
	false === result?.attachment
		? toastBus.warning( EMAIL_STRIPPED )
		: toastBus.success(
				sprintf(
					/* translators: %s: the masked address the report was emailed to. */
					__( 'The report was emailed to %s.' ),
					result?.recipient ?? ''
				)
		  );

// A refused submission opens no tab, so the click says so instead of doing
// nothing.
const submitOrToast = ( action, args ) => {
	if ( ! submitFilePost( action, args ) ) {
		toastBus.error( refusedFilePost().message );
	}
};

// The proxy the time check goes through, from the plain answer: the masked
// one already reads `***` there.
const proxyHost = ( info ) =>
	( info?.wordpress?.constants?.groups ?? [] )
		.flatMap( ( group ) => group?.constants ?? [] )
		.find(
			( item ) => 'WP_PROXY_HOST' === item?.name && 'set' === item.state
		)?.value ?? null;

const RERUN = { cancelRefetch: false };

// A check's run state for the report, its answer masked separately.
const checkFlags = ( { isPending, isFetching, isError } ) => ( {
	isPending,
	isFetching,
	isError,
} );

const openPhpInfo = () => submitOrToast( 'durabl_phpinfo' );

// The server cleans every line on the way out (paths, emails, addresses).
const downloadLog = ( file ) =>
	submitOrToast( 'durabl_logs_download', { file } );

/**
 * Business hook for the Site Information tab: the cards, the two checks the
 * tab runs on opening, the report actions (Copy report, the Download report
 * menu, Send to support) and the cards' links.
 *
 * The screen shows the plain report; Copy sends the masked one (`masked=true`:
 * no addresses, server paths shortened), read when asked for and built by the
 * same view model, so it lists what the screen shows. The PDF is built and
 * masked on the server.
 *
 * @param {Object}   props
 * @param {Function} props.onOpenDatabase         opens the Database tab
 * @param {Function} props.onOpenClientIpSettings opens Settings at Client IP detection
 */
export const useSiteInformation = ( {
	onOpenDatabase,
	onOpenClientIpSettings,
} ) => {
	const query = useSiteInfoQuery();
	const timeCheck = useTimeCheckQuery();
	const connectivityCheck = useConnectivityCheckQuery();
	const readMasked = useMaskedSiteInfo();
	const emailer = useEmailSiteReportMutation();
	const [ supportOpen, setSupportOpen ] = useState( false );

	const info = query.data;
	const view = info
		? siteInfoSections( info, {
				time: timeCheck,
				connectivity: connectivityCheck,
		  } )
		: null;

	const buildReport = () =>
		readMasked().then( ( masked ) =>
			reportText(
				sprintf(
					/* translators: %s: when the report was collected. */
					__( 'Durabl site information, collected %s' ),
					utcStamp( masked.collected_at, { seconds: false } )
				),
				siteInfoSections( masked, {
					time: {
						...checkFlags( timeCheck ),
						data: maskTimeCheck(
							timeCheck.data,
							proxyHost( info )
						),
					},
					connectivity: {
						...checkFlags( connectivityCheck ),
						data: maskConnectivity( connectivityCheck.data ),
					},
				} ).report
			)
		);

	// One report at a time: a Copy click waits while one is read.
	const [ reportBusy, setReportBusy ] = useState( false );
	const prepareReport = () => {
		setReportBusy( true );
		return buildReport().finally( () => setReportBusy( false ) );
	};

	const copyFailed = ( error ) =>
		toastBus.error(
			error instanceof CopyRefusedError ? COPY_REFUSED : REPORT_FAILED
		);
	const { copied, handleCopy } = useCopyText(
		view ? prepareReport : null,
		copyFailed
	);

	return {
		ready: Boolean( view ),
		isLoading: query.isLoading,
		unavailable: query.isError,
		cards: view?.cards ?? null,

		copyLabel: COPY_LABEL[ copied ? 'copied' : 'idle' ],
		handleCopy,
		reportBusy,

		// Download report and Send to support need the network reach phpinfo()
		// has: the network administrator's only.
		reportActionsAllowed: Boolean( info?.server?.phpinfo_allowed ),
		handleDownloadPdf: downloadReportPdf,
		emailing: emailer.isPending,
		handleEmailPdf: () =>
			emailer.mutate( undefined, { onSuccess: emailDone } ),
		supportOpen,
		openSupport: () => setSupportOpen( true ),
		closeSupport: () => setSupportOpen( false ),

		// The checks request other servers: "Check again" re-runs one, and a
		// click while it runs joins that run instead of sending another.
		timeChecking: timeCheck.isFetching,
		recheckTime: () => timeCheck.refetch( RERUN ),
		connectivityChecking: connectivityCheck.isFetching,
		recheckConnectivity: () => connectivityCheck.refetch( RERUN ),

		// The phpinfo() action is the network administrator's only.
		onPhpInfo: info?.server?.phpinfo_allowed ? openPhpInfo : null,
		onOpenDatabase,
		onOpenClientIpSettings,
		wafUrl: window.durabl?.adminUrls?.waf ?? null,

		// The Logs table's columns, its last one each file's Download.
		logColumns: logColumns( downloadLog ),

		connectionTargets: info?.connection_targets ?? [],
	};
};
