import { useState } from '@wordpress/element';
import { DEFAULT_PERIOD } from 'constants/periods';
import { TRAFFIC_METRICS } from '../../../constants';

/**
 * Real-time HTTP tab state. The period is driven by the page-level header
 * selector (passed in) rather than a tab-local control. `metric` is selected by
 * clicking a KPI card and drives the distribution/breakdown blocks.
 *
 * @param {Object} root0
 * @param {string} root0.period selected period (e.g. '24h', '7d')
 */
export const useAdvancedTraffic = ( { period = DEFAULT_PERIOD } = {} ) => {
	const [ metric, setMetric ] = useState( TRAFFIC_METRICS.REQUESTS );

	return {
		range: period,
		metric,
		setMetric,
		isInitialized: true,
	};
};
