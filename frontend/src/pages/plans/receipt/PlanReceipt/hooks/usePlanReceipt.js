import { __, formatDate, sprintf } from 'lib/i18n';
import { menuPageUrl } from 'lib/adminMenu';
import {
	Interval,
	ORDER_NAME,
	formatMoney,
	formatRate,
} from '../../../lib/pricing';

const UNUSED_TIME = __( 'Unused time' );

const INTERVAL_NAME = {
	[ Interval.MONTH ]: __( 'Monthly' ),
	[ Interval.YEAR ]: __( 'Yearly' ),
};

/** What the done screen tells of: a paid purchase, a trial or a plan change. */
export const ReceiptKind = {
	PURCHASE: 'purchase',
	TRIAL: 'trial',
	CHANGE: 'change',
	SCHEDULED: 'scheduled',
};

// The screen's heading by what was done; translated one by one (see
// frontend/CLAUDE.md → i18n).
const TITLE = {
	[ ReceiptKind.PURCHASE ]: __( 'Payment successful' ),
	[ ReceiptKind.TRIAL ]: __( 'Your trial has started' ),
	[ ReceiptKind.CHANGE ]: __( 'Plan changed' ),
	[ ReceiptKind.SCHEDULED ]: __( 'Monthly billing scheduled' ),
};

// What a trial's total and next payment are called: nothing was paid yet.
const TOTAL_LABEL = {
	[ ReceiptKind.PURCHASE ]: __( 'Total paid' ),
	[ ReceiptKind.TRIAL ]: __( 'Due today' ),
	[ ReceiptKind.CHANGE ]: __( 'Total paid' ),
	[ ReceiptKind.SCHEDULED ]: __( 'Due today' ),
};
const NEXT_PAYMENT_LABEL = {
	[ ReceiptKind.PURCHASE ]: __( 'Next payment' ),
	[ ReceiptKind.TRIAL ]: __( 'First payment' ),
	[ ReceiptKind.CHANGE ]: __( 'Next payment' ),
	[ ReceiptKind.SCHEDULED ]: __( 'Monthly billing starts' ),
};

const kindOf = ( receipt ) => {
	if ( receipt.scheduled ) {
		return ReceiptKind.SCHEDULED;
	}
	if ( receipt.changed ) {
		return ReceiptKind.CHANGE;
	}
	return ( receipt.quote?.trialDays ?? 0 ) > 0
		? ReceiptKind.TRIAL
		: ReceiptKind.PURCHASE;
};

/**
 * The receipt (Plans design, "Done · Order details"): what was paid, how and
 * when the next payment falls. A trial says it started, names no tax and its
 * first payment; a plan change says the plan changed.
 *
 * @param {Object} receipt `receiptFrom()`'s answer, or a change's order
 */
export const usePlanReceipt = ( receipt ) => {
	const { siteHost, siteDomain } = window.durabl ?? {};
	// A whole amount drops its cents ("€199"), as the checkout's.
	const money = ( cents ) =>
		formatMoney( cents, receipt.currency, { trim: true } );
	// A minus sign, not a hyphen, as the checkout's summary.
	const signed = ( cents ) =>
		cents < 0 ? `−${ money( -cents ) }` : money( cents );
	const { quote } = receipt;
	const host = siteHost || siteDomain || window.location.hostname;

	const kind = kindOf( receipt );

	return {
		kind,
		title: TITLE[ kind ],
		totalLabel: TOTAL_LABEL[ kind ],
		nextPaymentLabel: NEXT_PAYMENT_LABEL[ kind ],
		host,
		lines: quote.lines.map( ( line ) => ( {
			key: line.key,
			name: sprintf(
				/* translators: 1: plan, e.g. "Durabl Premium"; 2: "Monthly" or "Yearly". */
				__( '%1$s · %2$s' ),
				ORDER_NAME[ line.key ],
				INTERVAL_NAME[ receipt.interval ]
			),
			// A change of several seats names no single-seat price.
			amount: null === line.amount ? '—' : money( line.amount ),
		} ) ),
		// A minus sign, not a hyphen, as the checkout's summary.
		discount: quote.discount ? `−${ money( -quote.discount ) }` : null,
		vatLabel: sprintf(
			/* translators: %s: the VAT rate, e.g. "8.1%". */
			__( 'VAT %s' ),
			formatRate( quote.rate )
		),
		// A change's receipt names no tax unless its invoice was read; a credit
		// invoice's tax is negative. A trial charged nothing to tax.
		vat:
			null === quote.vat || ReceiptKind.TRIAL === kind
				? null
				: signed( quote.vat ),
		credit: quote.credit ? `−${ money( quote.credit ) }` : null,
		// A change charged at once: the credit for the unused time, and what the
		// invoice left as account credit.
		unused: quote.unused ? signed( quote.unused ) : null,
		unusedLabel: receipt.unusedLabel || UNUSED_TIME,
		creditAdded: quote.creditAdded
			? sprintf(
					/* translators: %s: an amount, e.g. "€213.51" */
					__( '%s stays as account credit for your next invoices.' ),
					money( quote.creditAdded )
			  )
			: null,
		total: money( quote.total ),
		paymentMethod: receipt.payment_method,
		// Left out when the panel named none, never the epoch.
		nextPayment: receipt.next_payment
			? formatDate( receipt.next_payment, {
					month: 'short',
					day: 'numeric',
					year: 'numeric',
			  } )
			: null,
		dashboardUrl:
			menuPageUrl( document, 'durabl-dashboard' ) ||
			'admin.php?page=durabl-dashboard',
		receiptUrl: receipt.receipt_url,
	};
};
