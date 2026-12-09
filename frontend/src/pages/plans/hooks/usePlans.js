import { useEffect, useState } from '@wordpress/element';
import { __ } from 'lib/i18n';
import { useInstallationStatusQuery } from 'hooks/useInstallationStatusQuery';
import { useReconnectRequired } from 'hooks/useLicense';
import { isConnected } from 'lib/installationState';
import { Interval, catalogFrom, intervalsSold } from '../lib/pricing';
import { usePlanCatalogQuery } from './usePlansApi';

/** Where the page is: the plan list, a checkout step, or the receipt. */
export const PlansStage = {
	PLANS: 'plans',
	PAYMENT: 'payment',
	DONE: 'done',
};

// The plan list's page header; the checkout and the receipt have none and
// title themselves in their cards (the design's boards).
const TITLE = __( 'Plans' );
const SUBTITLE = __( 'Choose protection for your site' );

// The header's billing switch on the plan list (design: Yearly first, chosen).
const INTERVAL_TABS = [
	{ key: Interval.YEAR, label: __( 'Yearly' ) },
	{ key: Interval.MONTH, label: __( 'Monthly' ) },
];

/**
 * The Plans page: which stage it shows, the billing interval chosen on the plan
 * list, the order a "Get …" button starts, the receipt a purchase ends with,
 * and the licence key dialog. Only a connected account buys: its email is the
 * buyer's, and a site without one signs up in the checkout's first steps. The
 * Yearly/Monthly switch shows only while both intervals sell something; an
 * interval selling nothing gives way to the other.
 */
export const usePlans = () => {
	const { data: status } = useInstallationStatusQuery();
	const connected = isConnected( { status } );
	const accountEmail = ( connected && status?.account_email ) || '';

	const [ stage, setStage ] = useState( PlansStage.PLANS );
	const [ interval, setInterval ] = useState( Interval.YEAR );
	const [ cart, setCart ] = useState( [] );
	// The checkout replaces the site's plans with the cart ("Switch to …")
	// rather than adding the cart to them.
	const [ replacing, setReplacing ] = useState( false );
	const [ receipt, setReceipt ] = useState( null );
	const [ licenseOpen, setLicenseOpen ] = useState( false );

	const reconnect = useReconnectRequired();
	const { data } = usePlanCatalogQuery();
	const catalog = catalogFrom( data );
	const sold = catalog ? intervalsSold( catalog ) : [];

	useEffect( () => {
		if ( sold.length && ! sold.includes( interval ) ) {
			setInterval( sold[ 0 ] );
		}
		// `sold` follows the catalog, which is read once.
		// eslint-disable-next-line react-hooks/exhaustive-deps
	}, [ sold.join(), interval ] );

	const show = ( next ) => {
		setStage( next );
		window.scrollTo( 0, 0 );
	};

	return {
		stage,
		title: TITLE,
		subtitle: SUBTITLE,
		onPlans: PlansStage.PLANS === stage,
		inCheckout: PlansStage.PAYMENT === stage,
		done: PlansStage.DONE === stage,
		interval,
		setInterval,
		// Both while the catalog loads, so the switch does not flicker away.
		// Nothing is priced while the token is rejected: no interval to pick.
		intervalTabs:
			! reconnect && ( ! catalog || sold.length > 1 )
				? INTERVAL_TABS
				: [],
		cart,
		setCart,
		replacing,
		receipt,
		connected,
		accountEmail,
		startCheckout: ( plan, { replace = false } = {} ) => {
			setCart( [ plan ] );
			setReplacing( replace );
			show( PlansStage.PAYMENT );
		},
		setStage: show,
		backToPlans: () => show( PlansStage.PLANS ),
		finish: ( done ) => {
			setReceipt( done );
			show( PlansStage.DONE );
		},
		licenseOpen,
		openLicense: () => setLicenseOpen( true ),
		closeLicense: () => setLicenseOpen( false ),
	};
};
