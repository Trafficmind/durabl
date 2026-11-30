import { useAnalyticsSourceNote } from './hooks/useAnalyticsSourceNote';

import styles from './styles.module.css';

/**
 * Says who measured the figures on screen. The reports switch source silently
 * when a host starts being proxied — the edge counts what it served, the local
 * aggregates what reached this site — so without this line the switch reads as
 * a step in the traffic. `analytics_source` is the backend's own report gate
 * (`RemoteZoneService::reports_from_edge()`), resolved under this screen's scope,
 * so each blog of a network reads its own answer.
 *
 * @param {Object}         props
 * @param {boolean|string} [props.withLocal] also name the local source;
 *                                           `'partial'` only when its log
 *                                           skips ordinary requests
 */
export const AnalyticsSourceNote = ( { withLocal = false } ) => {
	const text = useAnalyticsSourceNote( withLocal );

	if ( ! text ) {
		return null;
	}

	return <span className={ styles.note }>{ text }</span>;
};
