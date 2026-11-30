import { useState } from '@wordpress/element';
import { getSubpageTab, syncSubpageParam } from 'lib/subpageTab';
import { DEFAULT_PERIOD } from 'constants/periods';

/**
 * Shared tab state for multi-tab admin pages: seed from the URL's `subpage`
 * param and mirror changes back via `replaceState`.
 *
 * @param {string[]} tabKeys              Ordered tab keys; the first is the default.
 * @param {Object}   [options]
 * @param {boolean}  [options.withPeriod] When true, also track a header period selector.
 * @param {string}   [options.defaultTab] Override the default tab (defaults to tabKeys[0]).
 */
export const useTabbedPage = (
	tabKeys,
	{ withPeriod = false, defaultTab } = {}
) => {
	const fallback = defaultTab ?? tabKeys[ 0 ];
	const [ activeTab, setActiveTabState ] = useState( () =>
		getSubpageTab( tabKeys, fallback )
	);
	const [ period, setPeriod ] = useState( DEFAULT_PERIOD );

	const setActiveTab = ( key ) => {
		setActiveTabState( key );
		syncSubpageParam( key, fallback );
	};

	const result = { activeTab, setActiveTab, defaultTab: fallback };

	if ( withPeriod ) {
		result.period = period;
		result.setPeriod = setPeriod;
	}

	return result;
};
